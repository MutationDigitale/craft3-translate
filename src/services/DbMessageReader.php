<?php

namespace mutation\translate\services;

use CraftCms\Cms\Twig\Extensions\CoreTwigExtension;
use Illuminate\Support\Facades\DB;
use mutation\translate\models\Message;
use mutation\translate\models\SourceMessage;
use Yiisoft\Translator\MessageReaderInterface;

/**
 * Reads the translations of the database, for the translator of Craft (one `CategorySource` per category).
 *
 * Like the Craft 5 versions, a message of the database without a translation in a language (empty) is shown as it is. Only
 * the messages that aren't in the database for a language return null: the translator then looks for them in the other
 * locales and message sources (e.g. `fr-CA` to `fr`, or the PHP translation files of the `site` category).
 */
class DbMessageReader implements MessageReaderInterface
{
    /**
     * @var array<string, array<string, string|null>> The translations, by category and locale, indexed by message (null
     *                                                when the message has no translation in the locale)
     */
    private array $translations = [];

    /**
     * @var array<string, array<string, array<string, true>>> The translations, by category and locale, indexed by translation
     */
    private array $translationValues = [];

    /**
     * @var array<string, array<string, true>> The messages of each category, indexed by message
     */
    private array $messages = [];

    /**
     * Returns whether the message being translated comes from a template: the `t` or `translate` filter of a Twig template,
     * or a Blade view (e.g. `t('Home', category: 'site')`), and not from Craft or PHP code (e.g. Craft translates the names of
     * the sites, sections and fields in the `site` category).
     *
     * @internal
     */
    public static function isTranslatedByTemplate(): bool
    {
        $compiledViews = self::compiledViewsPath();

        // A few frames up: t(), I18N, the translator, the category source, the event dispatcher
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 30) as $frame) {
            if (($frame['function'] ?? null) === 'translateFilter' && is_a($frame['class'] ?? '', CoreTwigExtension::class, true)) {
                return true;
            }

            // The `t()` helper called by the compiled PHP of a Blade view (not the PHP code the view calls, e.g. a site name
            // translated by Craft while the view renders)
            if (
                $compiledViews !== null
                && in_array($frame['function'] ?? null, ['CraftCms\\Cms\\t', 't'], true)
                && ! isset($frame['class'])
                && isset($frame['file'])
                && str_starts_with($frame['file'], $compiledViews)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns the folder of the compiled Blade views, with a trailing separator.
     */
    private static function compiledViewsPath(): ?string
    {
        static $path = false;

        if ($path === false) {
            $compiled = config('view.compiled');
            $real = is_string($compiled) ? realpath($compiled) : false;
            $path = $real !== false ? rtrim($real, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR : null;
        }

        return $path;
    }

    public function getMessage(string $id, string $category, string $locale, array $parameters = []): ?string
    {
        $translations = $this->loadTranslations($category, $locale);

        if (! array_key_exists($id, $translations)) {
            return null;
        }

        return $translations[$id] ?? $id;
    }

    /**
     * Returns whether a text is a translation of the database in a locale (the formatter receives the translations, and the
     * messages that aren't translated).
     *
     * @internal
     */
    public function isTranslation(string $text, string $category, string $locale): bool
    {
        if (! isset($this->translationValues[$category][$locale])) {
            $this->translationValues[$category][$locale] = array_fill_keys(
                array_map('strval', array_filter($this->loadTranslations($category, $locale), fn ($translation) => $translation !== null)),
                true
            );
        }

        return isset($this->translationValues[$category][$locale][$text]);
    }

    public function getMessages(string $category, string $locale): array
    {
        $messages = [];
        foreach ($this->loadTranslations($category, $locale) as $message => $translation) {
            if ($translation !== null) {
                $messages[$message] = ['message' => $translation];
            }
        }

        return $messages;
    }

    /**
     * Returns whether a message is in the database, in any language.
     *
     * @internal
     */
    public function hasMessage(string $category, string $message): bool
    {
        return isset($this->loadMessages($category)[$message]);
    }

    /**
     * Remembers a message added to the database during the request, so it isn't looked up again.
     *
     * @internal
     */
    public function addKnownMessage(string $category, string $message): void
    {
        $this->loadMessages($category);
        $this->messages[$category][$message] = true;
    }

    /**
     * Forgets the loaded translations, e.g. after they're saved.
     *
     * @internal
     */
    public function reset(): void
    {
        $this->translations = [];
        $this->translationValues = [];
        $this->messages = [];
    }

    /**
     * @return array<string, string|null>
     */
    private function loadTranslations(string $category, string $locale): array
    {
        if (isset($this->translations[$category][$locale])) {
            return $this->translations[$category][$locale];
        }

        $rows = DB::table(SourceMessage::TABLE, 's')
            ->join(Message::TABLE.' as m', 'm.id', '=', 's.id')
            ->where('s.category', $category)
            ->where('m.language', $locale)
            ->orderBy('s.id')
            ->get(['s.message', 'm.translation']);

        $translations = [];
        foreach ($rows as $row) {
            if ($row->message === null) {
                continue;
            }
            // An empty translation is null (the message is shown as it is). The oldest message wins when it was added more
            // than once.
            $translation = trim((string) $row->translation) !== '' ? $row->translation : null;
            if (! array_key_exists($row->message, $translations) || ($translations[$row->message] === null && $translation !== null)) {
                $translations[$row->message] = $translation;
            }
        }

        return $this->translations[$category][$locale] = $translations;
    }

    /**
     * @return array<string, true>
     */
    private function loadMessages(string $category): array
    {
        if (isset($this->messages[$category])) {
            return $this->messages[$category];
        }

        $messages = [];
        foreach (DB::table(SourceMessage::TABLE)->where('category', $category)->pluck('message') as $message) {
            if ($message !== null) {
                $messages[$message] = true;
            }
        }

        return $this->messages[$category] = $messages;
    }
}
