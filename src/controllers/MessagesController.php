<?php

namespace mutation\translate\controllers;

use Craft;
use mutation\translate\base\Controller;
use mutation\translate\bundles\TranslateBundle;
use mutation\translate\helpers\HtmlHelper;
use mutation\translate\helpers\LocaleHelper;
use mutation\translate\helpers\PermissionHelper;
use mutation\translate\models\Message;
use mutation\translate\models\SourceMessage;
use mutation\translate\Translate;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;

class MessagesController extends Controller
{
    public function actionIndex($category = null)
    {
        if ($category !== null && !in_array($category, Translate::getInstance()->settings->getCategories(), true)) {
            throw new NotFoundHttpException(Craft::t('translations-admin', 'Invalid category.'));
        }
        // Only the categories the user can access
        $categories = $this->getAccessibleCategories();
        if ($category !== null && !in_array($category, $categories, true)) {
            throw new ForbiddenHttpException(Craft::t('translations-admin', 'You aren’t allowed to access the “{category}” category.', ['category' => $category]));
        }
        if ($categories === []) {
            throw new ForbiddenHttpException(Craft::t('translations-admin', 'You aren’t allowed to access any category.'));
        }

        $this->view->registerAssetBundle(TranslateBundle::class);

        $pluginName = Translate::getInstance()->settings->pluginName;
        $templateTitle = Craft::t('translations-admin', 'Messages');

        return $this->renderTemplate('translations-admin/index', [
            'title' => $templateTitle,
            'docTitle' => "{$pluginName} - {$templateTitle}",
            'selectedSubnavItem' => 'translations',
            'categories' => $categories,
            'category' => $category ?? $categories[0],
        ]);
    }

    public function actionGetTranslations()
    {
        $category = $this->getRequiredCategoryParam();

        $sourceMessages = Translate::getInstance()->sourceMessage->getSourceMessagesArrayByCategory($category);

        return $this->asJson([
            'languages' => array_map(
                function($locale) {
                    return [
                        'id' => $locale->id,
                        'displayName' => $locale->getDisplayName(Craft::$app->language),
                        'nativeName' => $locale->getLanguageID() !== Craft::$app->getLocale()->getLanguageID()
                            ? $locale->getDisplayName()
                            : false,
                        // The languages the user can translate (see PermissionHelper::canSaveLanguage())
                        'editable' => PermissionHelper::canSaveLanguage($locale->id),
                    ];
                },
                LocaleHelper::getSiteLocales()
            ),
            'sourceMessages' => $sourceMessages,
        ]);
    }

    public function actionAdd()
    {
        $this->requirePostRequest();
        $this->requirePermission(Translate::ADD_TRANSLATIONS_PERMISSION);

        $message = $this->request->getRequiredBodyParam('message');
        if (!is_string($message)) {
            throw new BadRequestHttpException('Invalid message.');
        }
        $category = $this->getRequiredCategoryParam();

        if (Translate::getInstance()->sourceMessage->getSourceMessageId($category, $message) !== null) {
            return $this->asJson([
                'success' => false,
                'error' => Craft::t('translations-admin', 'This message already exists in the category.'),
            ]);
        }

        $sourceMessage = Translate::getInstance()->messages->addMessage($message, $category);

        if (!$sourceMessage) {
            return $this->asJson(['success' => false]);
        }

        return $this->asJson([
            'success' => true,
            'sourceMessage' => $this->serializeSourceMessage($sourceMessage),
        ]);
    }

