<?php

namespace mutation\translate\services;

use Craft;
use craft\db\Query;
use mutation\translate\helpers\CsvHelper;
use mutation\translate\helpers\HtmlHelper;
use mutation\translate\helpers\LocaleHelper;
use mutation\translate\helpers\TranslationFileHelper;
use mutation\translate\models\SourceMessage;
use mutation\translate\Translate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\StringValueBinder;
use PhpOffice\PhpSpreadsheet\Reader\Csv;
use Throwable;
use yii\base\Component;
use yii\base\InvalidArgumentException;

class ImportService extends Component
{
    /**
     * Imports the PHP translation files (e.g. `translations/fr/site.php`) in the database: their messages are added, and their
     * translations fill the empty ones (the translations of the database are kept). A language without its own file uses the
     * one of its language (e.g. `translations/fr/site.php` for `fr-CA`).
     *
     * @param string[]|null $categories The categories imported, or null for all the categories of the settings
     * @param string[]|null $languages The languages imported, or null for all the site languages
     * @return int|null The number of translations added or updated, or null on an error (logged)
     */
    public function importPhpTranslationsToDatabase(?array $categories = null, ?array $languages = null): ?int
    {
        try {
            $locales = LocaleHelper::getSiteLocaleIds();
            if ($languages !== null) {
                $locales = array_values(array_intersect($locales, $languages));
            }
            $settingsCategories = Translate::getInstance()->settings->getCategories();
            $categories = $categories === null ? $settingsCategories : array_values(array_intersect($settingsCategories, $categories));

            $count = 0;
            foreach ($categories as $category) {
                $messages = [];
                foreach ($locales as $locale) {
                    $categoryFile = TranslationFileHelper::getCategoryFile($locale, $category);

                    // E.g. set in the config file: the file would be outside the translations folder
                    if ($categoryFile === null) {
                        Craft::warning("Skipped the \"{$category}\" category, its file would be outside the translations folder.", __METHOD__);
                        continue 2;
                    }

                    // Check for fallback language if file doesn't exist
                    if (str_contains($locale, '-') && !file_exists($categoryFile)) {
                        $categoryFile = TranslationFileHelper::getCategoryFile(explode('-', $locale)[0], $category);
                    }

                    if ($categoryFile === null || !file_exists($categoryFile)) {
                        continue;
                    }

                    $siteCategoryTranslations = include($categoryFile);
                    if (!is_array($siteCategoryTranslations)) {
                        continue;
                    }

                    foreach ($siteCategoryTranslations as $key => $translation) {
                        if ($translation !== null && !is_scalar($translation)) {
                            Craft::warning("Skipped the \"{$key}\" translation of {$categoryFile}, it isn't a string.", __METHOD__);
                            continue;
                        }
                        $messages[$key]['message'] = (string)$key;
                        $messages[$key]['languages'][$locale] = $translation;
                    }
                }

                $result = Translate::getInstance()->messages->importMessages($category, array_values($messages), false);
                $count += $result['added'] + $result['updated'];
            }

            return $count;
        } catch (Throwable $e) {
            Craft::error('Translations couldn’t be imported to the database: ' . $e->getMessage(), __METHOD__);
            Craft::$app->getErrorHandler()->logException($e);
            return null;
        }
    }

