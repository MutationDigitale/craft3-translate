<?php

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\User\Data\UserGroup;
use CraftCms\Cms\User\UserGroups;
use CraftCms\Cms\User\UserPermissions;
use CraftCms\Cms\User\Users;
use Illuminate\Console\OutputStyle;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use mutation\translate\helpers\HtmlHelper;
use mutation\translate\helpers\PermissionHelper;
use mutation\translate\Translate;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * The permissions of the plugin, by key: their nested permissions by key
 */
function permissionsTree(iterable $permissions): array
{
    $tree = [];
    foreach ($permissions as $permission) {
        $tree[$permission->key] = permissionsTree($permission->nested);
    }

    return $tree;
}

it('has flat permissions that each allow their own actions, and one permission per language and category, like Craft’s', function () {
    $tree = permissionsTree((fn () => $this->getPermissions())->call(Translate::getInstance()));

    expect($tree)->toBe([
        Translate::SAVE_TRANSLATIONS_PERMISSION => [],
        Translate::SAVE_HTML_TRANSLATIONS_PERMISSION => [],
        Translate::ADD_TRANSLATIONS_PERMISSION => [],
        Translate::DELETE_TRANSLATIONS_PERMISSION => [],
        Translate::EXPORT_TRANSLATIONS_PERMISSION => [],
        Translate::IMPORT_TRANSLATIONS_PERMISSION => [],
        Translate::TRANSLATE_WITH_AI_PERMISSION => [],
        Translate::PARSE_TEMPLATES_PERMISSION => [],
        Translate::PHP_TRANSLATION_FILES_PERMISSION => [],
        // Lowercase: Craft's permission names are case-insensitive
        'translateLanguage:en-us' => [],
        'translateLanguage:fr' => [],
        'translateLanguage:fr-ca' => [],
        'translationsCategory:site' => [],
        'translationsCategory:emails' => [],
    ]);
});

it('gives the languages of their permissions', function () {
    $fr = userWith([ONLY_SOME_LANGUAGES, PermissionHelper::languagePermission('fr')]);

    // Not French (Canada): a language of its own, even though it falls back to French
    expect(PermissionHelper::savableLanguages(['en-US', 'fr', 'fr-CA'], $fr))->toBe(['fr'])
        ->and(PermissionHelper::canSaveLanguage('fr-CA', userWith()))->toBeTrue();
});

it('adds up the languages and categories of the user groups, like Craft’s permissions', function () {
    // A group of French translators, and the user's own permissions for the emails
    $group = new UserGroup(['name' => 'French translators', 'handle' => 'frenchTranslators']);
    app(UserGroups::class)->saveGroup($group);
    app(UserPermissions::class)->saveGroupPermissions($group->id, [
        'accessCp',
        Translate::ACCESS_PLUGIN_PERMISSION,
        PermissionHelper::languagePermission('fr'),
        PermissionHelper::languagePermission('fr-CA'),
        PermissionHelper::categoryPermission('site'),
    ]);
    $user = userWith([ONLY_SOME_LANGUAGES, ONLY_SOME_CATEGORIES, PermissionHelper::languagePermission('en-US'), PermissionHelper::categoryPermission('emails')]);
    app(Users::class)->assignUserToGroups($user->id, [$group->id]);
    app(UserPermissions::class)->reset();

    expect(PermissionHelper::savableLanguages(['en-US', 'fr', 'fr-CA'], $user))->toBe(['en-US', 'fr', 'fr-CA'])
        ->and(PermissionHelper::accessibleCategories(['site', 'emails'], $user))->toBe(['site', 'emails']);
});

it('saves HTML with its permission, for every action that saves translations', function () {
    expect(HtmlHelper::canSaveHtml(userWith([Translate::SAVE_TRANSLATIONS_PERMISSION])))->toBeFalse()
        ->and(HtmlHelper::canSaveHtml(userWith([Translate::SAVE_HTML_TRANSLATIONS_PERMISSION])))->toBeTrue();
});

