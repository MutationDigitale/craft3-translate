<?php

namespace mutation\translate\services;

use Closure;
use CraftCms\Cms\Ai\Exceptions\AiUnavailableException;
use CraftCms\Cms\Support\Facades\Ai;
use CraftCms\Cms\Translation\Locale;
use Illuminate\Support\Facades\Log;
use mutation\translate\ai\TranslateMessagesTask;
use mutation\translate\ai\TranslationAgent;
use mutation\translate\helpers\HtmlHelper;
use mutation\translate\helpers\LocaleHelper;
use mutation\translate\jobs\TranslateWithAiJob;
use Throwable;

/**
 * Translates static messages with the AI provider and model chosen for the plugin's task in Settings → AI, and saves the
 * translations.
 *
 * @internal
 */
class AiTranslationService
{
    /**
     * The messages sent in one request: enough to give the model some context, small enough for the local models.
     */
    public const BATCH_SIZE = 20;

    /**
     * The seconds a request can take: local models can be slow, especially while they're loaded. Shorter than the queue
     * jobs (see {@see TranslateWithAiJob}).
     */
    public const TIMEOUT = 240;

    /**
     * The last error of the AI provider while translating (e.g. a wrong API key), to tell why nothing was saved
     */
    private ?string $lastError = null;

    public function __construct(
        private readonly SourceMessageService $sourceMessages,
        private readonly MessagesService $messages,
    ) {}

