<?php

namespace mutation\translate\controllers;

use CraftCms\Cms\Cp\Data\ActionItem;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\Translation\Locale;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use mutation\translate\helpers\HtmlHelper;
use mutation\translate\helpers\LocaleHelper;
use mutation\translate\helpers\PermissionHelper;
use mutation\translate\jobs\TranslateWithAiJob;
use mutation\translate\models\Message;
use mutation\translate\models\Settings;
use mutation\translate\models\SourceMessage;
use mutation\translate\services\AiTranslationService;
use mutation\translate\services\MessagesService;
use mutation\translate\services\SourceMessageService;
use mutation\translate\Translate;
use Throwable;

use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\t;

class MessagesController extends Controller
{
    public function __construct(
        Settings $settings,
        private readonly SourceMessageService $sourceMessages,
        private readonly MessagesService $messages,
        private readonly AiTranslationService $aiTranslations,
    ) {
        parent::__construct($settings);
    }

    public function index(Request $request, ?string $category = null): CpScreenResponse
    {
        // The categories the user can access (see the category permissions)
        $categories = $this->accessibleCategories();

        abort_if($categories === [], 403, t('You aren’t allowed to access any translations category.', category: 'translations-admin'));
        abort_if($category !== null && ! in_array($category, $categories, true), 404, t('Invalid category.', category: 'translations-admin'));

        $user = currentUser();
        $category ??= $categories[0];

        return $this->cpPage('Messages', t('Messages', category: 'translations-admin'), 'translations', [
            'categories' => $categories,
            'category' => $category,
            // The messages with an empty translation in a language (e.g. from the "Missing translations" widget)
            'empty' => in_array($empty = $request->query('empty'), LocaleHelper::getSiteLocaleIds(), true) ? $empty : null,
            'permissions' => [
                'save' => (bool) $user?->can(Translate::SAVE_TRANSLATIONS_PERMISSION),
                'add' => (bool) $user?->can(Translate::ADD_TRANSLATIONS_PERMISSION),
                'delete' => (bool) $user?->can(Translate::DELETE_TRANSLATIONS_PERMISSION),
                'export' => (bool) $user?->can(Translate::EXPORT_TRANSLATIONS_PERMISSION),
                // Only when an AI provider can be used for the plugin's task (Settings → AI)
                'translateWithAi' => (bool) $user?->can(Translate::TRANSLATE_WITH_AI_PERMISSION) && AiTranslationService::isAvailable(),
            ],
        ], $this->categoryCrumb($categories, $category));
    }

    /**
     * Returns the crumb of the category, with a menu of the categories like Craft's site menu, or none with one category.
     *
     * @param  string[]  $categories
     * @return ActionItem[]
     */
    private function categoryCrumb(array $categories, string $category): array
    {
        if (count($categories) < 2) {
            return [];
        }

        return [
            new ActionItem()
                ->id('translations-category-crumb')
                ->icon('layer-group')
                ->ariaLabel(t('Category', category: 'translations-admin'))
                ->label($category)
                ->items(array_map(fn (string $cat) => [
                    'type' => 'link',
                    'label' => $cat,
                    // The slashes of a category (e.g. `forms/contact`) are kept: Apache refuses the encoded ones (%2F)
                    'href' => Url::cpUrl('translations-admin/'.implode('/', array_map('rawurlencode', explode('/', $cat)))),
                    'selected' => $cat === $category,
                ], $categories)),
        ];
    }

    public function getTranslations(Request $request): JsonResponse
    {
        $category = $this->getRequiredCategoryParam($request);

        $sourceMessages = $this->sourceMessages->getSourceMessagesArrayByCategory($category);
        $appLanguageId = I18N::getLocale()->getLanguageID();
        $primaryLanguage = LocaleHelper::getPrimarySiteLocaleId();

        return new JsonResponse([
            'languages' => array_map(
                fn (Locale $locale) => [
                    'id' => $locale->id,
                    'displayName' => $locale->getDisplayName(app()->getLocale()),
                    'nativeName' => $locale->getLanguageID() !== $appLanguageId ? $locale->getDisplayName() : false,
                    // The languages the user can translate (see PermissionHelper::canSaveLanguage())
                    'editable' => PermissionHelper::canSaveLanguage($locale->id),
                    // Not a target of the AI by default
                    'primary' => $locale->id === $primaryLanguage,
                ],
                LocaleHelper::getSiteLocales()
            ),
            'sourceMessages' => $sourceMessages,
            'fallbacks' => $this->sourceMessages->getFallbacks($category, $sourceMessages),
        ]);
    }

    /**
     * Returns what the empty translations of a category fall back to (see {@see SourceMessageService::getFallbacks()}),
     * e.g. after translations are saved.
     */
    public function getFallbacks(Request $request): JsonResponse
    {
        $category = $this->getRequiredCategoryParam($request);

        return new JsonResponse([
            'fallbacks' => $this->sourceMessages->getFallbacks($category, $this->sourceMessages->getSourceMessagesArrayByCategory($category)),
        ]);
    }

