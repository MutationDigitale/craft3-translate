<?php

namespace mutation\translate\tests\unit;

use Craft;
use craft\db\Query;
use mutation\translate\models\SourceMessage;
use mutation\translate\resolvers\StaticMessageResolver;
use yii\base\Event;
use yii\db\ActiveRecord;
use yii\db\Exception as DbException;
use yii\db\IntegrityException;

class SourceMessageServiceTest extends TestCase
{
    public function testLookupsAreExactMatches(): void
    {
        $service = $this->plugin()->sourceMessage;
        foreach (['Hello', 'hello', 'Café', 'Cafe', 'Pad', 'Pad ', '123'] as $message) {
            $this->assertNotNull($service->createSourceMessage('site', $message), $message);
        }

        $ids = [];
        foreach (['Hello', 'hello', 'Café', 'Cafe', 'Pad', 'Pad ', '123'] as $message) {
            $ids[$message] = $service->getSourceMessageId('site', $message);
            $this->assertNotNull($ids[$message], $message);
        }
        $this->assertCount(7, array_unique($ids), 'Case, accent and trailing space variants are different messages');
        $this->assertNull($service->getSourceMessageId('site', 'Unknown'));
        $this->assertNull($service->getSourceMessageId('other', 'Hello'));

        $byHash = $service->getSourceMessageIdsByCategory('site');
        $this->assertSame($ids['123'], $byHash[SourceMessage::hash('123')]);
        $this->assertCount(7, $byHash);
    }

    public function testLookupsCompareTheExactCategory(): void
    {
        // MySQL and MariaDB compare the categories case insensitively and without the trailing spaces
        $service = $this->plugin()->sourceMessage;
        $id = $service->createSourceMessage('site', 'Category')->id;
        $otherId = $this->insertRaw('Site', 'Category');

        $this->assertSame($id, $service->getSourceMessageId('site', 'Category'));
        $this->assertSame($otherId, $service->getSourceMessageId('Site', 'Category'));
        $this->assertNull($service->getSourceMessageId('site ', 'Category'));
    }

    public function testCreateSourceMessage(): void
    {
        $service = $this->plugin()->sourceMessage;

        $sourceMessage = $service->createSourceMessage('site', 'Emoji 🎉', ['fr-CA' => 'Émoji 🎉', 'xx-XX' => 'Unknown language']);
        $this->assertNotNull($sourceMessage);
        $this->assertNull($this->storedTranslation('Emoji 🎉', 'en-US'), 'Every site language gets a row');
        $this->assertSame('Émoji 🎉', $this->storedTranslation('Emoji 🎉', 'fr-CA'));
        $this->assertFalse($this->storedTranslation('Emoji 🎉', 'xx-XX'), 'Unknown languages are ignored');

        $this->assertNull($service->createSourceMessage('site', 'Emoji 🎉'), 'Duplicates are rejected');
        $this->assertNotNull($service->createSourceMessage('other', 'Emoji 🎉'), 'The same message is allowed in another category');
        $this->assertNull($service->createSourceMessage('site', ''), 'Empty messages are rejected');
        $this->assertCount(1, $this->sourceMessageIds('Emoji 🎉'));

        $sourceMessage = $service->createSourceMessage('site', 'Blank', ['fr-CA' => '   ', 'en-US' => '0']);
        $this->assertNull($this->storedTranslation('Blank', 'fr-CA'), 'Blank translations are stored as null');
        $this->assertSame('0', $this->storedTranslation('Blank', 'en-US'), '"0" is a translation');
        $this->assertNotNull($sourceMessage->dateCreated);
        $this->assertSame(['en-US' => '0', 'fr-CA' => null], $this->keySorted($sourceMessage->getTranslations()));
    }