    public function actionAddMultiple()
    {
        $this->requirePostRequest();
        $this->requirePermission(Translate::ADD_TRANSLATIONS_PERMISSION);

        $sourceMessages = $this->request->getRequiredBodyParam('sourceMessages');
        if (!is_array($sourceMessages)) {
            throw new BadRequestHttpException('Invalid source messages.');
        }
        $category = $this->getRequiredCategoryParam();

        // Only the translations of the languages the user can save. The other ones are reported, when they aren't empty
        $pasted = [];
        $skippedLanguages = [];
        foreach ($sourceMessages as $sourceMessage) {
            if (!is_array($sourceMessage) || !isset($sourceMessage['message']) || !is_string($sourceMessage['message'])) {
                continue;
            }
            $languages = null;
            if (isset($sourceMessage['languages']) && is_array($sourceMessage['languages'])) {
                $languages = [];
                foreach (array_filter($sourceMessage['languages'], 'is_string') as $language => $translation) {
                    if (PermissionHelper::canSaveLanguage((string)$language)) {
                        $languages[$language] = $translation;
                    } elseif (trim($translation) !== '') {
                        $skippedLanguages[(string)$language] = true;
                    }
                }
            }
            $pasted[] = ['message' => $sourceMessage['message'], 'languages' => $languages];
        }

        // Not when a pasted translation has HTML the user isn't allowed to save. The messages already in the category aren't
        // pasted (their translations aren't changed), so they aren't checked.
        if (!HtmlHelper::canSaveHtml()) {
            $existingIds = Translate::getInstance()->sourceMessage->getSourceMessageIdsByCategory($category);
            foreach ($pasted as $sourceMessage) {
                if (isset($existingIds[SourceMessage::hash($sourceMessage['message'])])) {
                    continue;
                }
                foreach ($sourceMessage['languages'] ?? [] as $translation) {
                    if (HtmlHelper::containsHtml($translation)) {
                        return $this->asJson([
                            'success' => false,
                            'error' => Craft::t('translations-admin', 'Translations not pasted: you aren’t allowed to save HTML in the translations (“{translation}”).', ['translation' => mb_strimwidth($translation, 0, 80, '…')]),
                        ]);
                    }
                }
            }
        }

        $addedSourceMessages = [];
        foreach ($pasted as $sourceMessage) {
            if ($addedSourceMessage = Translate::getInstance()->messages->addMessage($sourceMessage['message'], $category, $sourceMessage['languages'])) {
                $addedSourceMessages[] = $addedSourceMessage;
            }
        }

        return $this->asJson([
            'success' => count($addedSourceMessages) > 0,
            'sourceMessages' => array_map(fn($sourceMessage) => $this->serializeSourceMessage($sourceMessage), $addedSourceMessages),
            'skippedLanguages' => $addedSourceMessages === [] ? [] : array_keys($skippedLanguages),
        ]);
    }

    public function actionDelete()
    {
        $this->requirePostRequest();
        $this->requirePermission(Translate::DELETE_TRANSLATIONS_PERMISSION);

        $ids = array_map('intval', (array)$this->request->getRequiredBodyParam('sourceMessageId'));
        $categories = $this->getSourceMessageCategories($ids);
        $sourceMessageIds = $this->getAllowedIds($categories);

        // Like the save action, the messages deleted in the meantime are ignored, only the ones of other categories are a failure
        $hasForbiddenIds = count($sourceMessageIds) < count($categories);

        // Not the messages translated in languages the user can't save (deleting them would delete these translations), like
        // Craft's entries, which can only be deleted for all sites by the users who can edit them
        $siteLocaleIds = LocaleHelper::getSiteLocaleIds();
        $readOnlyLanguages = array_diff($siteLocaleIds, PermissionHelper::savableLanguages($siteLocaleIds));
        $keptIds = [];
        if ($readOnlyLanguages !== [] && $sourceMessageIds !== []) {
            foreach (Translate::getInstance()->sourceMessage->getTranslationsByIds($sourceMessageIds) as $id => $translations) {
                foreach ($readOnlyLanguages as $language) {
                    if (Message::normalizeTranslation($translations[$language] ?? null) !== null) {
                        $keptIds[] = $id;
                        break;
                    }
                }
            }
            $sourceMessageIds = array_values(array_diff($sourceMessageIds, $keptIds));
        }

        Translate::getInstance()->messages->deleteMessages($sourceMessageIds);

        return $this->asJson([
            'success' => !$hasForbiddenIds && $keptIds === [],
            'deleted' => $sourceMessageIds,
            'error' => $keptIds === [] ? null : Craft::t('translations-admin', '{count, plural, =1{A message wasn’t deleted: it has} other{# messages weren’t deleted: they have}} translations in languages you aren’t allowed to change.', ['count' => count($keptIds)]),
        ]);
    }