    public function add(Request $request): JsonResponse
    {
        $message = $request->input('message');
        // Typed in the dialog: without the spaces around it (the inputs of the plugin's actions aren't trimmed, see
        // Translate::keepActionInputs())
        $message = is_string($message) ? trim($message) : null;
        abort_if($message === null || $message === '', 400, 'Invalid message.');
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

        // Not when a pasted translation has HTML the user isn't allowed to save. The messages already in the category aren't
        // pasted (their translations aren't changed), so they aren't checked.
        $canSaveHtml = HtmlHelper::canSaveHtml();
        $existingIds = $this->sourceMessages->getSourceMessageIdsByCategory($category);
        foreach ($sourceMessages as $sourceMessage) {
            if (! is_array($sourceMessage) || ! is_string($sourceMessage['message'] ?? null) || isset($existingIds[SourceMessage::hash($sourceMessage['message'])])) {
                continue;
            }
            foreach ((array) ($sourceMessage['languages'] ?? []) as $language => $translation) {
                // Not the languages the user can't save: their translations aren't pasted
                if (! $canSaveHtml && is_string($translation) && HtmlHelper::containsHtml($translation) && PermissionHelper::canSaveLanguage((string) $language)) {
                    return $this->translationErrorResponse($translation, 'Translations not pasted: you aren’t allowed to save HTML in the translations (“{translation}”).');
                }
            }
        }

        $addedSourceMessages = [];
        // The languages with pasted translations the user can't save, to tell them
        $skippedLanguages = [];

        foreach ($sourceMessages as $sourceMessage) {
            if (! is_array($sourceMessage) || ! isset($sourceMessage['message']) || ! is_string($sourceMessage['message'])) {
                continue;
            }
            // Only the languages the user can save translations in
            $languages = null;
            if (isset($sourceMessage['languages']) && is_array($sourceMessage['languages'])) {
                $languages = array_filter($sourceMessage['languages'], 'is_string');
                foreach ($languages as $language => $translation) {
                    if (! PermissionHelper::canSaveLanguage((string) $language)) {
                        unset($languages[$language]);
                        if (trim($translation) !== '') {
                            $skippedLanguages[(string) $language] = true;
                        }
                    }
                }
            }
            if ($addedSourceMessage = $this->messages->addMessage($sourceMessage['message'], $category, $languages)) {
                $addedSourceMessages[] = $addedSourceMessage;
            }
        }

        return new JsonResponse([
            'success' => count($addedSourceMessages) > 0,
            'sourceMessages' => array_map(fn ($sourceMessage) => $this->serializeSourceMessage($sourceMessage), $addedSourceMessages),
            'skippedLanguages' => $addedSourceMessages === [] ? [] : array_keys($skippedLanguages),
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

        // Not the messages translated in languages the user can't save (deleting them would delete these translations), like
        // Craft's entries, which can only be deleted for all sites by the users who can edit them
        $readOnlyLanguages = array_diff(LocaleHelper::getSiteLocaleIds(), PermissionHelper::savableLanguages(LocaleHelper::getSiteLocaleIds()));
        $keptIds = [];
        if ($readOnlyLanguages !== [] && $sourceMessageIds !== []) {
            foreach ($this->sourceMessages->getTranslationsByIds($sourceMessageIds) as $id => $translations) {
                foreach ($readOnlyLanguages as $language) {
                    if (Message::normalizeTranslation($translations[$language] ?? null) !== null) {
                        $keptIds[] = $id;
                        break;
                    }
                }
            }
            $sourceMessageIds = array_values(array_diff($sourceMessageIds, $keptIds));
        }

        $this->messages->deleteMessages($sourceMessageIds);

        return new JsonResponse([
            'success' => ! $hasForbiddenIds && $keptIds === [],
            'deleted' => $sourceMessageIds,
            'error' => $keptIds === [] ? null : t('{count, plural, =1{A message wasn’t deleted: it has} other{# messages weren’t deleted: they have}} translations in languages you aren’t allowed to change.', ['count' => count($keptIds)], 'translations-admin'),
        ]);
    }

    public function save(Request $request): JsonResponse
    {
        $translations = $request->input('translations');
        // By language and message ID: a translation, or null (an empty string, see ConvertEmptyStringsToNull)
        abort_if(
            ! is_array($translations) || ! array_all($translations, fn ($items) => is_array($items) && array_all($items, fn ($translation) => $translation === null || is_string($translation))),
            400,
            'Invalid translations.',
        );

        $ids = [];
        foreach ($translations as $items) {
            foreach (array_keys((array) $items) as $id) {
                $ids[] = (int) $id;
            }
        }
        $categories = $this->sourceMessages->getCategoriesByIds($ids);
        $allowedIds = array_flip($this->getAllowedIds($categories));
        $allowedTranslations = array_map(fn ($items) => array_intersect_key((array) $items, $allowedIds), $translations);

        // The messages deleted in the meantime are ignored, only the ones of other categories are a failure. They're returned,
        // so the page tells their changes weren't saved
        $hasForbiddenIds = count($allowedIds) < count($categories);
        $deletedIds = array_values(array_diff(array_unique($ids), array_keys($categories)));

        // Nothing is saved in a language the user can't save translations in (see PermissionHelper::canSaveLanguage())
        foreach ($allowedTranslations as $language => $items) {
            if ((array) $items !== [] && ! PermissionHelper::canSaveLanguage((string) $language)) {
                return new JsonResponse([
                    'success' => false,
                    'error' => t('Translations not saved: you aren’t allowed to save the translations in {language}.', ['language' => $language], 'translations-admin'),
                ]);
            }
        }

        // Nothing is saved when a translation has HTML the user isn't allowed to save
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
            }
        }

        // The translations someone else changed since they were loaded (`originals`, the values they were changed from): not
        // replaced, they're returned as conflicts, unless they're overwritten
        $conflicts = [];
        $originals = $request->input('originals');
        if (is_array($originals) && ! $request->boolean('overwrite')) {
            $current = $this->sourceMessages->getTranslationsByIds(array_keys($allowedIds));
            foreach ($allowedTranslations as $language => $items) {
                foreach ((array) $items as $id => $translation) {
                    $languageOriginals = (array) ($originals[$language] ?? []);
                    if (! array_key_exists($id, $languageOriginals)) {
                        continue;
                    }
                    $saved = self::comparable($current[(int) $id][$language] ?? null);
                    // Not when it was changed to the same translation
                    if ($saved !== self::comparable($languageOriginals[$id]) && $saved !== self::comparable($translation)) {
                        $conflicts[] = ['id' => (int) $id, 'language' => $language, 'translation' => $saved];
                        unset($allowedTranslations[$language][$id]);
                    }
                }
            }
        }

        $success = $this->messages->saveTranslations($allowedTranslations);

        // The messages key is always empty, like the previous versions
        return new JsonResponse(['success' => $success && ! $hasForbiddenIds, 'messages' => [], 'conflicts' => $conflicts, 'deleted' => $deletedIds]);
    }

