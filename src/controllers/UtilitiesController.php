<?php

namespace mutation\translate\controllers;

use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Translation\Locale;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use mutation\translate\helpers\HtmlHelper;
use mutation\translate\helpers\LocaleHelper;
use mutation\translate\helpers\PermissionHelper;
use mutation\translate\helpers\TranslationFileHelper;
use mutation\translate\jobs\TranslateWithAiJob;
use mutation\translate\models\Settings;
use mutation\translate\services\AiTranslationService;
use mutation\translate\services\ExportService;
use mutation\translate\services\ImportService;
use mutation\translate\services\MessagesService;
use mutation\translate\services\TemplateService;
use mutation\translate\Translate;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\t;

class UtilitiesController extends Controller
{
    public function __construct(
        Settings $settings,
        private readonly TemplateService $template,
        private readonly ImportService $import,
        private readonly ExportService $export,
        private readonly MessagesService $messages,
        private readonly AiTranslationService $aiTranslations,
    ) {
        parent::__construct($settings);
    }

    public function index(): CpScreenResponse
    {
        abort_unless(Translate::canUseUtilities(), 403);
        $user = currentUser();

        return $this->cpPage('Utilities', t('Utilities', category: 'translations-admin'), 'utilities', [
            'categories' => $this->getCategoryOptions(),
            // The `@translations` folder of a Craft 5 project, which Craft 6 doesn't read
            'ignoredTranslationsFolder' => TranslationFileHelper::ignoredTranslationsFolder(),
            'canParse' => (bool) $user?->can(Translate::PARSE_TEMPLATES_PERMISSION),
            // The import and the export of the PHP files
            'canUsePhpFiles' => (bool) $user?->can(Translate::PHP_TRANSLATION_FILES_PERMISSION),
            // The languages of the PHP files: imported only in the ones the user can save
            'languages' => array_map(fn (Locale $locale) => [
                'value' => $locale->id,
                'label' => $locale->getDisplayName(app()->getLocale()),
                'editable' => PermissionHelper::canSaveLanguage($locale->id),
            ], array_values(LocaleHelper::getSiteLocales())),
            // The translation of the empty messages with AI: for the users allowed to, when an AI provider can be used
            'ai' => [
                'allowed' => (bool) $user?->can(Translate::TRANSLATE_WITH_AI_PERMISSION),
                'available' => AiTranslationService::isAvailable(),
                'categories' => $this->getCategoryOptions(),
                'languages' => array_map(fn (Locale $locale) => [
                    'value' => $locale->id,
                    'label' => $locale->getDisplayName(app()->getLocale()),
                    // A target only when the user can save its translations
                    'editable' => PermissionHelper::canSaveLanguage($locale->id),
                    // Not a target by default
                    'primary' => $locale->id === LocaleHelper::getPrimarySiteLocaleId(),
                ], LocaleHelper::getSiteLocales()),
            ],
        ]);
    }

    /**
     * Parses the templates for the missing messages of the chosen categories (all of them by default).
     */
    public function missing(Request $request): Response
    {
        // Only in the categories the user can access (see the category permissions)
        $count = $this->template->parseTemplates($this->getCategoriesParam($request));

        return $this->asSuccess(t('{count} translation(s) imported.', ['count' => $count], 'translations-admin'));
    }

    /**
     * Imports the PHP translation files of the chosen categories and languages (all of them by default).
     */
    public function import(Request $request): Response
    {
        $categories = $this->getCategoriesParam($request);
        $languages = $this->getSavableLanguagesParam($request);
        if ($languages === null) {
            return $this->asFailure(t('You aren’t allowed to save the translations of some of these languages.', category: 'translations-admin'));
        }
        $count = $this->import->importPhpTranslationsToDatabase($categories, $languages);

        if (! is_int($count)) {
            return $this->asFailure(t('Translations couldn’t be imported to the database.', category: 'translations-admin'));
        }

        return $this->asSuccess(t('{count} translation(s) imported to the database.', ['count' => $count], 'translations-admin'));
    }

    /**
     * Exports the translations of the chosen categories and languages to the PHP translation files (all of them by default).
     */
    public function export(Request $request): Response
    {
        $categories = $this->getCategoriesParam($request);
        $languages = $this->getSavableLanguagesParam($request);
        if ($languages === null) {
            return $this->asFailure(t('You aren’t allowed to save the translations of some of these languages.', category: 'translations-admin'));
        }
        $count = $this->export->exportDatabaseTranslationsToPhp($categories, $languages);

        if (! is_int($count)) {
            return $this->asFailure(t('Translations couldn’t be exported to PHP files.', category: 'translations-admin'));
        }

        return $this->asSuccess(t('{count} translation(s) exported to PHP files.', ['count' => $count], 'translations-admin'));
    }

    /**
     * Translates the empty messages of the chosen categories (all of them by default) with AI, in the queue: a job per category.
     */
    public function translateEmpty(Request $request): JsonResponse
    {
        $categories = $this->getCategoriesParam($request);
        [$sourceLanguage, $targetLanguages] = $this->getAiLanguagesParams($request);

        if (! AiTranslationService::isAvailable()) {
            return $this->aiUnavailableResponse();
        }

        // A job per category with something to translate, or nothing queued, saying why
        $total = 0;
        $jobs = [];
        // A queue that runs the jobs right away (e.g. `sync`) throws their errors: the other categories are still translated
        $failures = [];
        foreach ($categories as $category) {
            $count = $this->aiTranslations->countTranslations($category, null, $sourceLanguage, $targetLanguages);
            if ($count > 0) {
                try {
                    $jobId = $this->dispatchAiJob(new TranslateWithAiJob($category, null, $sourceLanguage, $targetLanguages, false, HtmlHelper::canSaveHtml()));
                } catch (Throwable $e) {
                    $failures[$category] = $e;

                    continue;
                }
                if ($jobId !== null) {
                    $jobs[] = ['id' => $jobId, 'category' => $category];
                }
                $total += $count;
            }
        }

        if ($total === 0 && $failures !== []) {
            return $this->aiFailedResponse(reset($failures));
        }

        if ($total === 0) {
            return new JsonResponse([
                'success' => false,
                'error' => t('Nothing to translate: no empty translation in the chosen languages has a text in {source}.', ['source' => $this->aiSourceName($sourceLanguage)], 'translations-admin').$this->aiSourceHint($sourceLanguage),
            ]);
        }

        return new JsonResponse([
            'success' => true,
            'message' => t('{count, plural, =1{# translation is} other{# translations are}} queued for AI.', ['count' => $total], 'translations-admin'),
            // To show their progress, and refresh the messages page of their category once they're done
            'jobs' => $jobs,
            'error' => $failures === [] ? null : t('The translation with AI failed in {categories}: {error}', [
                'categories' => implode(', ', array_keys($failures)),
                'error' => reset($failures)->getMessage(),
            ], 'translations-admin'),
        ]);
    }

    /**
     * Returns the languages of an import or export of the PHP files, or null when the user can't save the translations of
     * one of them (see PermissionHelper::canSaveLanguage()): the export replaces the files the site falls back to.
     *
     * @return string[]|null
     */
    private function getSavableLanguagesParam(Request $request): ?array
    {
        $languages = $this->getLanguagesParam($request);
        $savable = PermissionHelper::savableLanguages($languages);

        // Without the param: the languages the user can save
        if (! $request->has('languages')) {
            return $savable === [] ? null : $savable;
        }

        return count($savable) < count($languages) ? null : $languages;
    }
}