    public function actionSave()
    {
        $this->requirePostRequest();
        $this->requirePermission(Translate::SAVE_TRANSLATIONS_PERMISSION);

        $translations = (array)$this->request->getRequiredBodyParam('translations');

        $ids = [];
        foreach ($translations as $items) {
            foreach (array_keys((array)$items) as $id) {
                $ids[] = (int)$id;
            }
        }
        $categories = $this->getSourceMessageCategories($ids);
        $allowedIds = array_flip($this->getAllowedIds($categories));
        $allowedTranslations = array_map(fn($items) => array_intersect_key((array)$items, $allowedIds), $translations);

        // The messages deleted in the meantime are ignored, only the ones of other categories are a failure. They're returned,
        // so the page tells their changes weren't saved
        $hasForbiddenIds = count($allowedIds) < count($categories);
        $deletedIds = array_values(array_diff(array_unique($ids), array_keys($categories)));

        // Nothing is saved in a language the user can't save translations in (see PermissionHelper::canSaveLanguage())
        foreach ($allowedTranslations as $language => $items) {
            if ((array)$items !== [] && !PermissionHelper::canSaveLanguage((string)$language)) {
                return $this->asJson([
                    'success' => false,
                    'error' => Craft::t('translations-admin', 'Translations not saved: you aren’t allowed to save the translations in {language}.', ['language' => $language]),
                    'messages' => [],
                ]);
            }
        }

        // The saved translations: for the HTML and conflict checks
        $canSaveHtml = HtmlHelper::canSaveHtml();
        $originals = $this->request->getBodyParam('originals');
        $checksConflicts = is_array($originals) && !$this->request->getBodyParam('overwrite');
        $currentTranslations = !$canSaveHtml || $checksConflicts
            ? Translate::getInstance()->sourceMessage->getTranslationsByIds(array_keys($allowedIds))
            : [];

        // Nothing is saved when a translation has HTML the user isn't allowed to save. Like the import, the HTML that's
        // already saved (e.g. by an admin) can be sent again
        if (!$canSaveHtml) {
            foreach ($allowedTranslations as $language => $items) {
                foreach ((array)$items as $id => $translation) {
                    if (
                        is_string($translation)
                        && HtmlHelper::containsHtml($translation)
                        && $translation !== ($currentTranslations[(int)$id][$language] ?? null)
                    ) {
                        return $this->asJson([
                            'success' => false,
                            'error' => Craft::t('translations-admin', 'Translations not saved: you aren’t allowed to save HTML in the translations (“{translation}”).', ['translation' => mb_strimwidth($translation, 0, 80, '…')]),
                            'messages' => [],
                        ]);
                    }
                }
            }
        }

        // The translations someone else changed since they were loaded (`originals`, the values they were changed from): not
        // replaced, they're returned as conflicts, unless they're overwritten
        $conflicts = [];
        if ($checksConflicts) {
            foreach ($allowedTranslations as $language => $items) {
                $languageOriginals = (array)($originals[$language] ?? []);
                foreach ((array)$items as $id => $translation) {
                    if (!array_key_exists($id, $languageOriginals)) {
                        continue;
                    }
                    $saved = self::comparable($currentTranslations[(int)$id][$language] ?? null);
                    // Not when it was changed to the same translation
                    if ($saved !== self::comparable($languageOriginals[$id]) && $saved !== self::comparable($translation)) {
                        $conflicts[] = ['id' => (int)$id, 'language' => $language, 'translation' => $saved];
                        unset($allowedTranslations[$language][$id]);
                    }
                }
            }
        }

        $success = Translate::getInstance()->messages->saveTranslations($allowedTranslations);

        // The messages key is always empty, like the previous versions
        return $this->asJson([
            'success' => $success && !$hasForbiddenIds,
            'messages' => [],
            'conflicts' => $conflicts,
            'deleted' => $deletedIds,
        ]);
    }

    /**
     * Returns a translation as it's compared: as it's saved (a blank one is empty, see {@see Message::normalizeTranslation()}),
     * with the line breaks as \n (the fields always give them as \n).
     */
    private static function comparable(mixed $translation): string
    {
        return str_replace(["\r\n", "\r"], "\n", (string)Message::normalizeTranslation(is_scalar($translation) ? $translation : null));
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
                array_map(fn($translation) => $translation ?? '', $sourceMessage->getTranslations())
            ),
            'dateCreated' => $sourceMessage->dateCreated,
            // Just added, with its translations
            'dateUpdated' => $sourceMessage->dateCreated,
        ];
    }

    /**
     * Returns the categories of the source messages that exist, indexed by ID.
     *
     * @return array<int, string|null>
     */
    private function getSourceMessageCategories(array $ids): array
    {
        if (count($ids) === 0) {
            return [];
        }

        return SourceMessage::find()
            ->select(['category'])
            ->where(['id' => array_unique($ids)])
            ->indexBy('id')
            ->column();
    }

    /**
     * Returns the IDs of the source messages that are in the categories of the settings the user can access.
     *
     * @param array<int, string|null> $categories The categories, indexed by source message ID
     * @return int[]
     */
    private function getAllowedIds(array $categories): array
    {
        $allowedCategories = $this->getAccessibleCategories();

        return array_keys(array_filter($categories, fn($category) => in_array($category, $allowedCategories, true)));
    }
}