    public function testDeletingASourceMessageDeletesItsTranslations(): void
    {
        $sourceMessage = $this->plugin()->sourceMessage->createSourceMessage('site', 'Deleted', ['fr-CA' => 'Supprimé']);
        $this->assertSame('Supprimé', $sourceMessage->getTranslation('fr-CA'));

        $this->assertSame(1, SourceMessage::findOne($sourceMessage->id)->delete());
        $this->assertSame(0, (int)(new Query())->from('{{%message}}')->where(['id' => $sourceMessage->id])->count());
    }

    private function keySorted(array $values): array
    {
        ksort($values);
        return $values;
    }

    public function testCreateDuplicateInsideATransaction(): void
    {
        $service = $this->plugin()->sourceMessage;

        // E.g. an import: the messages created in the transaction are found again
        $transaction = Craft::$app->getDb()->beginTransaction();
        $this->assertNotNull($service->createSourceMessage('site', 'In transaction'));
        $this->assertNull($service->createSourceMessage('site', 'In transaction'));
        $transaction->commit();

        $this->assertCount(1, $this->sourceMessageIds('In transaction'));
    }

    public function testTheDatabaseRefusesDuplicates(): void
    {
        $this->plugin()->messages->addMessage('Unique', 'site');

        try {
            $this->insertRaw('site', 'Unique');
            $this->fail('The duplicate should have been refused');
        } catch (IntegrityException) {
        }

        // Only the exact same category and message are refused
        $this->insertRaw('other', 'Unique');
        $this->insertRaw('Site', 'Unique');
        foreach (['unique', 'Uniqué', 'Unique ', 'Unique 👋'] as $message) {
            $this->insertRaw('site', $message);
        }
        // The category and the message can't be split differently
        $this->insertRaw('a:b', 'c');
        $this->insertRaw('a', 'b:c');
        $this->insertRaw('ab', 'c');
        $this->insertRaw('a', 'bc');
        // Multibyte categories: the length is in bytes on every side
        $this->insertRaw('Catégorie 🎉', 'Unique');
        // Not refused without a category or a message (rows inserted outside the plugin)
        $this->insertRaw(null, 'Unique');
        $this->insertRaw(null, 'Unique');
        $this->insertRaw('site', null);
        $this->insertRaw('site', null);
        $this->assertSame(16, $this->countSourceMessages());

        // The hash generated by the database is the one of SourceMessage::messageHash()
        $rows = (new Query())->select(['category', 'message', 'messageHash'])->from('{{%source_message}}')->all();
        foreach ($rows as $row) {
            $expected = $row['category'] === null || $row['message'] === null ? null : SourceMessage::messageHash($row['category'], $row['message']);
            $this->assertSame($expected, $row['messageHash'], "{$row['category']} {$row['message']}");
        }
    }

    public function testAMessageAddedMeanwhileIsNotAddedAgain(): void
    {
        // Another request adds the message after it was looked up, before it's inserted
        $service = $this->plugin()->sourceMessage;
        $otherRequestId = null;
        $handler = function(Event $event) use (&$otherRequestId) {
            if ($otherRequestId === null) {
                $otherRequestId = $this->insertFromOtherRequest('site', $event->sender->message);
            }
        };
        Event::on(SourceMessage::class, ActiveRecord::EVENT_BEFORE_INSERT, $handler);

        try {
            $id = $service->getOrCreateSourceMessageId('site', 'Meanwhile', $created);
            $this->assertSame($otherRequestId, $id);
            $this->assertFalse($created);
            $this->assertSame([$otherRequestId], $this->sourceMessageIds('Meanwhile'));

            // In a transaction: it goes on after the refused insert (PostgreSQL aborts a transaction on an error)
            $otherRequestId = null;
            $transaction = Craft::$app->getDb()->beginTransaction();
            $this->assertNull($service->createSourceMessage('site', 'In transaction'));
            $this->assertNotNull($service->createSourceMessage('site', 'After the refused insert'));
            $transaction->commit();
        } finally {
            Event::off(SourceMessage::class, ActiveRecord::EVENT_BEFORE_INSERT, $handler);
        }

        $this->assertCount(1, $this->sourceMessageIds('In transaction'));
        $this->assertCount(1, $this->sourceMessageIds('After the refused insert'));
    }

