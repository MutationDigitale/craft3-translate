<?php

namespace mutation\translate\controllers;

use Craft;
use craft\elements\User;
use mutation\translate\base\Controller;
use mutation\translate\helpers\LocaleHelper;
use mutation\translate\helpers\PermissionHelper;
use mutation\translate\Translate;
use yii\web\ForbiddenHttpException;

class UtilitiesController extends Controller
{
    public function actionIndex()
    {
        /** @var User $user */
        $user = Craft::$app->getUser()->getIdentity();
        if (!Translate::canUseUtilities($user)) {
            throw new ForbiddenHttpException('User is not authorized to perform this action.');
        }

        return $this->renderCpPage(
            'translations-admin/utilities',
            Craft::t('translations-admin', 'Utilities'),
            'translations-admin/translations-utilities',
            'utilities',
            [
                'fullPageForm' => false,
                'categories' => $this->getCategoryOptions(),
                // The import and the export of the PHP files: only in the languages the user can save
                'languages' => array_map(fn($locale) => [
                    'value' => $locale->id,
                    'label' => $locale->getDisplayName(Craft::$app->language),
                ], array_values(array_filter(LocaleHelper::getSiteLocales(), fn($locale) => PermissionHelper::canSaveLanguage($locale->id)))),
                'canParse' => $user->can(Translate::PARSE_TEMPLATES_PERMISSION),
                'canUsePhpFiles' => $user->can(Translate::PHP_TRANSLATION_FILES_PERMISSION),
                // Why the export is disabled (only where admin changes are allowed), or null
                'phpExportError' => Translate::getInstance()->export->phpFilesExportError(),
            ]
        );
    }

    /**
     * Parses the templates for the missing messages of the chosen categories (all of them by default).
     */
    public function actionMissing()
    {
        $this->requirePermission(Translate::PARSE_TEMPLATES_PERMISSION);
        $this->requirePostRequest();

        // Only in the categories the user can access (see the category permissions)
        $categories = $this->getCategoriesParam();
        if ($categories === []) {
            return $this->asFailure(Craft::t('translations-admin', 'Choose at least one category.'));
        }
        $translationsImported = Translate::getInstance()->template->parseTemplates($categories);

        return $this->asSuccess(Craft::t(
            'translations-admin',
            '{count} translation(s) imported.',
            ['count' => $translationsImported]
        ));
    }

    /**
     * Imports the PHP translation files of the chosen categories and languages (all of them by default).
     */
    public function actionImport()
    {
        $this->requirePermission(Translate::PHP_TRANSLATION_FILES_PERMISSION);
        $this->requirePostRequest();

        $categories = $this->getCategoriesParam();
        $languages = $this->getSavableLanguagesParam();
        if ($categories === [] || $languages === []) {
            return $this->asFailure(Craft::t('translations-admin', 'Choose at least one category and one language.'));
        }
        if ($languages === null) {
            return $this->asFailure(Craft::t('translations-admin', 'You aren’t allowed to save the translations of some of these languages.'));
        }

        $translationsImported = Translate::getInstance()->import->importPhpTranslationsToDatabase($categories, $languages);

        if (!is_int($translationsImported)) {
            return $this->asFailure(Craft::t('translations-admin', 'Translations couldn’t be imported to the database.'));
        }

        return $this->asSuccess(Craft::t(
            'translations-admin',
            '{count} translation(s) imported to the database.',
            ['count' => $translationsImported]
        ));
    }

    /**
     * Exports the translations of the chosen categories and languages to the PHP translation files (all of them by default).
     */
    public function actionExport()
    {
        $this->requirePermission(Translate::PHP_TRANSLATION_FILES_PERMISSION);
        $this->requirePostRequest();

        $error = Translate::getInstance()->export->phpFilesExportError();
        if ($error !== null) {
            return $this->asFailure($error);
        }

        $categories = $this->getCategoriesParam();
        $languages = $this->getSavableLanguagesParam();
        if ($categories === [] || $languages === []) {
            return $this->asFailure(Craft::t('translations-admin', 'Choose at least one category and one language.'));
        }
        if ($languages === null) {
            return $this->asFailure(Craft::t('translations-admin', 'You aren’t allowed to save the translations of some of these languages.'));
        }

        $translationsExported = Translate::getInstance()->export->exportDatabaseTranslationsToPhp($categories, $languages);

        if (!is_int($translationsExported)) {
            return $this->asFailure(Craft::t('translations-admin', 'Translations couldn’t be exported to PHP files.'));
        }

        return $this->asSuccess(Craft::t(
            'translations-admin',
            '{count} translation(s) exported to PHP files.',
            ['count' => $translationsExported]
        ));
    }

    /**
     * Returns the languages of an import or export of the PHP files, or null when the user can't save the translations of
     * one of them (see PermissionHelper::canSaveLanguage()): the export replaces the files the site falls back to. Without
     * the param, the languages the user can save.
     *
     * @return string[]|null
     */
    private function getSavableLanguagesParam(): ?array
    {
        $languages = $this->getLanguagesParam();
        if ($languages === null) {
            $savable = PermissionHelper::savableLanguages(LocaleHelper::getSiteLocaleIds());

            return $savable === [] ? null : $savable;
        }

        return count(PermissionHelper::savableLanguages($languages)) < count($languages) ? null : $languages;
    }
}
