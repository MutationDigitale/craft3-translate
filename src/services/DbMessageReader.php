<?php

namespace mutation\translate\services;

use CraftCms\Cms\Translation\I18N;
use CraftCms\Cms\Twig\Extensions\CoreTwigExtension;
use Illuminate\Support\Facades\DB;
use mutation\translate\models\Message;
use mutation\translate\models\SourceMessage;
use Yiisoft\Translator\MessageReaderInterface;

/**
 * Reads the translations of the database, for the translator of Craft (one `CategorySource` per category).
 *
 * A message without a translation in a language (empty) returns null, so the translator falls back like for the other
 * translations of Craft 6: to the other message sources (the PHP translation files of the `site` category), to the parent
 * locale (e.g. `fr-CA` to `fr`), then to the app's fallback locale.
 */
class DbMessageReader implements MessageReaderInterface
{
    /**
     * @var array<string, array<string, string|null>> The translations, by category and locale, indexed by message (null
     *                                                when the message has no translation in the locale)
     */
    private array $translations = [];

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
        return $this->loadTranslations($category, $locale)[$id] ?? null;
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
        // Usually known from the translations already loaded: a message has a row in each site language (an empty one without
        // a translation), so the missing translations of the translator don't need another query
        foreach ($this->translations[$category] ?? [] as $translations) {
            if (array_key_exists($message, $translations)) {
                return true;
            }
        }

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
     * Forgets the loaded translations, e.g. after they're saved, also the ones Craft's I18N remembers.
     *
     * @internal
     */
    public function reset(): void
    {
        $this->translations = [];
        $this->messages = [];

        // I18N remembers the translations without parameters for the process, and only forgets them when sources are added
        if (app()->resolved(I18N::class)) {
            app(I18N::class)->addCategorySources();
        }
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
