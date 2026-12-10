<?php

namespace mutation\translate\tests\unit;

use Craft;
use craft\db\Query;
use mutation\translate\models\SourceMessage;
use mutation\translate\services\MessagesService;
use mutation\translate\services\SourceMessageService;
use Throwable;
use yii\base\Event;

class MessagesServiceTest extends TestCase
{
    public function testAddMessage(): void
    {
        $messages = $this->plugin()->messages;

        $this->assertNotNull($messages->addMessage('Added', 'site', ['fr-CA' => 'Ajouté']));
        $this->assertNull($this->storedTranslation('Added', 'en-US'));
        $this->assertSame('Ajouté', $this->storedTranslation('Added', 'fr-CA'));

        $this->assertNull($messages->addMessage('Added', 'site'), 'A message already in the category is not added again');
        $this->assertNull($messages->addMessage('', 'site'));
        $this->assertCount(1, $this->sourceMessageIds('Added'));
    }

    public function testSaveMessages(): void
    {
        $messages = $this->plugin()->messages;
        $id = $messages->addMessage('Saved', 'site')->id;

        $this->assertTrue($messages->saveTranslations(['fr-CA' => [$id => 'Enregistré'], 'en-US' => [$id => '   ']]));
        $this->assertSame('Enregistré', $this->storedTranslation('Saved', 'fr-CA'));
        $this->assertNull($this->storedTranslation('Saved', 'en-US'), 'Blank translations are saved as null');

        $this->assertTrue($messages->saveTranslations(['fr-CA' => [$id => '  Espaces  ']]));
        $this->assertSame('  Espaces  ', $this->storedTranslation('Saved', 'fr-CA'), 'Spaces around a translation are kept');

        $this->assertFalse($messages->saveTranslations(['xx-XX' => [$id => 'Unknown language']]));
        $this->assertFalse($messages->saveTranslations(['fr-CA' => [999999 => 'Unknown message']]));

        $this->assertFalse($messages->saveTranslations(['fr-CA' => [$id => 'Partiel', 999999 => 'Unknown message']]));
        $this->assertSame('Partiel', $this->storedTranslation('Saved', 'fr-CA'), 'The translations of existing messages are still saved');
        $this->assertFalse($messages->saveTranslations(['fr-CA' => ['abc' => 'Not an ID', $id => 'Valide']]));
        $this->assertSame('Valide', $this->storedTranslation('Saved', 'fr-CA'));
        $this->assertSame(1, $this->countSourceMessages(), 'Nothing is created for unknown IDs');

        $withoutRows = $this->insertRaw('site', 'Without rows');
        $this->assertTrue($messages->saveTranslations(['fr-CA' => [$withoutRows => 'Ajouté']]));
        $this->assertSame('Ajouté', $this->storedTranslation('Without rows', 'fr-CA'), 'A missing translation row is created');
        $this->assertFalse($this->storedTranslation('Without rows', 'en-US'), 'Only the saved languages get a row');
    }

    public function testImportOverwrites(): void
    {
        $messages = $this->plugin()->messages;
        $messages->addMessage('Existing', 'site', ['en-US' => 'Existing EN', 'fr-CA' => 'Existant']);
        $messages->addMessage('Untouched', 'site', ['fr-CA' => 'Intact']);

        $result = $messages->importMessages('site', [
            ['message' => 'Existing', 'languages' => ['en-US' => '', 'fr-CA' => 'Modifié', 'xx-XX' => 'Ignored']],
            ['message' => 'New', 'languages' => ['en-US' => 'New EN', 'fr-CA' => '']],
            ['message' => '', 'languages' => ['fr-CA' => 'No key']],
            ['message' => '   ', 'languages' => ['fr-CA' => 'Blank key']],
            ['message' => '007', 'languages' => ['fr-CA' => 'Zéro zéro sept']],
        ]);

        $this->assertSame(['created' => 2, 'added' => 2, 'updated' => 2], $result);
        $this->assertNull($this->storedTranslation('Existing', 'en-US'), 'An empty value clears the translation');
        $this->assertSame('Modifié', $this->storedTranslation('Existing', 'fr-CA'));
        $this->assertSame('New EN', $this->storedTranslation('New', 'en-US'));
        $this->assertSame('Zéro zéro sept', $this->storedTranslation('007', 'fr-CA'));
        $this->assertSame('Intact', $this->storedTranslation('Untouched', 'fr-CA'), 'Messages that are not imported are untouched');
        $this->assertSame(4, $this->countSourceMessages());

        $again = $messages->importMessages('site', [
            ['message' => 'Existing', 'languages' => ['en-US' => '', 'fr-CA' => 'Modifié']],
            ['message' => 'New', 'languages' => ['en-US' => 'New EN', 'fr-CA' => '']],
        ]);
        $this->assertSame(['created' => 0, 'added' => 0, 'updated' => 0], $again, 'Importing the same data again changes nothing');
    }

