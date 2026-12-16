<?php

namespace mutation\translate\services;

use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Support\File;
use CraftCms\Cms\Translation\Locale;
use Illuminate\Support\Facades\Log;
use mutation\translate\helpers\CsvHelper;
use mutation\translate\helpers\LocaleHelper;
use mutation\translate\helpers\TranslationFileHelper;
use mutation\translate\models\Settings;
use Throwable;

use function CraftCms\Cms\t;

class ExportService
{
    public function __construct(
        private readonly SourceMessageService $sourceMessages,
        private readonly Settings $settings,
        private readonly GeneralConfig $generalConfig,
    ) {}

    /**
     * Returns why the translations can't be exported to the PHP files, or null when they can: only where admin changes are
     * allowed (e.g. in development). Like the project config, the files are part of the project, deployed with it: replaced
     * on a live site, they would differ from the project, and the site could briefly read them half-written.
     */
    public function phpFilesExportError(): ?string
    {
        return $this->generalConfig->allowAdminChanges
            ? null
            : t('The PHP translation files can’t be exported here: admin changes aren’t allowed in this environment. Export them in development, then deploy them.', category: 'translations-admin');
    }

    /**
     * Exports the translations of the database to the PHP translation files (e.g. `lang/fr/site.php`), replacing them. The
     * empty translations aren't written, and the files of a category without translations in a language are emptied.
     *
     * @param  string[]|null  $categories  The categories exported, or null for all the categories of the settings
     * @param  string[]|null  $languages  The languages exported, or null for all the site languages
     * @return int|null The number of translations written, or null on an error (logged)
     */
    public function exportDatabaseTranslationsToPhp(?array $categories = null, ?array $languages = null): ?int
    {
        try {
            $settingsCategories = $categories === null ? $this->settings->getCategories() : array_intersect($this->settings->getCategories(), $categories);
            $sourceMessages = $this->sourceMessages->getAllSourceMessages(array_values($settingsCategories));
            $siteLocaleIds = $languages === null ? LocaleHelper::getSiteLocaleIds() : array_intersect(LocaleHelper::getSiteLocaleIds(), $languages);
            $count = 0;
            // Each chosen category and language, also the ones without translations anymore (e.g. after deleting the
            // messages): their files would still be used as fallbacks
            foreach ($settingsCategories as $category) {
                foreach ($siteLocaleIds as $language) {
                    // E.g. set in the config file: the file would be outside the translations folder
                    $file = TranslationFileHelper::getCategoryFile($language, $category);
                    if ($file === null) {
                        Log::warning("Skipped the \"{$category}\" category, its file would be outside the translations folder.");

                        continue 2;
                    }
                    // Not the messages without a translation: Craft 6 would use an empty string in the file as the
                    // translation (e.g. a blank text instead of the message, or instead of the fallback language)
                    $translated = array_filter($sourceMessages[$language][$category] ?? [], fn ($translation) => trim((string) $translation) !== '');
                    // Not a new file without translations
                    if ($translated === [] && ! is_file($file)) {
                        continue;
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