it('updates the permissions of the users and groups when updating from Craft 5', function () {
    $projectConfig = app(ProjectConfig::class);
    // Not in the YAML files of the test app
    $projectConfig->writeYamlAutomatically(false);
    $projectConfig->set(ProjectConfig::PATH_PLUGINS.'.translations-admin.schemaVersion', '1.0.0');
    // Installed by a Craft 5 version before 4.4.0
    DB::table(Table::PLUGINS)->where('handle', 'translations-admin')->update(['schemaVersion' => '1.3.0']);

    $withAccess = userWith([ONLY_SOME_CATEGORIES, ONLY_SOME_LANGUAGES]);
    $withoutAccess = userWith([ONLY_SOME_CATEGORIES, ONLY_SOME_LANGUAGES]);
    app(UserPermissions::class)->saveUserPermissions($withoutAccess->id, ['accessCp']);
    // "Use translations utilities", which isn't registered anymore
    $utilitiesId = DB::table(Table::USERPERMISSIONS)->insertGetId(['name' => 'translationsUtilities', 'dateCreated' => now(), 'dateUpdated' => now(), 'uid' => (string) Str::uuid()]);
    DB::table(Table::USERPERMISSIONS_USERS)->insert(['permissionId' => $utilitiesId, 'userId' => $withAccess->id, 'dateCreated' => now(), 'dateUpdated' => now(), 'uid' => (string) Str::uuid()]);
    // And "Change translations settings", removed
    $settingsId = DB::table(Table::USERPERMISSIONS)->insertGetId(['name' => 'changetranslationssettings', 'dateCreated' => now(), 'dateUpdated' => now(), 'uid' => (string) Str::uuid()]);
    DB::table(Table::USERPERMISSIONS_USERS)->insert(['permissionId' => $settingsId, 'userId' => $withAccess->id, 'dateCreated' => now(), 'dateUpdated' => now(), 'uid' => (string) Str::uuid()]);

    $groups = app(UserGroups::class);
    $translators = new UserGroup(['name' => 'Translators', 'handle' => 'translators']);
    $editors = new UserGroup(['name' => 'Editors', 'handle' => 'editors']);
    $groups->saveGroup($translators);
    $groups->saveGroup($editors);
    app(UserPermissions::class)->saveGroupPermissions($translators->id, ['accessCp', Translate::ACCESS_PLUGIN_PERMISSION, PermissionHelper::categoryPermission('site')]);
    $projectConfig->set(ProjectConfig::PATH_USER_GROUPS.".$translators->uid.permissions", [
        ...$projectConfig->get(ProjectConfig::PATH_USER_GROUPS.".$translators->uid.permissions"),
        'translationsutilities',
        'changetranslationssettings',
    ]);
    app(UserPermissions::class)->saveGroupPermissions($editors->id, ['accessCp']);

    $migration = require dirname(__DIR__, 2).'/database/migrations/m261207_000000_update_permissions.php';
    $migration->setOutput(new OutputStyle(new ArrayInput([]), new BufferedOutput));
    $migration->up();

    $groupPermissions = fn (UserGroup $group) => array_map(Str::lower(...), $projectConfig->get(ProjectConfig::PATH_USER_GROUPS.".$group->uid.permissions") ?? []);

    expect(PermissionHelper::accessibleCategories(['site', 'emails'], $withAccess->fresh()))->toBe(['site', 'emails'])
        ->and(PermissionHelper::accessibleCategories(['site', 'emails'], $withoutAccess->fresh()))->toBe([])
        ->and(PermissionHelper::savableLanguages(['en-US', 'fr', 'fr-CA'], $withAccess->fresh()))->toBe(['en-US', 'fr', 'fr-CA'])
        ->and(PermissionHelper::savableLanguages(['en-US', 'fr', 'fr-CA'], $withoutAccess->fresh()))->toBe([])
        // "Use translations utilities" is split in two
        ->and($withAccess->fresh()->can(Translate::PARSE_TEMPLATES_PERMISSION))->toBeTrue()
        ->and($withAccess->fresh()->can(Translate::PHP_TRANSLATION_FILES_PERMISSION))->toBeTrue()
        ->and($withoutAccess->fresh()->can(Translate::PARSE_TEMPLATES_PERMISSION))->toBeFalse()
        ->and(DB::table(Table::USERPERMISSIONS)->where('name', 'translationsUtilities')->exists())->toBeFalse()
        // "Change translations settings" is removed: the settings are only for admins
        ->and(DB::table(Table::USERPERMISSIONS)->whereRaw('LOWER(name) = ?', ['changetranslationssettings'])->exists())->toBeFalse()
        ->and($groupPermissions($translators))->toContain('translationscategory:site', 'translationscategory:emails', 'translatelanguage:fr-ca', 'parsetranslationstemplates', 'translationsphpfiles')
        ->not->toContain('translationsutilities')
        ->not->toContain('changetranslationssettings')
        ->and($groupPermissions($editors))->not->toContain('translationscategory:site');

    // Not again once updated (e.g. on the other environments, which get the groups with the project config)
    $projectConfig->set(ProjectConfig::PATH_PLUGINS.'.translations-admin.schemaVersion', '4.4.0');
    app(UserPermissions::class)->saveGroupPermissions($translators->id, ['accessCp', Translate::ACCESS_PLUGIN_PERMISSION]);
    $migration->up();

    expect($groupPermissions($translators))->not->toContain('translationscategory:site');
});

it('keeps the permissions of the users and groups when updating from 4.4.0, which has the same permissions', function () {
    $projectConfig = app(ProjectConfig::class);
    $projectConfig->writeYamlAutomatically(false);
    $projectConfig->set(ProjectConfig::PATH_PLUGINS.'.translations-admin.schemaVersion', '4.4.0');
    DB::table(Table::PLUGINS)->where('handle', 'translations-admin')->update(['schemaVersion' => '4.4.0']);

    // Only given some categories and languages on 4.4.0
    $user = userWith([ONLY_SOME_CATEGORIES, ONLY_SOME_LANGUAGES, PermissionHelper::categoryPermission('site'), PermissionHelper::languagePermission('fr')]);
    $translators = new UserGroup(['name' => 'Translators', 'handle' => 'translators']);
    app(UserGroups::class)->saveGroup($translators);
    app(UserPermissions::class)->saveGroupPermissions($translators->id, ['accessCp', Translate::ACCESS_PLUGIN_PERMISSION, PermissionHelper::categoryPermission('site')]);

    $migration = require dirname(__DIR__, 2).'/database/migrations/m261207_000000_update_permissions.php';
    $migration->setOutput(new OutputStyle(new ArrayInput([]), new BufferedOutput));
    $migration->up();

    expect(PermissionHelper::accessibleCategories(['site', 'emails'], $user->fresh()))->toBe(['site'])
        ->and(PermissionHelper::savableLanguages(['en-US', 'fr', 'fr-CA'], $user->fresh()))->toBe(['fr'])
        ->and(array_map(Str::lower(...), $projectConfig->get(ProjectConfig::PATH_USER_GROUPS.".$translators->uid.permissions")))
        ->not->toContain('translationscategory:emails');
});