    /**
     * Returns a translation as it's compared: as it's saved (a blank one is empty, see {@see Message::normalizeTranslation()}),
     * with the line breaks as \n (the fields always give them as \n).
     */
    private static function comparable(mixed $translation): string
    {
        return str_replace(["\r\n", "\r"], "\n", (string) Message::normalizeTranslation(is_scalar($translation) ? $translation : null));
    }

    /**
     * Translates the selected messages with AI, in the queue: their empty translations in the target languages, or all of
     * them when `overwrite` is set.
     */
    public function translateWithAi(Request $request): JsonResponse
    {
        $category = $this->getRequiredCategoryParam($request);
        [$sourceLanguage, $targetLanguages] = $this->getAiLanguagesParams($request);
        $ids = array_values(array_filter(array_map('intval', (array) $request->input('sourceMessageId', []))));
        abort_if($ids === [], 400, 'Invalid source message IDs.');

        if (! AiTranslationService::isAvailable()) {
            return $this->aiUnavailableResponse();
        }

        // Not queued when nothing can be translated, saying why
        $overwrite = $request->boolean('overwrite');
        $count = $this->aiTranslations->countTranslations($category, $ids, $sourceLanguage, $targetLanguages, $overwrite);
        if ($count === 0) {
            return new JsonResponse([
                'success' => false,
                'error' => $overwrite
                    ? t('Nothing to translate: the selected messages have no text in {source}.', ['source' => $this->aiSourceName($sourceLanguage)], 'translations-admin').$this->aiSourceHint($sourceLanguage)
                    : t('Nothing to translate: the selected messages have no text in {source}, or are already translated in the chosen languages.', ['source' => $this->aiSourceName($sourceLanguage)], 'translations-admin').$this->aiSourceHint($sourceLanguage),
            ]);
        }

        try {
            $jobId = $this->dispatchAiJob(new TranslateWithAiJob($category, $ids, $sourceLanguage, $targetLanguages, $overwrite, HtmlHelper::canSaveHtml()));
        } catch (Throwable $e) {
            return $this->aiFailedResponse($e);
        }

        return new JsonResponse([
            'success' => true,
            'message' => t('{count, plural, =1{# translation is} other{# translations are}} queued for AI.', ['count' => $count], 'translations-admin'),
            // To show its progress, and reload the translations once it's done
            'jobId' => $jobId,
        ]);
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
            // Just added, with its translations
            'dateUpdated' => $sourceMessage->dateCreated,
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
        $allowedCategories = $this->accessibleCategories();

        return array_keys(array_filter($categories, fn ($category) => in_array($category, $allowedCategories, true)));
    }
}
