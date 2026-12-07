<?php

namespace mutation\translate\services;

use CraftCms\Aliases\Aliases;
use CraftCms\Cms\Support\Facades\Deprecator;
use CraftCms\Cms\Support\Facades\Path;
use CraftCms\Cms\Support\Facades\Twig;
use CraftCms\Cms\Support\File;
use CraftCms\Cms\View\TemplateMode;
use CraftCms\Cms\View\TemplateRoots;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Log;
use mutation\translate\models\Settings;
use Symfony\Component\Finder\Finder;
use Throwable;
use Twig\Node\CheckToStringNode;
use Twig\Node\Expression\ArrayExpression;
use Twig\Node\Expression\ConstantExpression;
use Twig\Node\Expression\FilterExpression;
use Twig\Node\ModuleNode;
use Twig\Node\Node;
use Twig\Source;

class TemplateService
{
    public function __construct(
        private readonly MessagesService $messages,
        private readonly SourceMessageService $sourceMessages,
        private readonly Settings $settings,
        private readonly TemplateRoots $templateRoots,
    ) {}

    private const TRANSLATE_FILTERS = ['t', 'translate'];

    /**
     * Parses the site templates and adds the missing messages of the configured categories to the database, except the excluded ones.
     *
     * @param  string[]|null  $categories  Only these categories of the settings (e.g. the ones a user can access), or null for all of them
     * @return int The number of messages added
     */
    public function parseTemplates(?array $categories = null): int
    {
        $twig = Twig::get(TemplateMode::Site);

        $messages = [];

        foreach ($this->getTemplateFiles() as $file) {
            $contents = file_get_contents($file);
            if ($contents === false || str_contains($contents, "\0")) {
                // Not a template (e.g. an image)
                continue;
            }

            try {
                if (str_ends_with($file, '.blade.php')) {
                    $this->listBladeCalls($contents, $messages);
                } elseif (! str_ends_with($file, '.php')) {
                    $twigSource = new Source($contents, basename($file), $file);
                    $this->listFunctionCalls($twig->parse($twig->tokenize($twigSource)), $messages);
                }
            } catch (Throwable $e) {
                Log::warning("Failed to parse template: {$file} ({$e->getMessage()})");
            }
        }

        $settings = $this->settings;
        $categories = $categories === null ? $settings->getCategories() : array_intersect($settings->getCategories(), $categories);
        $sourceMessageService = $this->sourceMessages;
        $count = 0;

        foreach ($messages as $message) {
            // Like the missing translations added when the pages are visited
            if (! in_array($message['category'], $categories, true) || $settings->getExcludedMessagePattern($message['value']) !== null) {
                continue;
            }

            $sourceMessageService->getOrCreateSourceMessageId($message['category'], $message['value'], $created);
            if ($created) {
                $count++;
            }
        }

        // Added without a translation: the other GraphQL results don't change
        if ($count > 0) {
            $this->messages->invalidateStaticMessagesCaches();
        }

        return $count;
    }

    /**
     * @return string[]
     */
    private function getTemplateFiles(): array
    {
        $files = [];

        foreach ($this->getTemplatePaths() as $path) {
            if (is_dir($path)) {
                // Also the symlinked folders, like the previous versions
                foreach (Finder::create()->files()->in($path)->ignoreDotFiles(false)->followLinks()->sortByName() as $file) {
                    $files[] = $file->getPathname();
                }
            }
        }

        return array_unique($files);
    }

    private function getTemplatePaths(): array
    {
        // Get template roots from registered site templates
        $paths = array_merge(...array_values($this->templateRoots->roots(TemplateMode::Site)));

        // Additional paths: the `templatePaths` setting (e.g. in `config/craft/translations-admin.php`), and the
        // `config/translations.php` file of the Craft 5 versions
        $additionalPaths = $this->settings->templatePaths;
        $legacyPaths = (array) config('translations.templatePaths', []);
        if ($legacyPaths !== []) {
            Deprecator::log(
                'translations-admin.templatePaths',
                'The `templatePaths` of `config/translations.php` should be moved to the `templatePaths` setting of `config/craft/translations-admin.php`.',
            );
            $additionalPaths = [...$additionalPaths, ...$legacyPaths];
        }

        foreach ($additionalPaths as $path) {
            if (! is_string($path) || trim($path) === '') {
                continue;
            }

            // Skipped instead of failing, so the other templates are still parsed (e.g. an alias that isn't defined)
            $directory = Aliases::get($path, false);
            if ($directory === false || ! is_dir($directory)) {
                Log::warning("Skipped the \"{$path}\" template path, it isn't a directory.");

                continue;
            }

            $paths[] = $directory;
        }

        // The default templates path, and the Blade views of the site
        $paths[] = Path::siteTemplates();
        foreach ((array) config('view.paths', []) as $path) {
            if (is_string($path)) {
                $paths[] = $path;
            }
        }

        return array_unique(array_map(fn ($path) => File::normalizePath($path), $paths));
    }

    /**
     * Lists the messages of the `t()` calls of a Blade view (e.g. `{{ t('Home', category: 'site') }}`), when the message and
     * the category are texts (not variables or expressions, which can't be known by parsing). Like the helper, the category
     * is `app` when it's omitted.
     */
    private function listBladeCalls(string $contents, array &$list): void
    {
        $tokens = array_values(array_filter(
            token_get_all(Blade::compileString($contents)),
            fn ($token) => ! is_array($token) || ! in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true),
        ));

