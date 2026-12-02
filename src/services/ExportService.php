<?php

namespace mutation\translate\services;

use CraftCms\Cms\Support\File;
use CraftCms\Cms\Translation\Locale;
use Illuminate\Support\Facades\Log;
use mutation\translate\helpers\CsvHelper;
use mutation\translate\helpers\LocaleHelper;
use mutation\translate\helpers\MessageFormatHelper;
use mutation\translate\helpers\TranslationFileHelper;
use mutation\translate\models\Settings;
use Throwable;

class ExportService
{
    public function __construct(
        private readonly SourceMessageService $sourceMessages,
        private readonly Settings $settings,
    ) {}

    public function exportDatabaseTranslationsToPhp(): ?int
    {
        try {
            $sourceMessages = $this->sourceMessages->getAllSourceMessages();
            $settingsCategories = $this->settings->getCategories();
            $siteLocaleIds = LocaleHelper::getSiteLocaleIds();
            $skippedCategories = [];
            $count = 0;
            foreach ($sourceMessages as $language => $categories) {
                // Not the languages that don't have a site anymore
                if (! in_array($language, $siteLocaleIds, true)) {
                    continue;
                }
                foreach ($categories as $category => $messages) {
                    if (! in_array($category, $settingsCategories, true)) {
                        continue;
                    }
                    // E.g. set in the config file: the file would be outside the translations folder
                    $file = TranslationFileHelper::getCategoryFile($language, $category);
                    if ($file === null) {
                        // Logged once, not for each language
                        if (! isset($skippedCategories[$category])) {
                            Log::warning("Skipped the \"{$category}\" category, its file would be outside the translations folder.");
                            $skippedCategories[$category] = true;
                        }

                        continue;
                    }
                    // Not the messages without a translation: Craft 6 would use an empty string in the file as the
                    // translation (e.g. a blank text instead of the message, or instead of the fallback language)
                    $translated = array_filter($messages, fn ($translation) => trim((string) $translation) !== '');
                    // Nor the translations with an invalid syntax: Craft fails the pages translating them from the files
                    foreach ($translated as $message => $translation) {
                        if (! MessageFormatHelper::isValid((string) $translation, $language)) {
                            Log::warning("Skipped the \"{$message}\" translation of the \"{$category}\" category in {$language}, its syntax is invalid (e.g. a brace that isn't closed).");
                            unset($translated[$message]);
                        }
                    }
                    $this->saveMessagesToFile($file, $translated);
                    $count += count($translated);
                }
            }

            return $count;
        } catch (Throwable $e) {
            Log::error('Translations couldn’t be exported to PHP files: '.$e->getMessage(), ['exception' => $e]);

            return null;
        }
    }

    /**
     * Returns the messages of a category as CSV, with a UTF-8 BOM: the key, followed by a column for each language (sorted by locale ID).
     *
     * @param  int[]  $sourceMessageIds  Only export these messages, in this order
     *
     * @internal
     */
    public function exportCsv(string $category, array $sourceMessageIds = []): string
    {
        $sourceMessages = $this->sourceMessages->getSourceMessagesArrayByCategory($category);

        if (count($sourceMessageIds) > 0) {
            $sourceMessagesById = array_column($sourceMessages, null, 'id');
            $sourceMessages = [];
            foreach ($sourceMessageIds as $sourceMessageId) {
                if (isset($sourceMessagesById[$sourceMessageId])) {
                    $sourceMessages[] = $sourceMessagesById[$sourceMessageId];
                }
            }
        }

        $fp = fopen('php://memory', 'w+');

        // The UTF-8 BOM, so Excel doesn't read the file as Windows-1252 (e.g. "franÃ§ais" instead of "français")
        fwrite($fp, "\xEF\xBB\xBF");

        // The same headers as the previous versions: the native name of the languages (e.g. "français (Canada)")
        fputcsv($fp, array_merge(['Key'], array_map(fn (Locale $locale) => $locale->getDisplayName(), LocaleHelper::getSiteLocales())), escape: '');

        foreach ($sourceMessages as $sourceMessage) {
            // The values that would be run as formulas when the file is opened in a spreadsheet app are escaped
            $row = [CsvHelper::escapeFormula($sourceMessage['message'])];
            foreach ($sourceMessage['languages'] as $translation) {
                $row[] = CsvHelper::escapeFormula($translation);
            }
            fputcsv($fp, $row, escape: '');
        }

        rewind($fp);
        $csv = stream_get_contents($fp);
        fclose($fp);

        return $csv;
    }

    private function saveMessagesToFile(string $file, array $messages): void
    {
        ksort($messages);

        // Also clears the file from the opcache, so the new translations are used right away
        File::writeToFile($file, "<?php\n\nreturn ".var_export($messages, true).";\n");
    }
}
