<?php

namespace mutation\translate\tests\unit;

use Craft;
use mutation\translate\migrations\Install;
use mutation\translate\Translate;
use ReflectionClass;

/**
 * Uninstalling the plugin and installing it again.
 */
class InstallTest extends TestCase
{
    /**
     * Craft reads the schema version of composer.json, not the plugin's: a different one is never saved, so Craft
     * wouldn't know the migrations ran (e.g. the permission migrations of 4.4.0 and 5.0.0 check it)
     */
    public function testComposerHasTheSchemaVersionOfThePlugin(): void
    {
        $composer = json_decode(file_get_contents(dirname(__DIR__, 2) . '/composer.json'), true);

        $this->assertSame((new ReflectionClass(Translate::class))->getProperty('schemaVersion')->getDefaultValue(), $composer['extra']['schemaVersion']);
        $this->assertSame($composer['extra']['schemaVersion'], $this->plugin()->schemaVersion);
    }

    public function testUninstallAndInstallAgain(): void
    {
        $this->plugin()->messages->addMessage('Hello', 'site', ['fr-CA' => 'Bonjour']);
        $db = Craft::$app->getDb();

        $this->assertNotFalse((new Install())->down());
        $this->assertNull($db->getTableSchema('{{%source_message}}', true));
        $this->assertNull($db->getTableSchema('{{%message}}', true));

        $this->assertNotFalse((new Install())->up());
        $this->assertNotNull($db->getTableSchema('{{%source_message}}', true));
        $this->assertNotNull($this->plugin()->messages->addMessage('Hello', 'site', ['fr-CA' => 'Bonjour']));
        $this->assertNull($this->plugin()->messages->addMessage('Hello', 'site'), 'Duplicates are prevented');
        $this->assertSame('Bonjour', Craft::t('site', 'Hello', [], 'fr-CA'));
    }

    public function testAnInstallNextToTheTablesOfAnotherInstallWithAnotherPrefix(): void
    {
        $db = Craft::$app->getDb();
        $prefix = $db->tablePrefix;
        // E.g. another Craft install in the same database: the names of the foreign keys are unique in the database (MySQL)
        // or in the schema (PostgreSQL, also the indexes)
        $db->tablePrefix = 'other_';
        $db->getSchema()->refresh();

        try {
            $this->assertNotFalse((new Install())->up());
            $this->assertNotNull($db->getTableSchema('{{%source_message}}', true));
            $this->assertNotFalse((new Install())->down());
            $this->assertNull($db->getTableSchema('{{%message}}', true));
        } finally {
            if ($db->getTableSchema('{{%message}}', true) !== null) {
                $db->createCommand()->dropTable('{{%message}}')->execute();
            }
            if ($db->getTableSchema('{{%source_message}}', true) !== null) {
                $db->createCommand()->dropTable('{{%source_message}}')->execute();
            }
            $db->tablePrefix = $prefix;
            $db->getSchema()->refresh();
        }
    }
}