    public function testImportOfManyNewMessages(): void
    {
        // Inserted in batches, with a translation row for each site locale like the messages added one at a time
        $items = [];
        for ($i = 0; $i < 1200; $i++) {
            $items[] = ['message' => "Batch {$i}", 'languages' => ['fr-CA' => "Lot {$i}"]];
        }
        // Messages only differing by case, accents or spaces, and with emojis, each get their own row
        foreach (['Café', 'cafe', 'Cafe', 'Cafe ', 'Café 👋'] as $message) {
            $items[] = ['message' => $message, 'languages' => ['en-US' => "[{$message}]"]];
        }

        $result = $this->plugin()->messages->importMessages('site', $items);

        $this->assertSame(['created' => 1205, 'added' => 1205, 'updated' => 0], $result);
        $this->assertSame(1205, $this->countSourceMessages());
        $this->assertSame('Lot 1199', $this->storedTranslation('Batch 1199', 'fr-CA'));
        $this->assertNull($this->storedTranslation('Batch 1199', 'en-US'), 'A null translation row for the other languages');
        foreach (['Café', 'cafe', 'Cafe', 'Cafe ', 'Café 👋'] as $message) {
            $this->assertSame("[{$message}]", $this->storedTranslation($message, 'en-US'));
            $this->assertNull($this->storedTranslation($message, 'fr-CA'));
        }

        $row = (new Query())->from('{{%source_message}}')->where(['message' => 'Batch 0'])->one();
        $this->assertNotEmpty($row['dateCreated']);
        $this->assertNotEmpty($row['uid']);
        $ids = $this->plugin()->sourceMessage->getSourceMessageIdsByCategory('site');
        $this->assertLessThan($ids[SourceMessage::hash('Batch 1')], $ids[SourceMessage::hash('Batch 0')], 'Inserted in the order of the file');
    }

    public function testImportFillOnly(): void
    {
        $messages = $this->plugin()->messages;
        $messages->addMessage('Partial', 'site', ['en-US' => 'Kept']);

        $result = $messages->importMessages('site', [
            ['message' => 'Partial', 'languages' => ['en-US' => 'Not used', 'fr-CA' => 'Rempli']],
        ], false);

        $this->assertSame(['created' => 0, 'added' => 1, 'updated' => 0], $result);
        $this->assertSame('Kept', $this->storedTranslation('Partial', 'en-US'));
        $this->assertSame('Rempli', $this->storedTranslation('Partial', 'fr-CA'));
    }

    public function testImportWithTheSameKeyMoreThanOnce(): void
    {
        $messages = $this->plugin()->messages;

        $result = $messages->importMessages('site', [
            ['message' => 'Twice', 'languages' => ['en-US' => 'First', 'fr-CA' => 'Premier']],
            ['message' => 'Twice', 'languages' => ['fr-CA' => 'Deuxième']],
        ]);

        $this->assertSame(['created' => 1, 'added' => 2, 'updated' => 0], $result);
        $this->assertSame('First', $this->storedTranslation('Twice', 'en-US'), 'Languages only in the first row are kept');
        $this->assertSame('Deuxième', $this->storedTranslation('Twice', 'fr-CA'), 'The last row wins');
        $this->assertCount(1, $this->sourceMessageIds('Twice'));

        $again = $messages->importMessages('site', [
            ['message' => 'Twice', 'languages' => ['en-US' => 'First', 'fr-CA' => 'Premier']],
            ['message' => 'Twice', 'languages' => ['fr-CA' => 'Deuxième']],
        ]);
        $this->assertSame(['created' => 0, 'added' => 0, 'updated' => 0], $again);
    }

    public function testDeleteMessages(): void
    {
        $messages = $this->plugin()->messages;
        $deleted = $messages->addMessage('Deleted', 'site', ['fr-CA' => 'Supprimé'])->id;
        $messages->addMessage('Kept', 'site');

        $messages->deleteMessages([$deleted, 999999]);

        $this->assertSame([], $this->sourceMessageIds('Deleted'));
        $this->assertFalse($this->storedTranslation('Deleted', 'fr-CA'));
        $this->assertCount(1, $this->sourceMessageIds('Kept'));

        $messages->deleteAllMessages();
        $this->assertSame(0, $this->countSourceMessages());
    }

