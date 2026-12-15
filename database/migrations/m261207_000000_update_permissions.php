<?php

use CraftCms\Cms\Database\Migration;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\User\UserPermissions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use mutation\translate\helpers\LocaleHelper;
use mutation\translate\helpers\PermissionHelper;
use mutation\translate\Translate;

/**
 * Updates the permissions of the Craft 5 versions:
 * - Gives the categories and the site languages to the users and user groups with access to the plugin: each one now has
 *   its own permission, like the sections of entries (the Craft 5 versions gave all of them)
 * - Replaces "Use translations utilities" with "Parse templates" and "Import and export PHP translation files"
 * - Removes "Change translations settings": the settings are only for admins, like Craft's settings
 *
 * Not after 4.4.0 of the Craft 5 versions, which has the same permissions and updated them: the users and groups keep the
 * categories and languages they were given since.
 */
return new class extends Migration
{
    /** The "Use translations utilities" permission of the Craft 5 versions */
    private const UTILITIES_PERMISSION = 'translationsUtilities';

    /** The "Change translations settings" permission of the Craft 5 versions before 4.4.0 */
    private const SETTINGS_PERMISSION = 'changeTranslationsSettings';

    /** The version of the Craft 5 plugin with the permissions of this one */
    private const PERMISSIONS_SCHEMA_VERSION = '4.4.0';

    public function up(): void
    {
        // The schema version installed in this environment, before this update
        $installed = DB::table(Table::PLUGINS)->where('handle', 'translations-admin')->value('schemaVersion');
        if ($installed !== null && version_compare($installed, self::PERMISSIONS_SCHEMA_VERSION, '>=')) {
            return;
        }

        // The permissions given with another one, by its name
        $grants = [
            Translate::ACCESS_PLUGIN_PERMISSION => [
                ...array_map(PermissionHelper::categoryPermission(...), Translate::getInstance()->getSettings()->getCategories()),
                ...array_map(PermissionHelper::languagePermission(...), LocaleHelper::getSiteLocaleIds()),
            ],
            self::UTILITIES_PERMISSION => [Translate::PARSE_TEMPLATES_PERMISSION, Translate::PHP_TRANSLATION_FILES_PERMISSION],
        ];

        $this->grantToUsers($grants);
        $this->grantToGroups($grants);
        $this->deletePermission(self::UTILITIES_PERMISSION);
        $this->deletePermission(self::SETTINGS_PERMISSION);
        app(UserPermissions::class)->reset();
    }

    /**
     * The users given the permissions directly (the users of each environment, in the database)
     *
     * @param  array<string, string[]>  $grants
     */
    private function grantToUsers(array $grants): void
    {
        $now = now('UTC')->format('Y-m-d H:i:s');
        foreach ($grants as $given => $permissions) {
            $userIds = DB::table(Table::USERPERMISSIONS_USERS)
                ->whereIn('permissionId', $this->permissionIds($given))
                ->distinct()
                ->pluck('userId');
            if ($userIds->isEmpty()) {
                continue;
            }

            foreach ($permissions as $permission) {
                $permissionId = $this->permissionIds($permission)->first() ?? DB::table(Table::USERPERMISSIONS)->insertGetId([
                    'name' => $permission,
                    'dateCreated' => $now,
                    'dateUpdated' => $now,
                    'uid' => (string) Str::uuid(),
                ]);
                $granted = DB::table(Table::USERPERMISSIONS_USERS)->where('permissionId', $permissionId)->pluck('userId')->all();

                $rows = $userIds->diff($granted)->map(fn ($userId) => [
                    'permissionId' => $permissionId,
                    'userId' => $userId,
                    'dateCreated' => $now,
                    'dateUpdated' => $now,
                    'uid' => (string) Str::uuid(),
                ])->values()->all();
                foreach (array_chunk($rows, 500) as $batch) {
                    DB::table(Table::USERPERMISSIONS_USERS)->insert($batch);
                }
            }
        }
    }

    /**
     * The user groups, in the project config: once, where it's changed (the other environments get the change with the
     * project config)
     *
     * @param  array<string, string[]>  $grants
     */
    private function grantToGroups(array $grants): void
    {
        $projectConfig = app(ProjectConfig::class);
        $schemaVersion = $projectConfig->get(ProjectConfig::PATH_PLUGINS.'.translations-admin.schemaVersion', true);
        if ($schemaVersion === null || version_compare($schemaVersion, self::PERMISSIONS_SCHEMA_VERSION, '>=')) {
            return;
        }

        foreach ((array) ($projectConfig->get(ProjectConfig::PATH_USER_GROUPS) ?? []) as $uid => $group) {
            $permissions = is_array($group['permissions'] ?? null) ? $group['permissions'] : [];
            $updated = $permissions;
            foreach ($grants as $given => $granted) {
                $current = array_map(Str::lower(...), $updated);
                if (in_array(Str::lower($given), $current, true)) {
                    $updated = [...$updated, ...array_filter($granted, fn (string $permission) => ! in_array(Str::lower($permission), $current, true))];
                }
            }
            $removed = [Str::lower(self::UTILITIES_PERMISSION), Str::lower(self::SETTINGS_PERMISSION)];
            $updated = array_values(array_filter($updated, fn (string $permission) => ! in_array(Str::lower($permission), $removed, true)));
            if ($updated === $permissions) {
                continue;
            }
            sort($updated);

            $projectConfig->set(
                ProjectConfig::PATH_USER_GROUPS.".$uid.permissions",
                $updated,
                'Update the Translations admin permissions of the user groups',
            );
        }
    }

    /**
     * Deletes a permission that isn't used anymore, with the users and groups it was given to
     */
    private function deletePermission(string $permission): void
    {
        $ids = $this->permissionIds($permission);
        DB::table(Table::USERPERMISSIONS_USERS)->whereIn('permissionId', $ids)->delete();
        DB::table(Table::USERPERMISSIONS_USERGROUPS)->whereIn('permissionId', $ids)->delete();
        DB::table(Table::USERPERMISSIONS)->whereIn('id', $ids)->delete();
    }

    private function permissionIds(string $permission): Collection
    {
        return DB::table(Table::USERPERMISSIONS)->whereRaw('LOWER(name) = ?', [Str::lower($permission)])->pluck('id');
    }
};
