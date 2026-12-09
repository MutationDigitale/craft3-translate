<?php

namespace mutation\translate\services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use mutation\translate\helpers\CsvHelper;
use mutation\translate\helpers\HtmlHelper;
use mutation\translate\helpers\LocaleHelper;
use mutation\translate\helpers\TranslationFileHelper;
use mutation\translate\models\Settings;
use mutation\translate\models\SourceMessage;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\StringValueBinder;
use PhpOffice\PhpSpreadsheet\Reader\Csv;
use Throwable;

use function CraftCms\Cms\t;

class ImportService
{
    public function __construct(
        private readonly MessagesService $messages,
        private readonly SourceMessageService $sourceMessages,
        private readonly Settings $settings,
    ) {}

    /**
     * Imports the PHP translation files (e.g. `lang/fr/site.php`) in the database: their messages are added, and their
     * translations fill the empty ones (the translations of the database are kept). A language without its own file uses the
     * one of its parent language (e.g. `lang/fr/site.php` for `fr-CA`), unless the parent is imported too: the site falls
     * back to the parent's translations then.
     *
     * @param  string[]|null  $categories  The categories imported, or null for all the categories of the settings
     * @param  string[]|null  $languages  The languages imported, or null for all the site languages
     * @return int|null The number of translations added or updated, or null on an error (logged)
     */
    public function importPhpTranslationsToDatabase(?array $categories = null, ?array $languages = null): ?int
    {
        try {
            $locales = self::onlyIn(LocaleHelper::getSiteLocaleIds(), $languages);
            $categories = self::onlyIn($this->settings->getCategories(), $categories);

            $count = 0;
            foreach ($categories as $category) {
                $messages = [];
                foreach ($locales as $locale) {
                    $categoryFile = TranslationFileHelper::getCategoryFile($locale, $category);

                    // E.g. set in the config file: the file would be outside the translations folder
                    if ($categoryFile === null) {
                        Log::warning("Skipped the \"{$category}\" category, its file would be outside the translations folder.");

                        continue 2;
                    }

                    if (! file_exists($categoryFile)) {
                        $categoryFile = $this->parentCategoryFile($locale, $category, $locales);
                    }

                    if ($categoryFile === null || ! file_exists($categoryFile)) {
                        continue;
                    }

                    $siteCategoryTranslations = include $categoryFile;
                    if (! is_array($siteCategoryTranslations)) {
                        continue;
                    }

                    foreach ($siteCategoryTranslations as $key => $translation) {
                        if ($translation !== null && ! is_scalar($translation)) {
                            Log::warning("Skipped the \"{$key}\" translation of {$categoryFile}, it isn't a string.");

                            continue;
                        }
                        $messages[$key]['message'] = (string) $key;
                        $messages[$key]['languages'][$locale] = $translation;
                    }
                }

                $result = $this->messages->importMessages($category, array_values($messages), false);
                $count += $result['added'] + $result['updated'];
            }

            return $count;
        } catch (Throwable $e) {
            Log::error('Translations couldn’t be imported to the database: '.$e->getMessage(), ['exception' => $e]);

            return null;
        }
    }

    /**
     * Returns the file of a category in the first parent of a language with one, like Craft's translator falls back (e.g.
     * `sr-Latn` before `sr` for `sr-Latn-RS`), or null when a parent is imported too: its own translations are imported,
     * and the site falls back to them.
     *
     * @param  string[]  $importedLanguages
     */
    private function parentCategoryFile(string $language, string $category, array $importedLanguages): ?string
    {
        foreach (LocaleHelper::parentLocales($language) as $parent) {
            if (in_array($parent, $importedLanguages, true)) {
                return null;
            }
            $file = TranslationFileHelper::getCategoryFile($parent, $category);
            if ($file !== null && file_exists($file)) {
                return $file;
            }
        }

        return null;
    }