    public function testLockErrorsSkipTheMessage(): void
    {
        // A deadlock or a lock wait timeout with another request adding the message: it's added by a later request
        $service = $this->plugin()->sourceMessage;
        $error = null;
        $handler = function() use (&$error) {
            throw $error;
        };
        Event::on(SourceMessage::class, ActiveRecord::EVENT_BEFORE_INSERT, $handler);

        try {
            foreach ([['40001', 1213], ['40P01', 7], ['HY000', 1205]] as $errorInfo) {
                $error = new DbException('Lock error', $errorInfo);
                $this->assertNull($service->getOrCreateSourceMessageId('site', 'Locked', $created), implode(' ', $errorInfo));
                $this->assertFalse($created);
            }

            // In a transaction, it can't go on: a deadlock rolls back the whole transaction on MySQL
            $error = new DbException('Deadlock', ['40001', 1213]);
            $transaction = Craft::$app->getDb()->beginTransaction();
            try {
                $service->createSourceMessage('site', 'Locked');
                $this->fail('The error should have been thrown');
            } catch (DbException $e) {
                $this->assertSame($error, $e);
            } finally {
                $transaction->rollBack();
            }

            // The other errors are thrown
            $error = new DbException('Other error', ['42S02', 1146]);
            try {
                $service->createSourceMessage('site', 'Locked');
                $this->fail('The error should have been thrown');
            } catch (DbException $e) {
                $this->assertSame($error, $e);
            }
        } finally {
            Event::off(SourceMessage::class, ActiveRecord::EVENT_BEFORE_INSERT, $handler);
        }

        $this->assertSame([], $this->sourceMessageIds('Locked'));
    }

    public function testGetOrCreateSourceMessageId(): void
    {
        $service = $this->plugin()->sourceMessage;

        $id = $service->getOrCreateSourceMessageId('site', 'Get or create', $created);
        $this->assertNotNull($id);
        $this->assertTrue($created);

        $this->assertSame($id, $service->getOrCreateSourceMessageId('site', 'Get or create', $created));
        $this->assertFalse($created);
    }

    public function testSourceMessagesArrayForTheControlPanel(): void
    {
        $this->plugin()->messages->addMessage('Translated', 'site', ['fr-CA' => 'Traduit']);
        $this->insertRaw('site', 'Without translation rows');
        $this->insertRaw('site', 'Old language only', ['de' => 'Alt']);
        $this->plugin()->messages->addMessage('Other category', 'other');

        $messages = array_column($this->plugin()->sourceMessage->getSourceMessagesArrayByCategory('site'), null, 'message');

        $this->assertSame(['Old language only', 'Translated', 'Without translation rows'], $this->sorted(array_keys($messages)));
        $this->assertSame(['en-US' => null, 'fr-CA' => 'Traduit'], $messages['Translated']['languages']);
        $this->assertSame(['en-US' => '', 'fr-CA' => ''], $messages['Without translation rows']['languages']);
        $this->assertSame(['en-US' => '', 'fr-CA' => ''], $messages['Old language only']['languages'], 'Languages without a site are not listed');
        $this->assertIsInt($messages['Translated']['id']);
    }

