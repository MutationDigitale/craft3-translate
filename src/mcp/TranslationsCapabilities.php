<?php

namespace mutation\translate\mcp;

use craft\mcp\attributes\RequiresPermission;
use craft\mcp\McpActor;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;
use mutation\translate\base\Controller;
use mutation\translate\helpers\DbHelper;
use mutation\translate\helpers\HtmlHelper;
use mutation\translate\helpers\LocaleHelper;
use mutation\translate\helpers\PermissionHelper;
use mutation\translate\models\Message;
use mutation\translate\Translate;

/**
 * The translations for the MCP clients of Craft's MCP server (Craft 5.12 and later, see Translate::initMcp()): the categories
 * and languages, the messages (e.g. the ones with an empty translation), and saving translations. With the same permissions
 * as the control panel, including the categories and the languages the user can translate.
 *
 * Only loaded by Craft's MCP server: the classes it uses don't exist before Craft 5.12.
 *
 * @internal
 */
class TranslationsCapabilities
{
    private const TRANSLATIONS_SCHEMA = [
        'type' => 'array',
        'minItems' => 1,
        'maxItems' => 500,
        'description' => 'The translations to save. A message is identified by its ID (from translations_search) or by its exact text.',
        'items' => [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'integer', 'description' => 'The ID of the message.'],
                'message' => ['type' => 'string', 'description' => 'The exact text of the message, when the ID isn’t given.'],
                'translation' => ['type' => 'string', 'description' => 'The translation. Keep the ICU placeholders of the message (e.g. {name}, or the plural cases) and its HTML. An empty string empties the translation.'],
            ],
            'required' => ['translation'],
            'additionalProperties' => false,
        ],
    ];

    // Not the plugin's services and settings from Craft's container, which would create other instances of them (e.g. the
    // events of the plugin's services wouldn't be triggered)
    public function __construct(
        private readonly McpActor $actor,
    ) {
    }

    /** @return array{categories: list<array{category: string, messages: int, empty: array<string, int>}>, languages: list<array{id: string, name: string, canSave: bool}>} */
    #[McpTool(
        name: 'translations_overview',
        description: 'Lists the static message translation categories (e.g. “site”) and the site languages of the Translations admin plugin, with the number of messages of each category and of empty translations in each language. Start here before searching or saving translations.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    // Like the control panel, which the plugin is part of (like Craft's tools)
    #[RequiresPermission('accessCp')]
    #[RequiresPermission(Controller::ACCESS_PLUGIN_PERMISSION)]
    public function overview(): array
    {
        $user = $this->actor->user();
        $categories = $this->categories();
        $emptyCounts = Translate::getInstance()->sourceMessage->getEmptyCounts($categories, LocaleHelper::getSiteLocaleIds());
        $messageCounts = Translate::getInstance()->sourceMessage->getMessageCounts($categories);

        return [
            'categories' => array_map(fn(string $category) => [
                'category' => $category,
                'messages' => $messageCounts[$category] ?? 0,
                'empty' => $emptyCounts[$category] ?? [],
            ], $categories),
            'languages' => array_map(fn($locale) => [
                'id' => $locale->id,
                'name' => $locale->getDisplayName('en'),
                'canSave' => $user->can(Translate::SAVE_TRANSLATIONS_PERMISSION) && PermissionHelper::canSaveLanguage($locale->id, $user),
            ], LocaleHelper::getSiteLocales()),
        ];
    }

    /**
     * @param  string  $category  A category of translations_overview.
     * @param  string|null  $query  Only the messages containing this text, in the message or its translations (case-insensitive).
     * @param  string|null  $emptyIn  Only the messages with an empty translation in this language (a language ID of translations_overview).
     * @return array{total: int, offset: int, messages: list<array{id: int, message: string, translations: array<string, string|null>}>}
     */
    #[McpTool(
        name: 'translations_search',
        description: 'Searches the messages of a translation category with their translations in every site language: by text, or the ones with an empty translation in a language. Empty translations are null.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    // Like the control panel, which the plugin is part of (like Craft's tools)
    #[RequiresPermission('accessCp')]
    #[RequiresPermission(Controller::ACCESS_PLUGIN_PERMISSION)]
    public function search(
        string $category,
        ?string $query = null,
        ?string $emptyIn = null,
        #[Schema(minimum: 1, maximum: 200)]
        int $limit = 50,
        #[Schema(minimum: 0)]
        int $offset = 0,
    ): array {
        $this->requireCategory($category);
        if ($emptyIn !== null && $emptyIn !== '') {
            $this->requireLanguage($emptyIn);
        }

        $searched = $query !== null && trim($query) !== '' ? mb_strtolower(trim($query)) : null;
        $messages = array_filter(Translate::getInstance()->sourceMessage->getSourceMessagesArrayByCategory($category), function(array $sourceMessage) use ($searched, $emptyIn): bool {
            if ($emptyIn !== null && $emptyIn !== '' && trim((string) ($sourceMessage['languages'][$emptyIn] ?? '')) !== '') {
                return false;
            }
            if ($searched === null) {
                return true;
            }
            foreach ([$sourceMessage['message'], ...array_values($sourceMessage['languages'])] as $text) {
                if ($text !== null && str_contains(mb_strtolower((string) $text), $searched)) {
                    return true;
                }
            }

            return false;
        });

        $limit = max(1, min(200, $limit));
        $offset = max(0, $offset);

        return [
            'total' => count($messages),
            'offset' => $offset,
            'messages' => array_map(fn(array $sourceMessage) => [
                'id' => (int) $sourceMessage['id'],
                'message' => $sourceMessage['message'],
                'translations' => array_map(Message::normalizeTranslation(...), $sourceMessage['languages']),
            ], array_slice(array_values($messages), $offset, $limit)),
        ];
    }

    /**
     * @param  string  $category  A category of translations_overview.
     * @param  string  $language  The language of the translations (a language ID of translations_overview).
     * @param  list<array{id?: int, message?: string, translation: string}>  $translations
     * @param  bool  $overwrite  Whether existing translations are replaced. By default, only the empty translations are filled, the other ones are skipped.
     * @return array{saved: int, skipped: list<array{id: int|null, message: string|null, reason: string}>}
     */
    #[McpTool(
        name: 'translations_save',
        description: 'Saves translations of messages of a category in one language (static message translations of the Translations admin plugin). Only fills the empty translations unless overwrite is true.',
        // Destructive: with overwrite, existing translations are replaced (MCP clients ask to confirm)
        annotations: new ToolAnnotations(destructiveHint: true, idempotentHint: true),
    )]
    // Like the control panel, which the plugin is part of (like Craft's tools)
    #[RequiresPermission('accessCp')]
    #[RequiresPermission(Controller::ACCESS_PLUGIN_PERMISSION)]
    #[RequiresPermission(Translate::SAVE_TRANSLATIONS_PERMISSION)]
    public function save(
        string $category,
        string $language,
        #[Schema(definition: self::TRANSLATIONS_SCHEMA)]
        array $translations,
        bool $overwrite = false,
    ): array {
        $user = $this->actor->user();
        $this->requireCategory($category);
        $this->requireLanguage($language);
        if (!PermissionHelper::canSaveLanguage($language, $user)) {
            throw new ToolCallException("You aren’t allowed to save the translations in [$language].");
        }

        $sourceMessages = Translate::getInstance()->sourceMessage->getSourceMessagesArrayByCategory($category);
        $byId = array_column($sourceMessages, null, 'id');
        $byMessage = array_column($sourceMessages, null, 'message');
        $canSaveHtml = HtmlHelper::canSaveHtml($user);

        $toSave = [];
        $skipped = [];
        foreach ($translations as $item) {
            $id = is_array($item) && isset($item['id']) ? (int) $item['id'] : null;
            $message = is_array($item) && isset($item['message']) ? (string) $item['message'] : null;
            $translation = is_array($item) ? ($item['translation'] ?? null) : null;
            $skip = function(string $reason) use (&$skipped, $id, $message): void {
                $skipped[] = ['id' => $id, 'message' => $message, 'reason' => $reason];
            };

            $sourceMessage = $id !== null ? ($byId[$id] ?? null) : ($message !== null ? ($byMessage[$message] ?? null) : null);
            if (!is_string($translation)) {
                $skip('No translation.');

                continue;
            }
            if ($sourceMessage === null) {
                $skip("Not a message of the [$category] category.");

                continue;
            }
            if (array_key_exists((int) $sourceMessage['id'], $toSave)) {
                $skip('The message is given more than once: only its first translation is saved.');

                continue;
            }
            $current = $sourceMessage['languages'][$language] ?? null;
            if (!$overwrite && trim((string) $current) !== '') {
                $skip('Already translated (set overwrite to replace it).');

                continue;
            }
            if (!DbHelper::canStoreTranslation($translation)) {
                $skip('Too long for the database.');

                continue;
            }
            // Like the control panel, the HTML that's already saved can be sent again
            if (!$canSaveHtml && HtmlHelper::containsHtml($translation) && $translation !== $current) {
                $skip('You aren’t allowed to save HTML in the translations.');

                continue;
            }
            $toSave[(int) $sourceMessage['id']] = $translation;
        }

        if ($toSave !== [] && !$overwrite) {
            // Not the translations saved meanwhile by someone else
            $saved = array_flip(Translate::getInstance()->messages->fillEmptyTranslations($language, $toSave));
            foreach ($toSave as $id => $translation) {
                // An empty translation is still empty
                if (!isset($saved[$id]) && Message::normalizeTranslation($translation) !== null) {
                    $skipped[] = ['id' => $id, 'message' => $byId[$id]['message'] ?? null, 'reason' => 'Already translated (set overwrite to replace it).'];
                    unset($toSave[$id]);
                }
            }
        } elseif ($toSave !== []) {
            Translate::getInstance()->messages->saveTranslations([$language => $toSave]);
        }

        return ['saved' => count($toSave), 'skipped' => $skipped];
    }

    /**
     * The categories the user can access (see the category permissions)
     *
     * @return string[]
     */
    private function categories(): array
    {
        return PermissionHelper::accessibleCategories(Translate::getInstance()->settings->getCategories(), $this->actor->user());
    }

    private function requireCategory(string $category): void
    {
        if (!in_array($category, $this->categories(), true)) {
            throw new ToolCallException("Invalid category [$category]: use a category of translations_overview.");
        }
    }

    private function requireLanguage(string $language): void
    {
        if (!in_array($language, LocaleHelper::getSiteLocaleIds(), true)) {
            throw new ToolCallException("Invalid language [$language]: use a language ID of translations_overview.");
        }
    }
}
