<?php

namespace mutation\translate\controllers;

use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Translation\Locale;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use mutation\translate\helpers\HtmlHelper;
use mutation\translate\helpers\LocaleHelper;
use mutation\translate\jobs\TranslateWithAiJob;
use mutation\translate\models\Settings;
use mutation\translate\services\AiTranslationService;
use mutation\translate\services\ExportService;
use mutation\translate\services\ImportService;
use mutation\translate\services\MessagesService;
use mutation\translate\services\TemplateService;
use mutation\translate\Translate;
use Symfony\Component\HttpFoundation\Response;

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
        $user = currentUser();

        return $this->cpPage('Utilities', t('Utilities', category: 'translations-admin'), 'utilities', [
            // The translation of the empty messages with AI: for the users allowed to, when an AI provider can be used
            'ai' => [
                'allowed' => (bool) $user?->can(Translate::TRANSLATE_WITH_AI_PERMISSION),
                'available' => AiTranslationService::isAvailable(),
                'categories' => $this->getCategoryOptions(),
                'languages' => array_map(fn (Locale $locale) => ['value' => $locale->id, 'label' => $locale->getDisplayName(app()->getLocale())], LocaleHelper::getSiteLocales()),
            ],
        ]);
    }

    public function missing(): Response
    {
        $count = $this->template->parseTemplates();

        return $this->asSuccess(t('{count} translation(s) imported.', ['count' => $count], 'translations-admin'));
    }

    public function import(): Response
    {
        $count = $this->import->importPhpTranslationsToDatabase();

        if (! is_int($count)) {
            return $this->asFailure(t('Translations couldn’t be imported to the database.', category: 'translations-admin'));
        }

        return $this->asSuccess(t('{count} translation(s) imported to the database.', ['count' => $count], 'translations-admin'));
    }

    public function export(): Response
    {
        $count = $this->export->exportDatabaseTranslationsToPhp();

        if (! is_int($count)) {
            return $this->asFailure(t('Translations couldn’t be exported to PHP files.', category: 'translations-admin'));
        }

        return $this->asSuccess(t('{count} translation(s) exported to PHP files.', ['count' => $count], 'translations-admin'));
    }

    /**
     * Translates the empty messages of a category, or of all the categories, with AI, in the queue.
     */
    public function translateEmpty(Request $request): JsonResponse
    {
        // An empty string is null here (ConvertEmptyStringsToNull)
        $category = $request->input('category') ?? '';
        $categories = $category === '' ? $this->settings->getCategories() : [$this->getRequiredCategoryParam($request)];
        [$sourceLanguage, $targetLanguages] = $this->getAiLanguagesParams($request);

        if (! AiTranslationService::isAvailable()) {
            return $this->aiUnavailableResponse();
        }

        // A job per category with something to translate, or nothing queued, saying why
        $total = 0;
        $jobIds = [];
        foreach ($categories as $category) {
            $count = $this->aiTranslations->countTranslations($category, null, $sourceLanguage, $targetLanguages);
            if ($count > 0) {
                $jobIds[] = $this->dispatchAiJob(new TranslateWithAiJob($category, null, $sourceLanguage, $targetLanguages, false, HtmlHelper::canSaveHtml()));
                $total += $count;
            }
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
            // To show their progress
            'jobIds' => array_values(array_filter($jobIds)),
        ]);
    }

    public function delete(): Response
    {
        $this->messages->deleteAllMessages();

        return $this->asSuccess(t('All translations deleted.', category: 'translations-admin'));
    }
}
