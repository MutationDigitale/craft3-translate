<?php

namespace mutation\translate\controllers;

use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\Translation\Locale;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use mutation\translate\helpers\HtmlHelper;
use mutation\translate\helpers\LocaleHelper;
use mutation\translate\helpers\MessageFormatHelper;
use mutation\translate\models\Settings;
use mutation\translate\models\SourceMessage;
use mutation\translate\services\MessagesService;
use mutation\translate\services\SourceMessageService;
use mutation\translate\Translate;

use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\t;

class MessagesController extends Controller
{
    public function __construct(
        Settings $settings,
        private readonly SourceMessageService $sourceMessages,
        private readonly MessagesService $messages,
    ) {
        parent::__construct($settings);
    }

    public function index(?string $category = null): CpScreenResponse
    {
        $categories = $this->settings->getCategories();

        abort_if($category !== null && ! in_array($category, $categories, true), 404, t('Invalid category.', category: 'translations-admin'));

        $user = currentUser();

        return $this->cpPage('Messages', t('Messages', category: 'translations-admin'), 'translations', [
            'categories' => $categories,
            'category' => $category ?? $categories[0],
            'categoriesUrl' => Url::cpUrl('translations-admin'),
            'permissions' => [
                'save' => (bool) $user?->can(Translate::SAVE_TRANSLATIONS_PERMISSION),
                'add' => (bool) $user?->can(Translate::ADD_TRANSLATIONS_PERMISSION),
                'delete' => (bool) $user?->can(Translate::DELETE_TRANSLATIONS_PERMISSION),
                'export' => (bool) $user?->can(Translate::EXPORT_TRANSLATIONS_PERMISSION),
            ],
        ]);
    }

    public function getTranslations(Request $request): JsonResponse
    {
        $category = $this->getRequiredCategoryParam($request);

        $sourceMessages = $this->sourceMessages->getSourceMessagesArrayByCategory($category);
        $appLanguageId = I18N::getLocale()->getLanguageID();

        return new JsonResponse([
            'languages' => array_map(
                fn (Locale $locale) => [
                    'id' => $locale->id,
                    'displayName' => $locale->getDisplayName(app()->getLocale()),
                    'nativeName' => $locale->getLanguageID() !== $appLanguageId ? $locale->getDisplayName() : false,
                ],
                LocaleHelper::getSiteLocales()
            ),
            'sourceMessages' => $sourceMessages,
        ]);
    }

    public function add(Request $request): JsonResponse
    {
        $message = $request->input('message');
        abort_if(! is_string($message), 400, 'Invalid message.');
        $category = $this->getRequiredCategoryParam($request);

        if ($this->sourceMessages->getSourceMessageId($category, $message) !== null) {
            return new JsonResponse([
                'success' => false,
                'error' => t('This message already exists in the category.', category: 'translations-admin'),
            ]);
        }

        $sourceMessage = $this->messages->addMessage($message, $category);

        if (! $sourceMessage) {
            return new JsonResponse(['success' => false]);
        }

        return new JsonResponse([
            'success' => true,
            'sourceMessage' => $this->serializeSourceMessage($sourceMessage),
        ]);
    }

    public function addMultiple(Request $request): JsonResponse
    {
        $sourceMessages = $request->input('sourceMessages');
        abort_if(! is_array($sourceMessages), 400, 'Invalid source messages.');
        $category = $this->getRequiredCategoryParam($request);

        // Not when a pasted translation has HTML the user isn't allowed to save, or has an invalid syntax. The messages already
        // in the category aren't pasted (their translations aren't changed), so they aren't checked.
        $canSaveHtml = HtmlHelper::canSaveHtml();
        $existingIds = $this->sourceMessages->getSourceMessageIdsByCategory($category);
        foreach ($sourceMessages as $sourceMessage) {
            if (! is_array($sourceMessage) || ! is_string($sourceMessage['message'] ?? null) || isset($existingIds[SourceMessage::hash($sourceMessage['message'])])) {
                continue;
            }
            foreach ((array) ($sourceMessage['languages'] ?? []) as $language => $translation) {
                if (! is_string($translation)) {
                    continue;
                }
                if (! $canSaveHtml && HtmlHelper::containsHtml($translation)) {
                    return $this->translationErrorResponse($translation, 'Translations not pasted: you aren’t allowed to save HTML in the translations (“{translation}”).');
                }
                if (! MessageFormatHelper::isValid($translation, (string) $language)) {
                    return $this->translationErrorResponse($translation, 'Translations not pasted: the syntax of “{translation}” is invalid (e.g. a brace that isn’t closed).');
                }
            }
        }

        $addedSourceMessages = [];

        foreach ($sourceMessages as $sourceMessage) {
            if (! is_array($sourceMessage) || ! isset($sourceMessage['message']) || ! is_string($sourceMessage['message'])) {
                continue;
            }
            $languages = isset($sourceMessage['languages']) && is_array($sourceMessage['languages'])
                ? array_filter($sourceMessage['languages'], 'is_string')
                : null;
            if ($addedSourceMessage = $this->messages->addMessage($sourceMessage['message'], $category, $languages)) {
                $addedSourceMessages[] = $addedSourceMessage;
            }
        }

        return new JsonResponse([
            'success' => count($addedSourceMessages) > 0,
            'sourceMessages' => array_map(fn ($sourceMessage) => $this->serializeSourceMessage($sourceMessage), $addedSourceMessages),
        ]);
    }