        foreach ($tokens as $index => $token) {
            if (! $this->isTranslateFunction($token) || ($tokens[$index + 1] ?? null) !== '(') {
                continue;
            }

            // Not a method, a static method or a function declaration named `t`
            $previous = $tokens[$index - 1] ?? null;
            if (is_array($previous) && in_array($previous[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW], true)) {
                continue;
            }

            $arguments = $this->getCallArguments($tokens, $index + 1);
            $message = $this->getStringValue($arguments[0] ?? $arguments['id'] ?? []);
            if ($message === null) {
                continue;
            }

            $category = 'app';
            if (isset($arguments['category'])) {
                $category = $this->getStringValue($arguments['category']);
            } elseif (isset($arguments[2])) {
                $category = $this->getStringValue($arguments[2]);
            }

            if ($category !== null) {
                $list[] = ['value' => $message, 'category' => $category];
            }
        }
    }

    /**
     * Returns whether a token is the `t()` helper of Craft: `t`, `\CraftCms\Cms\t` or `CraftCms\Cms\t`.
     */
    private function isTranslateFunction(mixed $token): bool
    {
        if (! is_array($token)) {
            return false;
        }

        return match ($token[0]) {
            T_STRING => $token[1] === 't',
            T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED => ltrim($token[1], '\\') === 'CraftCms\\Cms\\t',
            default => false,
        };
    }

    /**
     * Returns the tokens of the arguments of a call, indexed by position or by name (e.g. `category:`).
     *
     * @param  int  $openIndex  The index of the opening parenthesis
     * @return array<int|string, array>
     */
    private function getCallArguments(array $tokens, int $openIndex): array
    {
        $arguments = [];
        $current = [];
        $position = 0;
        $name = null;
        $depth = 0;

        for ($i = $openIndex + 1, $count = count($tokens); $i < $count; $i++) {
            $token = $tokens[$i];
            $text = is_array($token) ? $token[1] : $token;

            if ($depth === 0 && ($text === ',' || $text === ')')) {
                $arguments[$name ?? $position++] = $current;
                $current = [];
                $name = null;
                if ($text === ')') {
                    break;
                }

                continue;
            }

            if (in_array($text, ['(', '[', '{'], true) || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                $depth++;
            } elseif (in_array($text, [')', ']', '}'], true)) {
                $depth--;
            }

            // A named argument: the name followed by a colon
            if ($depth === 0 && $current === [] && is_array($token) && $token[0] === T_STRING && ($tokens[$i + 1] ?? null) === ':') {
                $name = $token[1];
                $i++;

                continue;
            }

            $current[] = $token;
        }

        return $arguments;
    }

    /**
     * Returns the value of an argument when it's a text (a single quoted or double quoted string without variables).
     */
    private function getStringValue(array $tokens): ?string
    {
        if (count($tokens) !== 1 || ! is_array($tokens[0]) || $tokens[0][0] !== T_CONSTANT_ENCAPSED_STRING) {
            return null;
        }

        $literal = $tokens[0][1];
        $value = substr($literal, 1, -1);

        return $literal[0] === "'"
            ? str_replace(['\\\\', "\\'"], ['\\', "'"], $value)
            : stripcslashes($value);
    }

    private function listFunctionCalls(Node $node, array &$list): void
    {
        if ($node instanceof FilterExpression && in_array($this->getFilterName($node), self::TRANSLATE_FILTERS, true)) {
            $message = $this->getMessage($this->unwrap($node->getNode('node')));
            $category = $this->getCategory($node->getNode('arguments'));
            if ($message !== null && $category !== null) {
                $list[] = ['value' => $message, 'category' => $category];
            }
        }

        foreach ($this->getChildNodes($node) as $child) {
            $this->listFunctionCalls($child, $list);
        }
    }

    /**
     * Returns the child nodes of a node, and the templates of the `{% embed %}` tags, which Twig keeps in an attribute of the
     * template instead.
     *
     * @return Node[]
     */
    private function getChildNodes(Node $node): array
    {
        $children = iterator_to_array($node, false);

        if ($node instanceof ModuleNode) {
            foreach ($node->getAttribute('embedded_templates') as $embeddedTemplate) {
                $children[] = $embeddedTemplate;
            }
        }

        return $children;
    }

    private function unwrap(Node $node): Node
    {
        while ($node instanceof CheckToStringNode) {
            $node = $node->getNode('expr');
        }

        return $node;
    }

    private function getFilterName(FilterExpression $node): ?string
    {
        return $node->hasAttribute('name') ? $node->getAttribute('name') : null;
    }

    /**
     * Returns the message of a filter, when it's a text (not a variable or an expression, which can't be known by parsing).
     */
    private function getMessage(Node $valueNode): ?string
    {
        if ($valueNode instanceof ConstantExpression) {
            $value = $valueNode->getAttribute('value');

            return is_string($value) ? $value : null;
        }

        return null;
    }

    /**
     * Returns the category passed to the filter, either as the first argument or as the `category` named argument.
     *
     * Like the filter, the category is `site` when it's omitted or when the first argument is the params. Returns null
     * when it can't be known by parsing (e.g. a variable).
     */
    private function getCategory(Node $argumentsNode): ?string
    {
        foreach ($argumentsNode as $key => $argument) {
            if ($key !== 0 && $key !== 'category') {
                continue;
            }

            $argument = $this->unwrap($argument);
            if ($key === 0 && $argument instanceof ArrayExpression) {
                return 'site';
            }
            if ($argument instanceof ConstantExpression) {
                $category = $argument->getAttribute('value');

                return match (true) {
                    is_string($category) => $category,
                    $category === null => 'site',
                    default => null,
                };
            }

            return null;
        }

        return 'site';
    }
}
