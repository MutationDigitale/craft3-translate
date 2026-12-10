<?php

namespace mutation\translate\controllers;

use Craft;
use craft\helpers\FileHelper;
use craft\helpers\UrlHelper;
use craft\web\UploadedFile;
use mutation\translate\base\Controller;
use mutation\translate\helpers\HtmlHelper;
use mutation\translate\helpers\LocaleHelper;
use mutation\translate\helpers\PermissionHelper;
use mutation\translate\Translate;
use yii\base\InvalidArgumentException;

class ImportController extends Controller
{
    public function actionIndex()
    {
        $this->requirePermission(Translate::IMPORT_TRANSLATIONS_PERMISSION);

        return $this->renderCpPage(
            'translations-admin/import',
            Craft::t('translations-admin', 'Import'),
            'translations-admin/import-messages',
            'import',
            [
                'fullPageForm' => true,
                'categories' => $this->getCategoryOptions(),
                'languageHeaders' => Translate::getInstance()->import->getLanguageHeaders(),
            ]
        );
    }

    public function actionImport()
    {
        $this->requirePermission(Translate::IMPORT_TRANSLATIONS_PERMISSION);
        $this->requirePostRequest();

        $category = $this->getRequiredCategoryParam();
        $csvFile = $this->getUploadedFile();

        if (!$csvFile) {
            return $this->asFailure(Craft::t('translations-admin', 'No csv file uploaded.'));
        }

        if (strtolower($csvFile->getExtension()) !== 'csv') {
            return $this->asFailure(Craft::t('translations-admin', 'The file isn’t a CSV file. Save it as CSV in your spreadsheet app (e.g. “CSV UTF-8” in Excel).'));
        }

        // The temp file keeps the uploaded file name: the reader trusts the .csv extension, otherwise it checks the MIME type,
        // which can reject valid files (e.g. UTF-16)
        $tempPath = $csvFile->saveAsTempFile();
        if ($tempPath === false) {
            return $this->asFailure(Craft::t('translations-admin', 'No csv file uploaded.'));
        }

        try {
            // The languages the user can translate (see PermissionHelper::canSaveLanguage())
            $result = Translate::getInstance()->import->importCsv(
                $tempPath,
                $category,
                PermissionHelper::savableLanguages(LocaleHelper::getSiteLocaleIds()),
                HtmlHelper::canSaveHtml(),
            );
        } catch (InvalidArgumentException $e) {
            return $this->asFailure($e->getMessage());
        } finally {
            FileHelper::unlink($tempPath);
        }

        $notice = Craft::t(
            'translations-admin',
            '{added, plural, =1{# translation} other{# translations}} added. {updated, plural, =1{# translation} other{# translations}} updated.',
            ['added' => $result['added'], 'updated' => $result['updated']]
        );
        if ($result['created'] > 0) {
            $notice .= ' ' . Craft::t('translations-admin', '{created, plural, =1{# key} other{# keys}} created.', ['created' => $result['created']]);
        }
        if (count($result['ignoredColumns']) > 0) {
            $notice .= ' ' . Craft::t('translations-admin', 'Ignored columns: {columns}.', [
                'columns' => implode(', ', $result['ignoredColumns']),
            ]);
        }
        // The category stays selected, to import other files in it
        return $this->asSuccess($notice, redirect: UrlHelper::cpUrl('translations-admin/import-messages', ['category' => $category]));
    }

    /**
     * Returns the uploaded CSV file (the tests can't upload one: it must come from an HTTP upload).
     */
    protected function getUploadedFile(): ?UploadedFile
    {
        return UploadedFile::getInstanceByName('file');
    }
}