    /**
     * Imports a CSV file in a category: the first column is the key, followed by a column for each language, matched by header
     * (see {@see getLanguageHeaders()}). A file without a recognized language column isn't imported.
     *
     * @param string[]|null $languages The languages imported (e.g. the ones the user can save), or null for all the site languages
     * @param bool $allowHtml Whether new or changed translations can have HTML (see [[HtmlHelper::canSaveHtml()]])
     * @return array{created: int, added: int, updated: int, ignoredColumns: string[]}
     * @throws InvalidArgumentException if the file can't be read
     *
     * @internal
     */
    public function importCsv(string $path, string $category, ?array $languages = null, bool $allowHtml = true): array
    {
        $this->checkCsvFile($path);

        $escapeCharacter = $this->getEscapeCharacter($path);

        $reader = new Csv();
        $reader->setReadDataOnly(true);
        $reader->setEscapeCharacter($escapeCharacter);
        // Spreadsheet apps don't always save as UTF-8 (e.g. Excel saves "CSV (Comma delimited)" files as Windows-1252)
        $reader->setInputEncoding(Csv::GUESS_ENCODING);
        $reader->setFallbackEncoding('CP1252');
        // Keep every value as is (e.g. "007" or "=foo" shouldn't be converted to a number or a formula)
        $reader->setValueBinder((new StringValueBinder())->setConversionForAllValueTypes(true));

        try {
            $rows = $reader->load($path)->getActiveSheet()->toArray(null, false, false);
        } catch (Throwable $e) {
            Craft::warning("Couldn't read the imported CSV file: {$e->getMessage()}", __METHOD__);
            throw new InvalidArgumentException(Craft::t('translations-admin', 'The file couldn’t be read as a CSV file.'), 0, $e);
        }

        $this->checkUnclosedQuotes($path, (string)$reader->getDelimiter(), $escapeCharacter);
        $this->checkCutValues($rows);

        $headers = array_map(fn($header) => trim((string)$header), array_shift($rows) ?? []);
        $languageNames = $this->getLanguageNames();

        $columns = $this->getLanguageColumns($headers, $languageNames);
        // Only the languages the user can save translations in (the other columns are ignored, and told)
        if ($languages !== null) {
            $languageColumns = $columns;
            $columns = array_filter($columns, fn(string $locale) => in_array($locale, $languages, true));

            // The file has languages, but the user can't save any of them: not the "no language column" error
            if ($languageColumns !== [] && $columns === []) {
                throw new InvalidArgumentException(Craft::t('translations-admin', 'You aren’t allowed to save the translations of the languages of this file ({languages}).', [
                    'languages' => implode(', ', array_unique($languageColumns)),
                ]));
            }
        }

        // Not imported by position: the translations would be saved in the wrong languages if the columns aren't in the
        // order of the site languages
        if (count($columns) === 0) {
            $example = LocaleHelper::getSiteLocales()[0];
            throw new InvalidArgumentException(Craft::t('translations-admin', 'No column of the file is a language of the sites. The first row must be the headers: the key, then the language names (e.g. “{name}”) or IDs (e.g. “{id}”).', [
                'name' => $example->getDisplayName(),
                'id' => $example->id,
            ]));
        }

        $keysWithCarriageReturns = $this->getKeysWithCarriageReturns($category);
        $translationsWithCarriageReturns = $this->getTranslationsWithCarriageReturns($category);

        $messages = [];
        foreach ($rows as $row) {
            $key = CsvHelper::unescapeFormula((string)($row[0] ?? ''));
            $key = $keysWithCarriageReturns[$key] ?? $key;
            $currentTranslations = $translationsWithCarriageReturns[SourceMessage::hash($key)] ?? [];

            $rowLanguages = [];
            foreach ($columns as $index => $language) {
                // Without the apostrophe the export adds before the values that would be run as formulas
                $translation = isset($row[$index]) ? CsvHelper::unescapeFormula((string)$row[$index]) : null;

                // The CSV reader gives the line breaks as \n: a translation with \r\n that only differs by them is unchanged
                $current = $currentTranslations[$language] ?? null;
                if ($current !== null && $translation === preg_replace('/\r\n?/', "\n", $current)) {
                    $translation = $current;
                }

                $rowLanguages[$language] = $translation;
            }

            $messages[] = [
                'message' => $key,
                'languages' => $rowLanguages,
            ];
        }

        // Nothing is imported when a new or changed translation has HTML the user isn't allowed to save. The unchanged ones are
        // left as is, so a file exported from the category can always be imported again.
        if (!$allowHtml) {
            $ids = null;
            $currentTranslations = null;
            foreach ($messages as $item) {
                foreach ($item['languages'] as $language => $translation) {
                    if (!HtmlHelper::containsHtml($translation)) {
                        continue;
                    }
                    // Loaded only when a translation needs it
                    $ids ??= Translate::getInstance()->sourceMessage->getSourceMessageIdsByCategory($category);
                    $currentTranslations ??= Translate::getInstance()->sourceMessage->getTranslationsByCategory($category);
                    $id = $ids[SourceMessage::hash($item['message'])] ?? null;
                    if ($id !== null && $translation === ($currentTranslations[$id][$language] ?? null)) {
                        continue;
                    }
                    throw new InvalidArgumentException(Craft::t('translations-admin', 'You aren’t allowed to save HTML in the translations (“{translation}” of “{key}”).', [
                        'translation' => mb_strimwidth((string)$translation, 0, 80, '…'),
                        'key' => mb_strimwidth($item['message'], 0, 80, '…'),
                    ]));
                }
            }
        }

        $result = Translate::getInstance()->messages->importMessages($category, $messages);
        $result['ignoredColumns'] = array_values(array_filter(
            array_diff_key(array_slice($headers, 1, null, true), $columns),
            fn($header) => $header !== ''
        ));

        return $result;
    }