    public function testEvents(): void
    {
        $messages = $this->plugin()->messages;
        $fired = [];
        foreach ([MessagesService::EVENT_AFTER_ADD_MESSAGE, MessagesService::EVENT_AFTER_SAVE_MESSAGES, MessagesService::EVENT_AFTER_DELETE_MESSAGES] as $name) {
            Event::on(MessagesService::class, $name, function() use (&$fired, $name) {
                $fired[] = $name;
            });
        }
        $expect = function(array $events, callable $callback) use (&$fired) {
            $fired = [];
            $callback();
            $this->assertSame($events, $fired);
        };

        $expect(['afterAddMessage'], fn() => $messages->addMessage('Event', 'site'));
        $id = $this->sourceMessageIds('Event')[0];
        $expect(['afterSaveMessages'], fn() => $messages->saveTranslations(['fr-CA' => [$id => 'x']]));
        $expect(['afterSaveMessages'], fn() => $messages->importMessages('site', [['message' => 'Event', 'languages' => ['fr-CA' => 'y']]]));
        $expect([], fn() => $messages->importMessages('site', [['message' => 'Event', 'languages' => ['fr-CA' => 'y']]]));
        $expect(['afterDeleteMessages'], fn() => $messages->deleteMessages([$id]));
        $expect(['afterDeleteMessages'], fn() => $messages->deleteAllMessages());
    }

    public function testImportIsAllOrNothing(): void
    {
        $messages = $this->plugin()->messages;
        $messages->addMessage('Existing', 'site', ['fr-CA' => 'Avant']);
        $this->failOnValue('BOOM');

        try {
            $messages->importMessages('site', [
                ['message' => 'Existing', 'languages' => ['fr-CA' => 'Après']],
                ['message' => 'New', 'languages' => ['fr-CA' => 'Nouveau']],
                ['message' => 'Failing', 'languages' => ['fr-CA' => 'BOOM']],
            ]);
            $this->fail('The import should have failed');
        } catch (Throwable) {
        } finally {
            $this->removeFailOnValue();
        }

        $this->assertSame('Avant', $this->storedTranslation('Existing', 'fr-CA'));
        $this->assertSame([], $this->sourceMessageIds('New'), 'The messages created for the import are rolled back');
        $this->assertSame(1, $this->countSourceMessages());
    }

    public function testImportSkipsTheMessagesAddedMeanwhile(): void
    {
        // Another request adds a message after the import read the category: the database refuses the import's copy, and
        // the translations are saved on the other request's message
        $otherRequestId = null;
        $result = $this->importWhileAnotherRequestAdds(function() use (&$otherRequestId) {
            $otherRequestId = $this->insertFromOtherRequest('site', 'Meanwhile');
        }, [
            ['message' => 'First', 'languages' => ['fr-CA' => 'Premier']],
            ['message' => 'Meanwhile', 'languages' => ['fr-CA' => 'Entre-temps']],
        ]);

        $this->assertSame([$otherRequestId], $this->sourceMessageIds('Meanwhile'), 'Not added twice');
        $this->assertSame('Entre-temps', $this->storedTranslation('Meanwhile', 'fr-CA'));
        $this->assertSame('Premier', $this->storedTranslation('First', 'fr-CA'));
        $this->assertSame(['created' => 1, 'added' => 2, 'updated' => 0], $result);
    }

    public function testImportFillOnlyKeepsTheTranslationsAddedMeanwhile(): void
    {
        // E.g. with the Add button: its translations are kept when the import only fills the empty ones
        $result = $this->importWhileAnotherRequestAdds(function() {
            $this->insertFromOtherRequest('site', 'Meanwhile', ['fr-CA' => 'Déjà traduit', 'en-US' => null]);
        }, [
            ['message' => 'Meanwhile', 'languages' => ['fr-CA' => 'Importé', 'en-US' => 'Imported']],
        ], false);

        $this->assertSame('Déjà traduit', $this->storedTranslation('Meanwhile', 'fr-CA'));
        $this->assertSame('Imported', $this->storedTranslation('Meanwhile', 'en-US'));
        $this->assertSame(['created' => 0, 'added' => 1, 'updated' => 0], $result);
    }