    /**
     * Returns the values of a list that are in another one (all of them when it's null), in the order of the list.
     *
     * @param  string[]  $values
     * @param  string[]|null  $only
     * @return string[]
     */
    private static function onlyIn(array $values, ?array $only): array
    {
        return $only === null ? $values : array_values(array_filter($values, fn (string $value) => in_array($value, $only, true)));
    }

    /**
     * Imports a CSV file in a category: the first column is the key, followed by a column for each language, matched by header
     * (see {@see getLanguageHeaders()}). A file without a recognized language column isn't imported.
     *
     * @param  string[]|null  $languages  The languages imported, or null for all the site languages
     * @return array{created: int, added: int, updated: int, ignoredColumns: string[]}
     *
     * @throws InvalidArgumentException if the file can't be read
     *
     * @internal
     */
    public function importCsv(string $path, string $category, ?array $languages = null): array
    {
        $contents = $this->checkCsvFile($path);
        $escapeCharacter = $this->getEscapeCharacter($contents);
        // Not kept in memory while the file is read
        unset($contents);

        $reader = new Csv;
        $reader->setReadDataOnly(true);
        $reader->setEscapeCharacter($escapeCharacter);
        // Spreadsheet apps don't always save as UTF-8 (e.g. Excel saves "CSV (Comma delimited)" files as Windows-1252)
        $reader->setInputEncoding(Csv::GUESS_ENCODING);
        $reader->setFallbackEncoding('CP1252');
        // Keep every value as is (e.g. "007" or "=foo" shouldn't be converted to a number or a formula)
        $reader->setValueBinder((new StringValueBinder)->setConversionForAllValueTypes(true));

        try {
            $rows = $reader->load($path)->getActiveSheet()->toArray(null, false, false);
        } catch (Throwable $e) {
            Log::warning("Couldn't read the imported CSV file: {$e->getMessage()}");
            throw new InvalidArgumentException(t('The file couldn’t be read as a CSV file.', category: 'translations-admin'), 0, $e);
        }

        $this->checkUnclosedQuotes($path, (string) $reader->getDelimiter(), $escapeCharacter);
        $this->checkCutValues($rows);

        $headers = array_map(fn ($header) => trim((string) $header), array_shift($rows) ?? []);
        $languageNames = $this->getLanguageNames();

        $columns = $this->getLanguageColumns($headers, $languageNames);
        // Only the languages the user can save translations in (the other columns are ignored, and told)
        if ($languages !== null) {
            $languageColumns = $columns;
            $columns = array_filter($columns, fn (string $locale) => in_array($locale, $languages, true));

            // The file has languages, but the user can't save any of them: not the "no language column" error
            if ($languageColumns !== [] && $columns === []) {
                throw new InvalidArgumentException(t('You aren’t allowed to save the translations of the languages of this file ({languages}).', category: 'translations-admin', parameters: [
                    'languages' => implode(', ', array_unique($languageColumns)),
                ]));
            }
        }

        // Not imported by position: the translations would be saved in the wrong languages if the columns aren't in the
        // order of the site languages
        if (count($columns) === 0) {
            $example = LocaleHelper::getSiteLocales()[0];
            throw new InvalidArgumentException(t('No column of the file is a language of the sites. The first row must be the headers: the key, then the language names (e.g. “{name}”) or IDs (e.g. “{id}”).', category: 'translations-admin', parameters: [
                'name' => $example->getDisplayName(),
                'id' => $example->id,
            ]));
        }

        $keysWithCarriageReturns = $this->getKeysWithCarriageReturns($category);
        $translationsWithCarriageReturns = $this->getTranslationsWithCarriageReturns($category);

        $messages = [];
        foreach ($rows as $row) {
            $key = CsvHelper::unescapeFormula((string) ($row[0] ?? ''));
            $key = $keysWithCarriageReturns[$key] ?? $key;
            $currentTranslations = $translationsWithCarriageReturns[SourceMessage::hash($key)] ?? [];

            $languages = [];
            foreach ($columns as $index => $language) {
                // Without the apostrophe the export adds before the values that would be run as formulas
                $translation = isset($row[$index]) ? CsvHelper::unescapeFormula((string) $row[$index]) : null;

                // The CSV reader gives the line breaks as \n: a translation with \r\n that only differs by them is unchanged
                $current = $currentTranslations[$language] ?? null;
                if ($current !== null && $translation === preg_replace('/\r\n?/', "\n", $current)) {
                    $translation = $current;
                }

                $languages[$language] = $translation;
            }

            $messages[] = [
                'message' => $key,
                'languages' => $languages,
            ];
        }

        // Nothing is imported when a new or changed translation has HTML the user isn't allowed to save. The unchanged ones are
        // left as is, so a file exported from the category can always be imported again.
        $canSaveHtml = HtmlHelper::canSaveHtml();
        $ids = null;
        $currentTranslations = null;
        $isUnchanged = function (string $message, string $language, ?string $translation) use ($category, &$ids, &$currentTranslations): bool {
            // Loaded only when a translation needs it
            $ids ??= $this->sourceMessages->getSourceMessageIdsByCategory($category);
            $currentTranslations ??= $this->sourceMessages->getTranslationsByCategory($category);
            $id = $ids[SourceMessage::hash($message)] ?? null;

            return $id !== null && $translation === ($currentTranslations[$id][$language] ?? null);
        };
        foreach ($messages as $item) {
            foreach ($item['languages'] as $language => $translation) {
                if ($canSaveHtml || ! HtmlHelper::containsHtml($translation) || $isUnchanged($item['message'], $language, $translation)) {
                    continue;
                }
                throw new InvalidArgumentException(t('You aren’t allowed to save HTML in the translations (“{translation}” of “{key}”).', [
                    'translation' => mb_strimwidth((string) $translation, 0, 80, '…'),
                    'key' => mb_strimwidth($item['message'], 0, 80, '…'),
                ], 'translations-admin'));
            }
        }

        $result = $this->messages->importMessages($category, $messages);
        $result['ignoredColumns'] = array_values(array_filter(
            array_diff_key(array_slice($headers, 1, null, true), $columns),
            fn ($header) => $header !== ''
        ));

        return $result;
    }

