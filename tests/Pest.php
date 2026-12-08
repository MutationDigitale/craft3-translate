<?php

use CraftCms\Cms\Support\Url;
use CraftCms\Cms\User\Models\User;
use mutation\translate\helpers\LocaleHelper;
use mutation\translate\helpers\PermissionHelper;
use mutation\translate\tests\TestCase;
use mutation\translate\Translate;

pest()->extend(TestCase::class)->in('php');

/** In the permissions of {@see userWith()}: only the categories of the given category permissions */
const ONLY_SOME_CATEGORIES = 'test:onlySomeCategories';

/** In the permissions of {@see userWith()}: only the languages of the given language permissions */
const ONLY_SOME_LANGUAGES = 'test:onlySomeLanguages';

/**
 * A control panel user with access to the plugin, and other permissions. Like the users given access to the plugin, they
 * can access every category and translate every language, unless the permissions have {@see ONLY_SOME_CATEGORIES} or
 * {@see ONLY_SOME_LANGUAGES}.
 *
 * @param  string[]  $permissions
 */
function userWith(array $permissions = []): User
{
    $defaults = [];
    if (! in_array(ONLY_SOME_CATEGORIES, $permissions, true)) {
        $defaults = array_map(PermissionHelper::categoryPermission(...), Translate::getInstance()->getSettings()->getCategories());
    }
    if (! in_array(ONLY_SOME_LANGUAGES, $permissions, true)) {
        $defaults = [...$defaults, ...array_map(PermissionHelper::languagePermission(...), LocaleHelper::getSiteLocaleIds())];
    }
    $permissions = array_diff($permissions, [ONLY_SOME_CATEGORIES, ONLY_SOME_LANGUAGES]);

    return User::factory()->withPermissions(array_values(array_unique(['accessCp', Translate::ACCESS_PLUGIN_PERMISSION, ...$defaults, ...$permissions])))->create();
}

/**
 * Adds a message with its translations, and returns its ID
 *
 * @param  array<string, string|null>  $translations  By language
 */
function addMessage(string $message, array $translations = [], string $category = 'site'): int
{
    Translate::getInstance()->messages->importMessages($category, [['message' => $message, 'languages' => $translations]]);

    return Translate::getInstance()->sourceMessage->getSourceMessageId($category, $message);
}

/**
 * The translation of a message in a language
 */
function translation(int $id, string $language): ?string
{
    return Translate::getInstance()->sourceMessage->getTranslationsByIds([$id])[$id][$language] ?? null;
}

function actionUrl(string $action): string
{
    return Url::actionUrl("translations-admin/{$action}");
}
