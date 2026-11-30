<?php

namespace mutation\translate\tests\unit;

use Craft;
use craft\db\Query;
use craft\helpers\Db;
use mutation\translate\helpers\DbHelper;
use mutation\translate\migrations\m261029_000000_convert_tables_to_utf8mb4;
use mutation\translate\migrations\m261130_000000_add_message_hash;
use mutation\translate\models\SourceMessage;
use yii\db\IntegrityException;

/**
 * Upgrades from the schema without the unique hash, where the same message could be added more than once to a category.
 */
class MessageHashMigrationTest extends TestCase
{
    protected function _before(): void
    {
        parent::_before();

        $this->assertTrue($this->runMigration('down')[0]);
        $this->assertFalse(Craft::$app->getDb()->columnExists('{{%source_message}}', 'messageHash'));
    }

    protected function _after(): void
    {
        // Leave the tables as installed for the other tests
        Craft::$app->getDb()->createCommand()->delete('{{%source_message}}')->execute();
        $this->runMigration('up');

        parent::_after();
    }

    public function testDuplicatesAreMerged(): void
    {
        $oldest = $this->insertRaw('site', 'Dup', ['fr-CA' => 'Ancien', 'en-US' => null], '2020-01-01 00:00:00');
        $recent = $this->insertRaw('site', 'Dup', ['fr-CA' => 'Récent', 'en-US' => 'Recent EN'], '2021-01-01 00:00:00');
        // The most recent row, but empty translations never replace filled ones
        $empty = $this->insertRaw('site', 'Dup', ['fr-CA' => '  ', 'de' => 'Alt'], '2022-01-01 00:00:00');
        $single = $this->insertRaw('site', 'Single', ['fr-CA' => 'Seul']);
        // Not the same message
        $case = $this->insertRaw('site', 'dup', ['fr-CA' => 'minuscule']);
        $categoryCase = $this->insertRaw('Site', 'Dup', ['fr-CA' => 'Autre catégorie']);
        $otherCategory = $this->insertRaw('other', 'Dup');
        $spaces = $this->insertRaw('site', 'Dup ');
        // Rows without a category are left as they are
        $withoutCategory = [$this->insertRaw(null, 'Dup'), $this->insertRaw(null, 'Dup')];

        Craft::$app->getGql()->setCachedResult('translations', ['data' => 'translations']);

        [$success, $output] = $this->runMigration('up');

        $this->assertTrue($success, $output);
        $this->assertNull(Craft::$app->getGql()->getCachedResult('translations'), 'The cached translations are cleared');
        $this->assertSame([$oldest], $this->sourceMessageIds('Dup'), 'Merged into the oldest one');
        $this->assertSame('Récent', $this->storedTranslation('Dup', 'fr-CA'), 'The most recent translation that is not empty');
        $this->assertSame('Recent EN', $this->storedTranslation('Dup', 'en-US'));
        $this->assertSame('Alt', $this->storedTranslation('Dup', 'de'), 'The translations of the other languages are kept');
        $this->assertSame(0, (int)(new Query())->from('{{%message}}')->where(['id' => [$recent, $empty]])->count());
        $this->assertStringContainsString('merged 2 duplicate source message(s), 1 different translation(s) were dropped', $output);
        $this->assertStringContainsString('dropped the fr-CA translation "Ancien"', $output, 'The dropped translations are listed');

        $this->assertSame([$single], $this->sourceMessageIds('Single'));
        $this->assertSame([$case], $this->sourceMessageIds('dup'));
        $this->assertSame([$categoryCase], $this->sourceMessageIds('Dup', 'Site'));
        $this->assertSame('Autre catégorie', $this->storedTranslation('Dup', 'fr-CA', 'Site'));
        $this->assertSame([$otherCategory], $this->sourceMessageIds('Dup', 'other'));
        $this->assertSame([$spaces], $this->sourceMessageIds('Dup '));
        $this->assertSame(2, $this->countSourceMessages(['id' => $withoutCategory]));

        // The duplicates are refused from now on
        $this->assertNotNull(Db::findIndex('{{%source_message}}', ['messageHash'], true));
        try {
            $this->insertRaw('site', 'Dup');
            $this->fail('The duplicate should have been refused');
        } catch (IntegrityException) {
        }
        $this->assertNull($this->plugin()->messages->addMessage('Dup', 'site'));
        $this->assertNotNull($this->plugin()->messages->addMessage('New', 'site'));

        foreach ((new Query())->select(['category', 'message', 'messageHash'])->from('{{%source_message}}')->where(['not', ['category' => null]])->all() as $row) {
            $this->assertSame(SourceMessage::messageHash($row['category'], $row['message']), $row['messageHash'], $row['message']);
        }

        // Running it again changes nothing
        $this->assertTrue($this->runMigration('up')[0]);
        $this->assertSame([$oldest], $this->sourceMessageIds('Dup'));
    }

    public function testWithoutDuplicates(): void
    {
        $id = $this->insertRaw('site', 'Hello', ['fr-CA' => 'Bonjour']);

        Craft::$app->getGql()->setCachedResult('translations', ['data' => 'translations']);

        [$success, $output] = $this->runMigration('up');

        $this->assertTrue($success, $output);
        $this->assertStringNotContainsString('merged', $output);
        $this->assertNotNull(Craft::$app->getGql()->getCachedResult('translations'), 'Nothing changed');
        $this->assertSame([$id], $this->sourceMessageIds('Hello'));
        $this->assertSame('Bonjour', Craft::t('site', 'Hello', [], 'fr-CA'));
    }