    /**
     * Rejects the files that aren't text (e.g. an image or an Excel file renamed `.csv`): they would be read as CSV, and add
     * junk keys. Returns the contents of the file.
     */
    private function checkCsvFile(string $path): string
    {
        $contents = @file_get_contents($path);
        if ($contents === false) {
            throw new InvalidArgumentException(t('The file couldn’t be read as a CSV file.', category: 'translations-admin'));
        }

        // UTF-16 files have null bytes, the other text files don't have control characters (except tabs and line breaks)
        if (! self::isUtf16($contents) && preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $contents)) {
            throw new InvalidArgumentException(t('The file isn’t a CSV file. Save it as CSV in your spreadsheet app (e.g. “CSV UTF-8” in Excel).', category: 'translations-admin'));
        }

        return $contents;
    }

    /**
     * Whether a file's contents start with a UTF-16 BOM
     */
    private static function isUtf16(string $contents): bool
    {
        return str_starts_with($contents, "\xFF\xFE") || str_starts_with($contents, "\xFE\xFF");
    }

    /**
     * Returns the escape character of the reader: none for the files with a BOM (the exports since 4.3.0, and the spreadsheet
     * apps), where the quotes in values are doubled like the CSV standard, and a backslash for the other files, like the
     * exports of the previous versions (written with PHP's default escape character, so a `\"` in a value isn't doubled) and
     * the reader of these versions.
     */
    private function getEscapeCharacter(string $contents): string
    {
        // PHP 9 drops the escape character of the CSV functions
        if (PHP_VERSION_ID >= 90000) {
            return '';
        }

        $hasBom = str_starts_with($contents, "\xEF\xBB\xBF") || self::isUtf16($contents);

        return $hasBom ? '' : '\\';
    }

    /**
     * Refuses a file with a value of the most characters a spreadsheet cell can have (32,767): the CSV reader cuts the longer
     * values, so it may have been cut (e.g. a long translation exported from the database), and importing it would save the
     * cut value, or add the cut key as a new message.
     *
     * @throws InvalidArgumentException
     */
    private function checkCutValues(array $rows): void
    {
        foreach (array_values($rows) as $index => $row) {
            foreach ($row as $value) {
                if (is_string($value) && mb_strlen($value) >= DataType::MAX_STRING_LENGTH) {
                    throw new InvalidArgumentException(t('A value on row {row} of the file is too long: a CSV file can only be imported with values of less than {max, number} characters. Translate it in the control panel instead.', [
                        'row' => $index + 1,
                        'max' => DataType::MAX_STRING_LENGTH,
                    ], 'translations-admin'));
                }
            }
        }
    }

    /**
     * Rejects the files with a quote that isn't closed: the reader takes the rest of the file as one value (e.g. a key with
     * all the next rows).
     *
     * @param  string  $delimiter  The delimiter detected by the reader
     * @param  string  $escapeCharacter  The escape character of the reader
     */
    private function checkUnclosedQuotes(string $path, string $delimiter, string $escapeCharacter): void
    {
        $contents = (string) @file_get_contents($path);
        $text = self::isUtf16($contents) ? mb_convert_encoding($contents, 'UTF-8', 'UTF-16') : $contents;

        $line = $this->getUnclosedQuoteLine($text, $delimiter, $escapeCharacter);
        if ($line !== null) {
            throw new InvalidArgumentException(t('The quote on line {line} of the file isn’t closed. The values with quotes must be enclosed in quotes, with their quotes doubled (e.g. "Say ""hello""").', category: 'translations-admin', parameters: [
                'line' => $line,
            ]));
        }
    }

    /**
     * Returns the line of the quote that isn't closed, if any. Like the reader, a quote at the start of a value (after a
     * delimiter or a line break, and the spaces or tabs the reader skips) opens a quoted value, a doubled quote in it is a
     * quote, the character after the escape character in it is a character (e.g. the quote of `\"`), and the other quotes
     * are characters.
     */
    private function getUnclosedQuoteLine(string $text, string $delimiter, string $escapeCharacter = ''): ?int
    {
        $text = str_starts_with($text, "\xEF\xBB\xBF") ? substr($text, 3) : $text;
        $openedAt = null;
        $position = 0;
        $length = strlen($text);

        while ($position < $length) {
            // In a quoted value, the escape character also matters
            $position += strcspn($text, $openedAt !== null ? '"'.$escapeCharacter : '"', $position);
            if ($position >= $length) {
                break;
            }

            if ($openedAt === null) {
                if ($this->isAtValueStart($text, $position, $delimiter)) {
                    $openedAt = $position;
                }
            } elseif ($text[$position] !== '"') {
                // The escape character: the next character is a character
                $position++;
            } elseif (($text[$position + 1] ?? '') === '"') {
                $position++;
            } else {
                $openedAt = null;
            }
            $position++;
        }

        return $openedAt === null ? null : substr_count($text, "\n", 0, $openedAt) + 1;
    }

    /**
     * Returns whether a position is at the start of a value: after a delimiter or a line break, skipping the spaces and tabs
     * before it like the reader (unless they're the delimiter).
     */
    private function isAtValueStart(string $text, int $position, string $delimiter): bool
    {
        $before = $position - 1;
        while ($before >= 0 && ($text[$before] === ' ' || $text[$before] === "\t") && $text[$before] !== $delimiter) {
            $before--;
        }

        return $before < 0 || $text[$before] === $delimiter || $text[$before] === "\n" || $text[$before] === "\r";
    }

    /**
     * Returns the keys of a category with `\r\n` line breaks, indexed by the key the CSV reader gives for them (it reads the
     * line breaks as `\n`), so they're updated instead of being added again with `\n`.
     *
     * @return array<string, string>
     */
    private function getKeysWithCarriageReturns(string $category): array
    {
        $keys = DB::table(SourceMessage::TABLE)
            ->where('category', $category)
            ->orderBy('id')
            ->pluck('message')
            ->all();

        $keysWithCarriageReturns = [];
        foreach ($keys as $key) {
            if ($key !== null && str_contains($key, "\r")) {
                $keysWithCarriageReturns[preg_replace('/\r\n?/', "\n", $key)] ??= $key;
            }
        }

        // A key that also exists with `\n` is that one
        foreach ($keys as $key) {
            unset($keysWithCarriageReturns[$key]);
        }

        return $keysWithCarriageReturns;
    }

    /**
     * Returns the translations of a category with `\r\n` line breaks (e.g. saved by the control panel of the previous
     * versions), indexed by key hash and language, so an import that only reads their line breaks as `\n` doesn't update them.
     *
     * @return array<string, array<string, string>>
     */
    private function getTranslationsWithCarriageReturns(string $category): array
    {
        $translationsById = $this->sourceMessages->getTranslationsByCategory($category);

        $translations = [];
        foreach ($this->sourceMessages->getSourceMessageIdsByCategory($category) as $hash => $id) {
            foreach ($translationsById[$id] ?? [] as $language => $translation) {
                if ($translation !== null && str_contains($translation, "\r")) {
                    $translations[$hash][$language] = $translation;
                }
            }
        }

        return $translations;
    }

    /**
     * Returns the headers of the language columns, for each site locale: the name of the language in itself (e.g. `français`,
     * used by the exports), in the other site languages (e.g. `anglais` for English, on a site in French) and in English (e.g.
     * `French`), and the locale ID (e.g. `fr`). They don't depend on the control panel language of the user.
     *
     * @return array<string, string[]> The headers, indexed by locale ID
     *
     * @internal
     */
    public function getLanguageHeaders(): array
    {
        $siteLocales = LocaleHelper::getSiteLocales();
        $headers = [];
        foreach ($siteLocales as $locale) {
            $names = [$locale->getDisplayName()];
            foreach ($siteLocales as $otherLocale) {
                $names[] = $locale->getDisplayName($otherLocale->id);
            }
            $names[] = $locale->getDisplayName('en');
            $names[] = $locale->id;

            $headers[$locale->id] = array_values(array_unique($names));
        }

        return $headers;
    }

    /**
     * @return array<string, string> The locale IDs, indexed by normalized header
     */
    private function getLanguageNames(): array
    {
        $names = [];
        foreach ($this->getLanguageHeaders() as $localeId => $headers) {
            foreach ($headers as $header) {
                // The first locale wins when two have the same name (e.g. the ID of one is the name of another)
                $names[$this->normalizeHeader($header)] ??= $localeId;
            }
        }

        return $names;
    }

    /**
     * Returns a header without case nor extra spaces (e.g. ` Français  (Canada) ` becomes `français (canada)`).
     */
    private function normalizeHeader(string $header): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $header)));
    }

    /**
     * Maps the CSV columns to the site locales, by header (see {@see getLanguageNames()}).
     *
     * @param  array<string, string>  $languageNames
     * @return array<int, string> The locale IDs, indexed by column
     */
    private function getLanguageColumns(array $headers, array $languageNames): array
    {
        $columns = [];
        foreach (array_slice($headers, 1, null, true) as $index => $header) {
            $locale = $languageNames[$this->normalizeHeader($header)] ?? null;
            if ($locale !== null && ! in_array($locale, $columns, true)) {
                $columns[$index] = $locale;
            }
        }

        return $columns;
    }
}
