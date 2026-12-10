<?php

namespace mutation\translate\tests\unit;

use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\elements\User;
use craft\models\UserGroup;
use mutation\translate\migrations\m261210_000000_update_permissions;

/**
 * The update of the permissions of the previous versions.
 */
class PermissionsMigrationTest extends TestCase
{
    public function testThePermissionsOfTheUsersAndGroupsAreUpdated(): void
    {
        $editor = $this->user('editor', ['accesscp', 'accessplugin-translations-admin', 'translationsutilities', 'changetranslationssettings', 'savetranslations']);
        $other = $this->user('other', ['accesscp', 'translationsutilities']);

        $group = new UserGroup(['name' => 'Translators', 'handle' => 'translators']);
        $this->assertTrue(Craft::$app->getUserGroups()->saveGroup($group));
        // As saved by the previous versions: Craft doesn't save the permissions that aren't registered anymore
        Craft::$app->getProjectConfig()->set("users.groups.{$group->uid}.permissions", ['accesscp', 'accessplugin-translations-admin', 'changetranslationssettings', 'translationsutilities']);

        // Like an update from the previous versions, whose YAML files the migration reads
        $projectConfig = Craft::$app->getProjectConfig();
        $projectConfig->set('plugins.translations-admin.schemaVersion', '1.3.0');
        $projectConfig->saveModifiedConfigData();
        $projectConfig->writeYamlFiles(true);
        // Not in Craft 5.6, which reads the YAML files again anyway
        if (method_exists($projectConfig, 'forgetLoadedConfig')) {
            $projectConfig->forgetLoadedConfig();
        }

        $this->assertNotFalse((new m261210_000000_update_permissions())->up());

        $expected = [
            'accesscp',
            'accessplugin-translations-admin',
            'parsetranslationstemplates',
            'savetranslations',
            'translatelanguage:en-us',
            'translatelanguage:fr-ca',
            'translationscategory:other',
            'translationscategory:site',
            'translationsphpfiles',
        ];
        $this->assertSame($expected, $this->userPermissions($editor));
        // Without the plugin access: only the utilities are replaced
        $this->assertSame(['accesscp', 'parsetranslationstemplates', 'translationsphpfiles'], $this->userPermissions($other));

        $groupPermissions = $projectConfig->get("users.groups.{$group->uid}.permissions");
        $this->assertSame(array_values(array_diff($expected, ['savetranslations'])), $groupPermissions);

        // The removed permissions don't exist anymore
        $this->assertSame([], (new Query())->from(Table::USERPERMISSIONS)->where(['name' => ['translationsutilities', 'changetranslationssettings']])->column());
    }

    private function user(string $username, array $permissions): User
    {
        $user = new User(['username' => $username, 'email' => "{$username}@example.com"]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($user, false));
        // As saved by the previous versions: Craft doesn't save the permissions that aren't registered anymore
        $db = Craft::$app->getDb();
        foreach ($permissions as $permission) {
            $id = (new Query())->select(['id'])->from(Table::USERPERMISSIONS)->where(['name' => $permission])->scalar();
            if ($id === false) {
                $db->createCommand()->insert(Table::USERPERMISSIONS, ['name' => $permission])->execute();
                $id = $db->getLastInsertID(Table::USERPERMISSIONS);
            }
            $db->createCommand()->insert(Table::USERPERMISSIONS_USERS, ['permissionId' => $id, 'userId' => $user->id])->execute();
        }

        return $user;
    }

    /**
     * The permissions given to a user directly, sorted
     */
    private function userPermissions(User $user): array
    {
        $names = (new Query())
            ->select(['p.name'])
            ->from(['p' => Table::USERPERMISSIONS])
            ->innerJoin(['pu' => Table::USERPERMISSIONS_USERS], '[[pu.permissionId]] = [[p.id]]')
            ->where(['pu.userId' => $user->id])
            ->column();
        sort($names);

        return $names;
    }
}