    /**
     * Rejects the files that aren't text (e.g. an image or an Excel file renamed `.csv`): they would be read as CSV, and add
     * junk keys.
     */
    private function checkCsvFile(string $path): void
    {
        $contents = @file_get_contents($path);
        if ($contents === false) {
            throw new InvalidArgumentException(Craft::t('translations-admin', 'The file couldn’t be read as a CSV file.'));
        }

        // UTF-16 files have null bytes, the other text files don't have control characters (except tabs and line breaks)
        $isUtf16 = str_starts_with($contents, "\xFF\xFE") || str_starts_with($contents, "\xFE\xFF");
        if (!$isUtf16 && preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $contents)) {
            throw new InvalidArgumentException(Craft::t('translations-admin', 'The file isn’t a CSV file. Save it as CSV in your spreadsheet app (e.g. “CSV UTF-8” in Excel).'));
        }
    }

    /**
     * Returns the escape character of the reader: none for the files with a BOM (the exports since 4.3.0, and the spreadsheet
     * apps), where the quotes in values are doubled like the CSV standard, and a backslash for the other files, like the
     * exports of the previous versions (written with PHP's default escape character, so a `\"` in a value isn't doubled) and
     * the reader of these versions.
     */
    private function getEscapeCharacter(string $path): string
    {
        // PHP 9 drops the escape character of the CSV functions
        if (PHP_VERSION_ID >= 90000) {
            return '';
        }

        $start = (string)@file_get_contents($path, false, null, 0, 3);
        $hasBom = str_starts_with($start, "\xEF\xBB\xBF") || str_starts_with($start, "\xFF\xFE") || str_starts_with($start, "\xFE\xFF");

        return $hasBom ? '' : '\\';
    }

    /**
     * Rejects the files with a quote that isn't closed: the reader takes the rest of the file as one value (e.g. a key with
     * all the next rows).
     *
     * @param string $delimiter The delimiter detected by the reader
     * @param string $escapeCharacter The escape character of the reader
     */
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
                    throw new InvalidArgumentException(Craft::t('translations-admin', 'A value on row {row} of the file is too long: a CSV file can only be imported with values of less than {max, number} characters. Translate it in the control panel instead.', [
                        'row' => $index + 1,
                        'max' => DataType::MAX_STRING_LENGTH,
                    ]));
                }
            }
        }
    }

    private function checkUnclosedQuotes(string $path, string $delimiter, string $escapeCharacter): void
    {
        $contents = (string)@file_get_contents($path);
        $isUtf16 = str_starts_with($contents, "\xFF\xFE") || str_starts_with($contents, "\xFE\xFF");
        $text = $isUtf16 ? mb_convert_encoding($contents, 'UTF-8', 'UTF-16') : $contents;

        $line = $this->getUnclosedQuoteLine($text, $delimiter, $escapeCharacter);
        if ($line !== null) {
            throw new InvalidArgumentException(Craft::t('translations-admin', 'The quote on line {line} of the file isn’t closed. The values with quotes must be enclosed in quotes, with their quotes doubled (e.g. "Say ""hello""").', [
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
            $position += strcspn($text, $openedAt !== null ? '"' . $escapeCharacter : '"', $position);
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
        $keys = (new Query())
            ->select(['message'])
            ->from(SourceMessage::tableName())
            ->where(['category' => $category])
            ->orderBy(['id' => SORT_ASC])
            ->column();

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
        $sourceMessageService = Translate::getInstance()->sourceMessage;
        $translationsById = $sourceMessageService->getTranslationsByCategory($category);

        $translations = [];
        foreach ($sourceMessageService->getSourceMessageIdsByCategory($category) as $hash => $id) {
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
     * @param array<string, string> $languageNames
     * @return array<int, string> The locale IDs, indexed by column
     */
    private function getLanguageColumns(array $headers, array $languageNames): array
    {
        $columns = [];
        foreach (array_slice($headers, 1, null, true) as $index => $header) {
            $locale = $languageNames[$this->normalizeHeader($header)] ?? null;
            if ($locale !== null && !in_array($locale, $columns, true)) {
                $columns[$index] = $locale;
            }
        }

        return $columns;
    }
}
