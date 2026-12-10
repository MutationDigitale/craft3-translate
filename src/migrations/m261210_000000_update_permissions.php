<?php

namespace mutation\translate\migrations;

use Craft;
use craft\db\Migration;
use craft\db\Query;
use craft\db\Table;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\services\ProjectConfig;
use DateTime;
use mutation\translate\base\Controller;
use mutation\translate\helpers\LocaleHelper;
use mutation\translate\helpers\PermissionHelper;
use mutation\translate\Translate;

/**
 * Updates the permissions of the previous versions:
 * - Gives the categories and the site languages to the users and user groups with access to the plugin: each one now has
 *   its own permission, like the sections of entries (the previous versions gave all of them)
 * - Replaces "Use translations utilities" with "Parse templates" and "Import and export PHP translation files"
 * - Removes "Change translations settings": the settings are only for admins, like Craft's settings
 */
class m261210_000000_update_permissions extends Migration
{
    public function safeUp(): bool
    {
        // The permissions given with another one, by its name
        $grants = [
            Controller::ACCESS_PLUGIN_PERMISSION => [
                ...array_map([PermissionHelper::class, 'categoryPermission'], Translate::getInstance()->settings->getCategories()),
                ...array_map([PermissionHelper::class, 'languagePermission'], LocaleHelper::getSiteLocaleIds()),
            ],
            Translate::TRANSLATIONS_UTILITIES_PERMISSION => [Translate::PARSE_TEMPLATES_PERMISSION, Translate::PHP_TRANSLATION_FILES_PERMISSION],
        ];
        $removed = [Translate::TRANSLATIONS_UTILITIES_PERMISSION, Translate::CHANGE_TRANSLATIONS_SETTINGS_PERMISSION];

        $this->grantToUsers($grants);
        $this->updateGroups($grants, $removed);
        foreach ($removed as $permission) {
            $this->deletePermission($permission);
        }

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261210_000000_update_permissions cannot be reverted.\n";
        return false;
    }

    /**
     * The users given the permissions directly (the users of each environment, in the database)
     *
     * @param array<string, string[]> $grants
     */
    private function grantToUsers(array $grants): void
    {
        $now = Db::prepareDateForDb(new DateTime());
        foreach ($grants as $given => $permissions) {
            $userIds = (new Query())
                ->select(['userId'])
                ->distinct()
                ->from(Table::USERPERMISSIONS_USERS)
                ->where(['permissionId' => $this->permissionIds($given)])
                ->column();
            if ($userIds === []) {
                continue;
            }

            foreach ($permissions as $permission) {
                $permissionId = $this->permissionIds($permission)[0] ?? null;
                if ($permissionId === null) {
                    // Saved in lowercase, like Craft
                    $this->insert(Table::USERPERMISSIONS, ['name' => strtolower($permission)]);
                    $permissionId = (int)$this->db->getLastInsertID(Table::USERPERMISSIONS);
                }
                $granted = (new Query())
                    ->select(['userId'])
                    ->from(Table::USERPERMISSIONS_USERS)
                    ->where(['permissionId' => $permissionId])
                    ->column();

                $rows = array_map(fn($userId) => [$permissionId, $userId, $now, $now, StringHelper::UUID()], array_values(array_diff($userIds, $granted)));
                foreach (array_chunk($rows, 500) as $batch) {
                    $this->batchInsert(Table::USERPERMISSIONS_USERS, ['permissionId', 'userId', 'dateCreated', 'dateUpdated', 'uid'], $batch, false);
                }
            }
        }
    }

    /**
     * The user groups, in the project config: once, where it's changed (the other environments get the change with the
     * project config)
     *
     * @param array<string, string[]> $grants
     * @param string[] $removed
     */
    private function updateGroups(array $grants, array $removed): void
    {
        $projectConfig = Craft::$app->getProjectConfig();
        $schemaVersion = $projectConfig->get(ProjectConfig::PATH_PLUGINS . '.translations-admin.schemaVersion', true);
        if ($schemaVersion === null || version_compare($schemaVersion, '4.4.0', '>=')) {
            return;
        }

        $removed = array_map('strtolower', $removed);
        foreach ((array)($projectConfig->get(ProjectConfig::PATH_USER_GROUPS) ?? []) as $uid => $group) {
            $permissions = is_array($group['permissions'] ?? null) ? $group['permissions'] : [];
            $updated = $permissions;
            foreach ($grants as $given => $granted) {
                $current = array_map('strtolower', $updated);
                if (in_array(strtolower($given), $current, true)) {
                    foreach ($granted as $permission) {
                        if (!in_array(strtolower($permission), $current, true)) {
                            $updated[] = strtolower($permission);
                        }
                    }
                }
            }
            $updated = array_values(array_filter($updated, fn(string $permission) => !in_array(strtolower($permission), $removed, true)));
            if ($updated === $permissions) {
                continue;
            }
            sort($updated);

            $projectConfig->set(
                ProjectConfig::PATH_USER_GROUPS . ".$uid.permissions",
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
        if ($ids === []) {
            return;
        }
        $this->delete(Table::USERPERMISSIONS_USERS, ['permissionId' => $ids]);
        $this->delete(Table::USERPERMISSIONS_USERGROUPS, ['permissionId' => $ids]);
        $this->delete(Table::USERPERMISSIONS, ['id' => $ids]);
    }

    /**
     * @return int[]
     */
    private function permissionIds(string $permission): array
    {
        return array_map('intval', (new Query())
            ->select(['id'])
            ->from(Table::USERPERMISSIONS)
            ->where(['name' => strtolower($permission)])
            ->column());
    }
}