    public function delete(Request $request): JsonResponse
    {
        $ids = array_map('intval', (array) $request->input('sourceMessageId', []));
        abort_if($ids === [], 400, 'Invalid source message IDs.');
        $categories = $this->sourceMessages->getCategoriesByIds($ids);
        $sourceMessageIds = $this->getAllowedIds($categories);

        // Like the save action, the messages deleted in the meantime are ignored, only the ones of other categories are a failure
        $hasForbiddenIds = count($sourceMessageIds) < count($categories);

        $this->messages->deleteMessages($sourceMessageIds);

        return new JsonResponse(['success' => ! $hasForbiddenIds]);
    }

    public function save(Request $request): JsonResponse
    {
        $translations = $request->input('translations');
        abort_if(! is_array($translations), 400, 'Invalid translations.');

        $ids = [];
        foreach ($translations as $items) {
            foreach (array_keys((array) $items) as $id) {
                $ids[] = (int) $id;
            }
        }
        $categories = $this->sourceMessages->getCategoriesByIds($ids);
        $allowedIds = array_flip($this->getAllowedIds($categories));
        $allowedTranslations = array_map(fn ($items) => array_intersect_key((array) $items, $allowedIds), $translations);

        // The messages deleted in the meantime are ignored, only the ones of other categories are a failure
        $hasForbiddenIds = count($allowedIds) < count($categories);

        // Nothing is saved when a translation has an invalid syntax (it would fail the pages translating its message), or has
        // HTML the user isn't allowed to save
        $canSaveHtml = HtmlHelper::canSaveHtml();
        // Like the import, the HTML that's already saved (e.g. by an admin) can be sent again
        $currentTranslations = $canSaveHtml ? [] : $this->sourceMessages->getTranslationsByIds(array_keys($allowedIds));
        foreach ($allowedTranslations as $language => $items) {
            foreach ((array) $items as $id => $translation) {
                if (
                    ! $canSaveHtml
                    && is_string($translation)
                    && HtmlHelper::containsHtml($translation)
                    && $translation !== ($currentTranslations[(int) $id][$language] ?? null)
                ) {
                    return $this->translationErrorResponse($translation, 'Translations not saved: you aren’t allowed to save HTML in the translations (“{translation}”).');
                }
                if (is_string($translation) && ! MessageFormatHelper::isValid($translation, (string) $language)) {
                    return $this->translationErrorResponse($translation, 'Translations not saved: the syntax of “{translation}” is invalid (e.g. a brace that isn’t closed).');
                }
            }
        }

        $success = $this->messages->saveTranslations($allowedTranslations);

        // The messages key is always empty, like the previous versions
        return new JsonResponse(['success' => $success && ! $hasForbiddenIds, 'messages' => []]);
    }

    /**
     * Returns the error of a translation that can't be saved, as a failure of the save and paste actions.
     */
    private function translationErrorResponse(string $translation, string $message): JsonResponse
    {
        return new JsonResponse([
            'success' => false,
            'error' => t($message, ['translation' => Str::limit($translation, 80)], 'translations-admin'),
            'messages' => [],
        ]);
    }

    /**
     * Returns an added source message for the list of the messages page, like the get-translations action: the languages
     * without a translation are empty strings.
     */
    private function serializeSourceMessage(SourceMessage $sourceMessage): array
    {
        return [
            'id' => $sourceMessage->id,
            'message' => $sourceMessage->message,
            'languages' => array_merge(
                array_fill_keys(LocaleHelper::getSiteLocaleIds(), ''),
                array_map(fn ($translation) => $translation ?? '', $sourceMessage->getTranslations())
            ),
            'dateCreated' => $sourceMessage->dateCreated,
        ];
    }

    /**
     * Returns the IDs of the source messages that are in the categories of the settings.
     *
     * @param  array<int, string|null>  $categories  The categories, indexed by source message ID
     * @return int[]
     */
    private function getAllowedIds(array $categories): array
    {
        $allowedCategories = $this->settings->getCategories();

        return array_keys(array_filter($categories, fn ($category) => in_array($category, $allowedCategories, true)));
    }
}