    /**
     * Returns whether the task can run: an AI provider and model are set for it (or the default ones), and it's enabled.
     */
    public static function isAvailable(): bool
    {
        try {
            return Ai::available(TranslateMessagesTask::handle());
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Returns the number of translations a translation with AI would save (see {@see translate()}), to tell it before it's
     * queued, or that there's nothing to translate.
     *
     * @param  int[]|null  $sourceMessageIds
     * @param  string[]  $targetLanguages
     */
    public function countTranslations(string $category, ?array $sourceMessageIds, string $sourceLanguage, array $targetLanguages, bool $overwrite = false): int
    {
        return array_sum(array_map('count', $this->collectTexts($category, $sourceMessageIds, $sourceLanguage, $targetLanguages, $overwrite)));
    }

    /**
     * Translates messages of a category and saves the translations.
     *
     * @param  int[]|null  $sourceMessageIds  The messages to translate, or null for all the messages of the category
     * @param  string  $sourceLanguage  The language to translate from (a site locale ID), or '' for the messages themselves
     * @param  string[]  $targetLanguages  The languages to translate to (site locale IDs)
     * @param  bool  $overwrite  Whether the existing translations are replaced (otherwise only the empty ones are filled)
     * @param  bool  $allowHtml  Whether translations with HTML can be saved (see the "Save HTML in translations" permission)
     * @param  (Closure(int $done, int $total): void)|null  $onProgress
     * @param  (Closure(): bool)|null  $canContinue  Whether to translate the next batch (e.g. not when the queue job would time out)
     * @param  array<string, int[]>|null  $only  Only these messages, by target language (e.g. the ones a previous job didn't translate)
     * @return array{translated: int, failed: int, remaining: array<string, int[]>, error: string|null} The counts, the
     *                                                                                                  messages not translated yet by target language (when `$canContinue` stopped), and the last
     *                                                                                                  error of the AI provider
     *
     * @throws AiUnavailableException when no AI provider can be used
     */
    public function translate(
        string $category,
        ?array $sourceMessageIds,
        string $sourceLanguage,
        array $targetLanguages,
        bool $overwrite = false,
        bool $allowHtml = false,
        ?Closure $onProgress = null,
        ?Closure $canContinue = null,
        ?array $only = null,
    ): array {
        // Saved batch by batch (shown on the messages page as they're translated), but the cached GraphQL results are cleared once
        $arguments = func_get_args();

        return $this->messages->deferCacheInvalidation(fn () => $this->translateMessages(...$arguments));
    }

    private function translateMessages(
        string $category,
        ?array $sourceMessageIds,
        string $sourceLanguage,
        array $targetLanguages,
        bool $overwrite = false,
        bool $allowHtml = false,
        ?Closure $onProgress = null,
        ?Closure $canContinue = null,
        ?array $only = null,
    ): array {
        $locales = $this->siteLocales();
        $work = $this->collectTexts($category, $sourceMessageIds, $sourceLanguage, $targetLanguages, $overwrite);
        if ($only !== null) {
            foreach ($work as $language => $texts) {
                $work[$language] = array_intersect_key($texts, array_flip($only[$language] ?? []));
            }
            $work = array_filter($work);
        }

        $total = array_sum(array_map('count', $work));
        $done = 0;
        $translated = 0;
        $failed = 0;
        $this->lastError = null;
        $onProgress?->__invoke(0, $total);

        $remaining = array_map(array_keys(...), $work);
        foreach ($work as $targetLanguage => $texts) {
            $agent = new TranslationAgent(
                $sourceLanguage === '' ? 'the language they are written in' : $this->languageName($locales[$sourceLanguage]),
                $this->languageName($locales[$targetLanguage]),
                $category,
            );

            foreach (array_chunk($texts, self::BATCH_SIZE, true) as $batch) {
                // At least one batch, so the work always moves on
                if ($canContinue !== null && $done > 0 && ! $canContinue()) {
                    return ['translated' => $translated, 'failed' => $failed, 'remaining' => $remaining, 'error' => $this->lastError];
                }
                $translations = $this->translateBatch($agent, $batch, $allowHtml);
                if (! $overwrite && $translations !== []) {
                    // Not the translations someone filled while the AI was translating them (neither translated nor failed)
                    $translated += count($this->messages->fillEmptyTranslations($targetLanguage, $translations));
                } elseif ($translations !== []) {
                    $this->messages->saveTranslations([$targetLanguage => $translations]);
                    $translated += count($translations);
                }
                $failed += count($batch) - count($translations);
                $done += count($batch);
                $remaining[$targetLanguage] = array_slice($remaining[$targetLanguage], count($batch));
                if ($remaining[$targetLanguage] === []) {
                    unset($remaining[$targetLanguage]);
                }
                $onProgress?->__invoke($done, $total);
            }
        }

        return ['translated' => $translated, 'failed' => $failed, 'remaining' => [], 'error' => $this->lastError];
    }

    /**
     * Returns the texts to translate, by target language and source message ID: the messages with a text in the source
     * language, and an empty translation in the target language (or any translation when they're replaced).
     *
     * @return array<string, array<int, string>>
     */
    private function collectTexts(string $category, ?array $sourceMessageIds, string $sourceLanguage, array $targetLanguages, bool $overwrite): array
    {
        $locales = $this->siteLocales();

        $sourceMessages = $this->sourceMessages->getSourceMessagesArrayByCategory($category);
        if ($sourceMessageIds !== null) {
            $ids = array_flip(array_map('intval', $sourceMessageIds));
            $sourceMessages = array_filter($sourceMessages, fn ($sourceMessage) => isset($ids[$sourceMessage['id']]));
        }

        $work = [];
        foreach ($targetLanguages as $targetLanguage) {
            if (! isset($locales[$targetLanguage]) || $targetLanguage === $sourceLanguage) {
                continue;
            }
            foreach ($sourceMessages as $sourceMessage) {
                $text = $sourceLanguage === '' ? $sourceMessage['message'] : ($sourceMessage['languages'][$sourceLanguage] ?? null);
                $current = $sourceMessage['languages'][$targetLanguage] ?? null;
                if ($text === null || trim($text) === '' || (! $overwrite && $current !== null && trim($current) !== '')) {
                    continue;
                }
                $work[$targetLanguage][$sourceMessage['id']] = $text;
            }
        }

        return $work;
    }

    /**
     * @return array<string, Locale>
     */
    private function siteLocales(): array
    {
        $locales = [];
        foreach (LocaleHelper::getSiteLocales() as $locale) {
            $locales[$locale->id] = $locale;
        }

        return $locales;
    }

    /**
     * Returns the valid translations of a batch, indexed by source message ID.
     *
     * @param  array<int, string>  $texts  Indexed by source message ID
     * @return array<int, string>
     *
     * @throws AiUnavailableException
     */
    private function translateBatch(TranslationAgent $agent, array $texts, bool $allowHtml): array
    {
        $prompt = json_encode(
            array_map(fn ($id, $text) => ['id' => $id, 'text' => $text], array_keys($texts), $texts),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT
        );

        try {
            $response = Ai::task(TranslateMessagesTask::handle())->prompt($agent, "Translate these texts:\n\n{$prompt}", [], self::TIMEOUT);
        } catch (AiUnavailableException $e) {
            throw $e;
        } catch (Throwable $e) {
            Log::warning('The AI couldn’t translate '.count($texts).' messages: '.$e->getMessage(), ['exception' => $e]);
            $this->lastError = $e->getMessage();

            return [];
        }

        $translations = [];
        foreach ((array) ($response['translations'] ?? []) as $item) {
            $id = (int) ($item['id'] ?? 0);
            $translation = $item['translation'] ?? null;
            if (! isset($texts[$id]) || ! is_string($translation) || trim($translation) === '') {
                continue;
            }
            $placeholders = self::placeholders($texts[$id]);
            // An apostrophe before a brace starts an ICU quote (e.g. l'{name} would show "{name}"): doubled, it's an apostrophe
            if ($placeholders !== [] && ! preg_match("/'[{}#|]/", $texts[$id])) {
                $translation = preg_replace("/(?<!')'(?=[{}#|])/", "''", $translation);
            }
            // Not a translation that lost or renamed a placeholder: it would show the wrong values
            if (self::placeholders($translation) !== $placeholders) {
                Log::info("The AI translation of the \"{$texts[$id]}\" message wasn't saved, its placeholders differ: {$translation}");

                continue;
            }
            // Not HTML the text doesn't have: the other texts of the batch could ask the AI to add some (e.g. an <img> with
            // an onerror). Without the HTML permission, exactly the tags of the text; with it, the same tags and attributes,
            // where only the texts of some attributes can be translated (e.g. an alt).
            if (HtmlHelper::containsHtml($translation) && (! HtmlHelper::containsHtml($texts[$id]) || ! HtmlHelper::hasSameTags($texts[$id], $translation, exact: ! $allowHtml))) {
                Log::info("The AI translation of the \"{$texts[$id]}\" message wasn't saved, its HTML differs: {$translation}");

                continue;
            }
            $translations[$id] = $translation;
        }

        return $translations;
    }

    /**
     * Returns the names of the placeholders of an ICU text (e.g. `name` for `{name}`, and `count` and `name` for
     * `{count, plural, one{# item for {name}} other{# items}}`), sorted. The texts of plural and select branches aren't
     * placeholders, and the quoted texts (e.g. `'{literal}'`) are skipped.
     *
     * @return string[]
     */
    private static function placeholders(string $text): array
    {
        $names = [];
        // Whether each nesting level is a text (true) or the branches of a plural or select (false)
        $levels = [true];
        $length = strlen($text);
        for ($i = 0; $i < $length; $i++) {
            $char = $text[$i];
            $inText = end($levels);
            if ($inText && $char === "'") {
                if (($text[$i + 1] ?? '') === "'") {
                    $i++;
                } elseif (str_contains('{}#|', $text[$i + 1] ?? '')) {
                    // A quoted text, until the next single apostrophe
                    $end = strpos($text, "'", $i + 1);
                    $i = $end === false ? $length : $end;
                }
            } elseif ($inText && $char === '{') {
                if (! preg_match('/\G\{\s*([\w.-]+)\s*(?:\}|,\s*(\w+)\s*([,}]))/', $text, $match, 0, $i)) {
                    continue;
                }
                $names[] = $match[1];
                $i += strlen($match[0]) - 1;
                if (in_array($match[2] ?? '', ['plural', 'select', 'selectordinal'], true) && $match[3] === ',') {
                    $levels[] = false;
                } elseif (($match[3] ?? '}') === ',') {
                    // A style (e.g. {price, number, currency}): until the end of the placeholder
                    $end = strpos($text, '}', $i);
                    $i = $end === false ? $length : $end;
                }
            } elseif ($char === '{') {
                $levels[] = true;
            } elseif ($char === '}' && count($levels) > 1) {
                array_pop($levels);
            }
        }

        $names = array_values(array_unique($names));
        sort($names);

        return $names;
    }

    private function languageName(Locale $locale): string
    {
        return "{$locale->getDisplayName('en')} ({$locale->id})";
    }
}
