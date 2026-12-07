<?php

use CraftCms\Cms\Support\Url;
use CraftCms\Cms\User\Models\User;
use mutation\translate\tests\TestCase;
use mutation\translate\Translate;

pest()->extend(TestCase::class)->in('php');

/**
 * A control panel user with access to the plugin, and other permissions
 *
 * @param  string[]  $permissions
 */
function userWith(array $permissions = []): User
{
    return User::factory()->withPermissions(['accessCp', Translate::ACCESS_PLUGIN_PERMISSION, ...$permissions])->create();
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