    public function testUpgradeFrom423(): void
    {
        // Like the tables created by 4.2.3: utf8 (utf8mb3) on MySQL and MariaDB, possibly with an old row format
        $db = Craft::$app->getDb();
        if ($this->isMysql()) {
            foreach (['source_message', 'message'] as $table) {
                $rawTable = $db->getSchema()->getRawTableName("{{%{$table}}}");
                $db->createCommand("ALTER TABLE `{$rawTable}` ROW_FORMAT=COMPACT, CONVERT TO CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci")->execute();
            }
        }
        // 65535 bytes, the maximum of a utf8mb3 TEXT column
        $long = str_repeat('€', 21845);
        $oldest = $this->insertRaw('site', $long, ['fr-CA' => 'Long ancien'], '2020-01-01 00:00:00');
        $this->insertRaw('site', $long, ['fr-CA' => 'Long récent'], '2021-01-01 00:00:00');
        $accents = $this->insertRaw('site', 'Accents éàü', ['fr-CA' => 'Traduction éàü']);
        $this->insertRaw('site', 'Accents éàü');

        $this->assertTrue($this->runMigration('up', new m261029_000000_convert_tables_to_utf8mb4())[0]);
        [$success, $output] = $this->runMigration('up');

        $this->assertTrue($success, $output);
        $this->assertSame([$oldest], $this->sourceMessageIds($long));
        $this->assertSame('Long récent', $this->storedTranslation($long, 'fr-CA'));
        $this->assertSame([$accents], $this->sourceMessageIds('Accents éàü'));
        $this->assertSame('Traduction éàü', $this->storedTranslation('Accents éàü', 'fr-CA'));
        $this->assertNotNull($this->plugin()->messages->addMessage('Emoji 🎉', 'site'));
        $this->assertNull($this->plugin()->messages->addMessage('Emoji 🎉', 'site'));
        $this->assertNull($this->plugin()->messages->addMessage($long, 'site'));
    }

    public function testAPartlyAppliedMigrationIsCompleted(): void
    {
        // On MySQL and MariaDB, the column is committed before the index is created: if a duplicate was added meanwhile, the
        // index fails, and the migration is run again
        $this->addColumnWithoutIndex();
        $this->insertRaw('site', 'Added meanwhile', ['fr-CA' => 'Premier']);
        $this->insertRaw('site', 'Added meanwhile', ['fr-CA' => 'Second']);

        [$success, $output] = $this->runMigration('up');

        $this->assertTrue($success, $output);
        $this->assertCount(1, $this->sourceMessageIds('Added meanwhile'));
        $this->assertNotNull(Db::findIndex('{{%source_message}}', ['messageHash'], true));
    }

    public function testThePluginWorksBeforeTheMigration(): void
    {
        // Craft keeps serving the site while a plugin's migration is pending
        $messages = $this->plugin()->messages;
        $sourceMessageService = $this->plugin()->sourceMessage;

        $id = $messages->addMessage('Before', 'site', ['fr-CA' => 'Avant'])->id;
        $this->assertNull($messages->addMessage('Before', 'site'));
        $this->assertSame($id, $sourceMessageService->getOrCreateSourceMessageId('site', 'Before', $created));
        $this->assertNotNull($sourceMessageService->getOrCreateSourceMessageId('site', 'Created before', $created));
        $this->assertTrue($created);
        $this->assertSame(
            ['created' => 1, 'added' => 1, 'updated' => 1],
            $messages->importMessages('site', [
                ['message' => 'Before', 'languages' => ['fr-CA' => 'Importé']],
                ['message' => 'Imported before', 'languages' => ['fr-CA' => 'Nouveau']],
            ])
        );
        $this->assertTrue($messages->saveTranslations(['fr-CA' => [$id => 'Enregistré']]));
        $this->assertSame('Enregistré', Craft::t('site', 'Before', [], 'fr-CA'));

        $settings = $this->plugin()->getSettings();
        $settings->addMissingTranslations = true;
        $settings->addMissingSiteRequestOnly = false;
        $this->translateInTemplate('Missing before', 'fr-CA');
        $this->assertCount(1, $this->sourceMessageIds('Missing before'));

        $messages->deleteMessages([$id]);
        $this->assertSame([], $this->sourceMessageIds('Before'));
    }

    private function addColumnWithoutIndex(): void
    {
        $db = Craft::$app->getDb();
        $db->createCommand()->addColumn('{{%source_message}}', 'messageHash', DbHelper::messageHashColumnType($db))->execute();
        $db->getSchema()->refresh();
    }

    /**
     * @return array{bool, string} Whether it succeeded, and its output
     */
    private function runMigration(string $direction, ?object $migration = null): array
    {
        $migration ??= new m261130_000000_add_message_hash();
        ob_start();
        try {
            $success = $migration->$direction() !== false;
        } finally {
            $output = ob_get_clean();
        }

        // The table schema changed
        Craft::$app->getDb()->getSchema()->refresh();

        return [$success, $output];
    }
}