    public function testImportFillOnlyKeepsTheTranslationsSavedAfterItReadThem(): void
    {
        $id = $this->insertFromOtherRequest('site', 'Saved meanwhile', ['fr-CA' => null, 'en-US' => null]);

        // E.g. saved in the control panel during a long import
        $result = $this->importWhileAnotherRequestAdds(function() use ($id) {
            $db = Craft::$app->getDb();
            $otherRequest = new \yii\db\Connection(['dsn' => $db->dsn, 'username' => $db->username, 'password' => $db->password, 'tablePrefix' => $db->tablePrefix, 'charset' => $db->charset]);
            try {
                $otherRequest->createCommand()->update('{{%message}}', ['translation' => 'Enregistré'], ['id' => $id, 'language' => 'fr-CA'])->execute();
            } finally {
                $otherRequest->close();
            }
        }, [
            ['message' => 'Saved meanwhile', 'languages' => ['fr-CA' => 'Importé', 'en-US' => 'Imported']],
        ], false);

        $this->assertSame('Enregistré', $this->storedTranslation('Saved meanwhile', 'fr-CA'));
        $this->assertSame('Imported', $this->storedTranslation('Saved meanwhile', 'en-US'));
        $this->assertSame(['created' => 0, 'added' => 1, 'updated' => 0], $result);
    }

    public function testDeprecatedSaveMessages(): void
    {
        $messages = $this->plugin()->messages;
        $id = $messages->addMessage('Deprecated', 'site')->id;
        $deprecator = Craft::$app->getDeprecator();
        $key = MessagesService::class . '::saveMessages';

        // Still works like the previous versions, with a deprecation warning
        $this->assertSame([], $messages->saveMessages(['fr-CA' => [$id => 'Déprécié']]), 'An array, like the previous versions');
        $this->assertSame('Déprécié', $this->storedTranslation('Deprecated', 'fr-CA'));
        $this->assertContains($key, array_map(fn($log) => $log->key, $deprecator->getRequestLogs()));
    }

    public function testSaveIsAllOrNothing(): void
    {
        $messages = $this->plugin()->messages;
        $first = $messages->addMessage('First', 'site', ['fr-CA' => 'Avant'])->id;
        $second = $messages->addMessage('Second', 'site')->id;
        $this->failOnValue('BOOM');

        try {
            $messages->saveTranslations(['fr-CA' => [$first => 'Après', $second => 'BOOM']]);
            $this->fail('The save should have failed');
        } catch (Throwable) {
        } finally {
            $this->removeFailOnValue();
        }

        $this->assertSame('Avant', $this->storedTranslation('First', 'fr-CA'));
    }

    /**
     * Adds a database trigger making the inserts and updates of a translation fail.
     */
    /**
     * Imports messages while another request adds messages, right after the import read the category.
     */
    private function importWhileAnotherRequestAdds(callable $otherRequest, array $messages, bool $overwrite = true): array
    {
        $sourceMessageService = new class() extends SourceMessageService {
            public $onRead;

            public function getTranslationsByCategory(string $category): array
            {
                $translations = parent::getTranslationsByCategory($category);
                ($this->onRead)();
                return $translations;
            }
        };
        $sourceMessageService->onRead = $otherRequest;
        $originalService = $this->plugin()->get('sourceMessage');
        $this->plugin()->set('sourceMessage', $sourceMessageService);

        try {
            return $this->plugin()->messages->importMessages('site', $messages, $overwrite);
        } finally {
            $this->plugin()->set('sourceMessage', $originalService);
        }
    }

    private function failOnValue(string $value): void
    {
        $db = Craft::$app->getDb();
        $table = $db->getSchema()->getRawTableName('{{%message}}');
        $this->removeFailOnValue();

        try {
            if ($db->getIsPgsql()) {
                $db->createCommand("CREATE OR REPLACE FUNCTION translations_fail() RETURNS trigger AS \$\$ BEGIN IF NEW.translation = '{$value}' THEN RAISE EXCEPTION 'fail'; END IF; RETURN NEW; END; \$\$ LANGUAGE plpgsql")->execute();
                $db->createCommand("CREATE TRIGGER translations_fail BEFORE INSERT OR UPDATE ON {$table} FOR EACH ROW EXECUTE FUNCTION translations_fail()")->execute();
            } else {
                foreach (['INSERT', 'UPDATE'] as $event) {
                    $db->createCommand("CREATE TRIGGER translations_fail_{$event} BEFORE {$event} ON {$table} FOR EACH ROW BEGIN IF NEW.translation = '{$value}' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fail'; END IF; END")->execute();
                }
            }
        } catch (Throwable $e) {
            $this->markTestSkipped("The database user can't create triggers: {$e->getMessage()}");
        }
    }

    private function removeFailOnValue(): void
    {
        $db = Craft::$app->getDb();
        $table = $db->getSchema()->getRawTableName('{{%message}}');
        if ($db->getIsPgsql()) {
            $db->createCommand("DROP TRIGGER IF EXISTS translations_fail ON {$table}")->execute();
        } else {
            $db->createCommand('DROP TRIGGER IF EXISTS translations_fail_INSERT')->execute();
            $db->createCommand('DROP TRIGGER IF EXISTS translations_fail_UPDATE')->execute();
        }
    }
}
