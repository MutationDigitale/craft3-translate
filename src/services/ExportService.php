<?php

namespace mutation\translate\services;

use Craft;
use craft\helpers\FileHelper;
use craft\i18n\Locale;
use mutation\translate\helpers\CsvHelper;
use mutation\translate\helpers\LocaleHelper;
use mutation\translate\helpers\TranslationFileHelper;
use mutation\translate\Translate;
use Throwable;
use yii\base\Component;

class ExportService extends Component
{
    /**
     * Returns why the translations can't be exported to the PHP files, or null when they can: only where admin changes are
     * allowed (e.g. in development). Like the project config, the files are part of the project, deployed with it: replaced
     * on a live site, they would differ from the project, and the site could briefly read them half-written.
     */
    public function phpFilesExportError(): ?string
    {
        return Craft::$app->getConfig()->getGeneral()->allowAdminChanges
            ? null
            : Craft::t('translations-admin', 'The PHP translation files can’t be exported here: admin changes aren’t allowed in this environment. Export them in development, then deploy them.');
    }

    /**
     * Exports the translations of the database to the PHP translation files (e.g. `translations/fr/site.php`).
     *
     * @param string[]|null $categories The categories exported, or null for all the categories of the settings
     * @param string[]|null $languages The languages exported, or null for all the site languages
     * @return int|null The number of translations exported, or null on an error (logged)
     */
    public function exportDatabaseTranslationsToPhp(?array $categories = null, ?array $languages = null): ?int
    {
        try {
            $sourceMessages = Translate::getInstance()->sourceMessage->getAllSourceMessages();
            $settingsCategories = Translate::getInstance()->settings->getCategories();
            if ($categories !== null) {
                $settingsCategories = array_values(array_intersect($settingsCategories, $categories));
            }
            $siteLocaleIds = LocaleHelper::getSiteLocaleIds();
            if ($languages !== null) {
                $siteLocaleIds = array_values(array_intersect($siteLocaleIds, $languages));
            }
            $skippedCategories = [];
            $count = 0;
            foreach ($sourceMessages as $language => $categories) {
                // Not the languages that don't have a site anymore
                if (!in_array($language, $siteLocaleIds, true)) {
                    continue;
                }
                foreach ($categories as $category => $messages) {
                    if (!in_array($category, $settingsCategories, true)) {
                        continue;
                    }
                    // E.g. set in the config file: the file would be outside the translations folder
                    $file = TranslationFileHelper::getCategoryFile($language, $category);
                    if ($file === null) {
                        // Logged once, not for each language
                        if (!isset($skippedCategories[$category])) {
                            Craft::warning("Skipped the \"{$category}\" category, its file would be outside the translations folder.", __METHOD__);
                            $skippedCategories[$category] = true;
                        }
                        continue;
                    }
                    $this->saveMessagesToFile($file, $messages);
                    $count += count($messages);
                }
            }

            return $count;
        } catch (Throwable $e) {
            Craft::error('Translations couldn’t be exported to PHP files: ' . $e->getMessage(), __METHOD__);
            Craft::$app->getErrorHandler()->logException($e);
            return null;
        }
    }

    /**
     * Returns the messages of a category as CSV, with a UTF-8 BOM: the key, followed by a column for each language (sorted by locale ID).
     *
     * @param int[] $sourceMessageIds Only export these messages, in this order
     *
     * @internal
     */
    public function exportCsv(string $category, array $sourceMessageIds = []): string
    {
        $sourceMessages = Translate::getInstance()->sourceMessage->getSourceMessagesArrayByCategory($category);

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
        fputcsv($fp, array_merge(['Key'], array_map(fn(Locale $locale) => $locale->getDisplayName(), LocaleHelper::getSiteLocales())), escape: '');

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

        FileHelper::writeToFile($file, "<?php\n\nreturn " . var_export($messages, true) . ";\n");
    }
}