    public function testTheDateUpdatedIsTheLastChangeOfTheMessageOrOfOneOfItsTranslations(): void
    {
        $this->insertRaw('site', 'Without translation rows', [], '2021-01-01 00:00:00');
        $changed = $this->insertRaw('site', 'Changed translation', ['fr-CA' => 'Avant', 'en-US' => null], '2020-01-01 00:00:00');
        Craft::$app->getDb()->createCommand()
            ->update('{{%message}}', ['dateUpdated' => '2024-05-06 07:08:09'], ['id' => $changed, 'language' => 'fr-CA'])
            ->execute();
        // A language without a site still changed the message
        $otherLanguage = $this->insertRaw('site', 'Changed in another language', ['de' => 'Neu'], '2020-01-01 00:00:00');
        Craft::$app->getDb()->createCommand()
            ->update('{{%message}}', ['dateUpdated' => '2023-02-03 04:05:06'], ['id' => $otherLanguage])
            ->execute();

        $messages = array_column($this->plugin()->sourceMessage->getSourceMessagesArrayByCategory('site'), null, 'message');

        $this->assertSame(['id', 'dateCreated', 'dateUpdated', 'message', 'languages'], array_keys($messages['Changed translation']));
        $this->assertSame('2021-01-01 00:00:00', $messages['Without translation rows']['dateCreated']);
        $this->assertSame('2021-01-01 00:00:00', $messages['Without translation rows']['dateUpdated']);
        $this->assertSame('2020-01-01 00:00:00', $messages['Changed translation']['dateCreated']);
        $this->assertSame('2024-05-06 07:08:09', $messages['Changed translation']['dateUpdated']);
        $this->assertSame('2023-02-03 04:05:06', $messages['Changed in another language']['dateUpdated']);
    }

    public function testAllSourceMessagesForThePhpFiles(): void
    {
        $this->plugin()->messages->addMessage('Translated', 'site', ['fr-CA' => 'Traduit']);
        $this->insertRaw('site', 'Without translation rows');

        $all = $this->plugin()->sourceMessage->getAllSourceMessages();

        $this->assertSame('Traduit', $all['fr-CA']['site']['Translated']);
        $this->assertSame('', $all['en-US']['site']['Translated']);
        $this->assertSame('', $all['fr-CA']['site']['Without translation rows']);
    }

    public function testGraphqlReturnsTheTranslationRows(): void
    {
        $this->staticMessagesSchema();
        $this->plugin()->messages->addMessage('Translated', 'site', ['fr-CA' => 'Traduit']);
        $this->plugin()->messages->addMessage('Other category', 'other', ['fr-CA' => 'Autre']);
        $this->insertRaw('site', 'Without translation rows');

        $rows = StaticMessageResolver::resolve(null, ['language' => ['fr-CA', 'en-US'], 'category' => ['site']]);
        $messages = [];
        foreach ($rows as $row) {
            $messages[$row['language']][$row['key']] = $row['message'];
        }

        // Like the previous versions: the existing translation rows, null when they're empty
        ksort($messages);
        $this->assertSame(['en-US' => ['Translated' => null], 'fr-CA' => ['Translated' => 'Traduit']], $messages);
    }

    public function testGraphqlDefaultArguments(): void
    {
        $this->staticMessagesSchema();
        $this->plugin()->messages->addMessage('Translated', 'site', ['fr-CA' => 'Traduit', 'en-US' => 'English']);
        $this->plugin()->messages->addMessage('Other category', 'other', ['en-US' => 'Other']);
        $language = Craft::$app->language;
        Craft::$app->language = 'fr-CA';

        try {
            $rows = StaticMessageResolver::resolve(null, []);
        } finally {
            Craft::$app->language = $language;
        }

        // The site category, in the language of the site: not the one of the user of the control panel (e.g. in GraphiQL),
        // whose results would be cached for the site
        $this->assertSame([['Translated', 'English', 'en-US', 'site']], array_map(fn($row) => [$row['key'], $row['message'], $row['language'], $row['category']], $rows));
    }

    public function testGraphqlQuery(): void
    {
        $this->plugin()->messages->addMessage('Translated', 'site', ['fr-CA' => 'Traduit']);

        $gql = Craft::$app->getGql();
        $result = $gql->executeQuery($this->staticMessagesSchema(), '{ staticMessages(language: ["fr-CA"], category: ["site"]) { key message language category } }');

        $this->assertArrayNotHasKey('errors', $result, json_encode($result));
        $this->assertSame([['key' => 'Translated', 'message' => 'Traduit', 'language' => 'fr-CA', 'category' => 'site']], $result['data']['staticMessages']);
    }

    private function sorted(array $values): array
    {
        sort($values);
        return $values;
    }
}
