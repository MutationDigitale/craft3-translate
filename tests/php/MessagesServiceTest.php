<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use mutation\translate\events\MessageAdded;
use mutation\translate\events\MessagesDeleted;
use mutation\translate\events\MessagesSaved;
use mutation\translate\helpers\DbHelper;
use mutation\translate\models\Message;
use mutation\translate\models\Settings;
use mutation\translate\models\SourceMessage;
use mutation\translate\services\DbMessageReader;
use mutation\translate\services\MessagesService;
use mutation\translate\services\SourceMessageService;
use mutation\translate\Translate;

require_once __DIR__.'/Support/messageHelpers.php';

/**
 * Makes the queries writing this translation fail, like a database error in the middle of a save
 */
function messagesServiceFailOnTranslation(string $value): void
{
    DB::connection()->beforeExecuting(function (string $query, array $bindings) use ($value) {
        if (str_contains($query, Message::TABLE) && in_array($value, $bindings, true)) {
            throw new RuntimeException("Failed on {$value}");
        }
    });
}

/**
 * Imports messages while another request runs right after the import read the category (e.g. adds messages)
 */
function messagesServiceImportWhileAnotherRequestRuns(Closure $otherRequest, array $messages, bool $overwrite = true): array
{
    $sourceMessageService = new class extends SourceMessageService
    {
        public ?Closure $onRead = null;

        public function getTranslationsByCategory(string $category): array
        {
            $translations = parent::getTranslationsByCategory($category);
            ($this->onRead)();

            return $translations;
        }
    };
    $sourceMessageService->onRead = $otherRequest;
    $service = new MessagesService($sourceMessageService, app(DbMessageReader::class), app(Settings::class));

    return $service->importMessages('site', $messages, $overwrite);
}

it('adds a message with a translation row for each site language', function () {
    $messages = Translate::getInstance()->messages;

    $sourceMessage = $messages->addMessage('Added', 'site', ['fr-CA' => 'Ajouté']);

    expect($sourceMessage)->toBeInstanceOf(SourceMessage::class)
        ->and($sourceMessage->id)->toBe(msgSourceMessageIds('Added')[0])
        ->and(msgStoredTranslation('Added', 'en-US'))->toBeNull()
        ->and(msgStoredTranslation('Added', 'fr'))->toBeNull()
        ->and(msgStoredTranslation('Added', 'fr-CA'))->toBe('Ajouté')
        // A message already in the category isn't added again
        ->and($messages->addMessage('Added', 'site'))->toBeNull()
        ->and($messages->addMessage('', 'site'))->toBeNull()
        ->and(msgSourceMessageIds('Added'))->toHaveCount(1);
});

it('saves translations, blank ones as null, and returns whether all of them were saved', function () {
    $messages = Translate::getInstance()->messages;
    $id = addMessage('Saved');

    expect($messages->saveTranslations(['fr-CA' => [$id => 'Enregistré'], 'en-US' => [$id => "  \n\t"], 'fr' => [$id => '0']]))->toBeTrue()
        ->and(msgStoredTranslation('Saved', 'fr-CA'))->toBe('Enregistré')
        // Blank translations are saved as null, "0" is a translation
        ->and(msgStoredTranslation('Saved', 'en-US'))->toBeNull()
        ->and(msgStoredTranslation('Saved', 'fr'))->toBe('0');

    expect($messages->saveTranslations(['fr-CA' => [$id => '  Espaces  ']]))->toBeTrue()
        // The spaces around a translation are kept
        ->and(msgStoredTranslation('Saved', 'fr-CA'))->toBe('  Espaces  ');

    expect($messages->saveTranslations(['xx-XX' => [$id => 'Unknown language']]))->toBeFalse()
        ->and($messages->saveTranslations(['fr-CA' => [999999 => 'Unknown message']]))->toBeFalse()
        ->and($messages->saveTranslations(['fr-CA' => 'Not an array']))->toBeFalse()
        ->and($messages->saveTranslations(['fr-CA' => [$id => ['Not a string']]]))->toBeFalse()
        ->and(msgStoredTranslation('Saved', 'fr-CA'))->toBe('  Espaces  ');

    // The translations of the existing messages are still saved
    expect($messages->saveTranslations(['fr-CA' => [$id => 'Partiel', 999999 => 'Unknown message']]))->toBeFalse()
        ->and(msgStoredTranslation('Saved', 'fr-CA'))->toBe('Partiel')
        ->and($messages->saveTranslations(['fr-CA' => ['abc' => 'Not an ID', $id => 'Valide']]))->toBeFalse()
        ->and(msgStoredTranslation('Saved', 'fr-CA'))->toBe('Valide')
        // Nothing is created for the unknown IDs
        ->and(msgCountSourceMessages())->toBe(1)
        ->and(DB::table(Message::TABLE)->where('id', 999999)->exists())->toBeFalse();

    // A missing translation row is created, only for the saved languages
    $withoutRows = msgInsertRaw('site', 'Without rows');
    expect($messages->saveTranslations(['fr-CA' => [$withoutRows => 'Ajouté']]))->toBeTrue()
        ->and(msgStoredTranslation('Without rows', 'fr-CA'))->toBe('Ajouté')
        ->and(msgStoredTranslation('Without rows', 'en-US'))->toBeFalse();
});

it('saves translations that the database message source reads at once', function () {
    $id = addMessage('Home', ['fr' => 'Accueil']);
    $reader = app(DbMessageReader::class);
    expect($reader->getMessage('Home', 'site', 'fr'))->toBe('Accueil');

    Translate::getInstance()->messages->saveTranslations(['fr' => [$id => 'Maison']]);

    expect($reader->getMessage('Home', 'site', 'fr'))->toBe('Maison');
});

it('saves all the translations or none of them', function () {
    // More than a batch of rows (500), the last one failing
    $items = [];
    for ($i = 0; $i < 501; $i++) {
        $items[] = ['message' => "Message {$i}", 'languages' => ['fr' => "Avant {$i}"]];
    }
    Translate::getInstance()->messages->importMessages('site', $items);
    $ids = Translate::getInstance()->sourceMessage->getSourceMessageIdsByCategory('site');
    $translations = [];
    foreach (array_values($ids) as $i => $id) {
        $translations[$id] = $i === 500 ? 'BOOM' : "Après {$i}";
    }
    messagesServiceFailOnTranslation('BOOM');

    expect(fn () => Translate::getInstance()->messages->saveTranslations(['fr' => $translations]))->toThrow(RuntimeException::class)
        ->and(msgStoredTranslation('Message 0', 'fr'))->toBe('Avant 0')
        ->and(msgStoredTranslation('Message 499', 'fr'))->toBe('Avant 499');
});

it('imports messages, replacing their translations, and returns the counts', function () {
    $messages = Translate::getInstance()->messages;
    addMessage('Existing', ['en-US' => 'Existing EN', 'fr-CA' => 'Existant']);
    addMessage('Untouched', ['fr-CA' => 'Intact']);

    $result = $messages->importMessages('site', [
        ['message' => 'Existing', 'languages' => ['en-US' => '', 'fr-CA' => 'Modifié', 'xx-XX' => 'Ignored']],
        ['message' => 'New', 'languages' => ['en-US' => 'New EN', 'fr-CA' => '  ']],
        ['message' => '', 'languages' => ['fr-CA' => 'No key']],
        ['message' => '   ', 'languages' => ['fr-CA' => 'Blank key']],
        ['message' => '007', 'languages' => ['fr-CA' => 'Zéro zéro sept']],
    ]);

    expect($result)->toBe(['created' => 2, 'added' => 2, 'updated' => 2])
        // An empty value clears the translation
        ->and(msgStoredTranslation('Existing', 'en-US'))->toBeNull()
        ->and(msgStoredTranslation('Existing', 'fr-CA'))->toBe('Modifié')
        ->and(msgStoredTranslation('Existing', 'xx-XX'))->toBeFalse()
        ->and(msgStoredTranslation('New', 'en-US'))->toBe('New EN')
        ->and(msgStoredTranslation('New', 'fr-CA'))->toBeNull()
        ->and(msgStoredTranslation('007', 'fr-CA'))->toBe('Zéro zéro sept')
        // The messages that aren't imported are untouched
        ->and(msgStoredTranslation('Untouched', 'fr-CA'))->toBe('Intact')
        ->and(msgCountSourceMessages())->toBe(4);

    // Importing the same data again changes nothing
    expect($messages->importMessages('site', [
        ['message' => 'Existing', 'languages' => ['en-US' => '', 'fr-CA' => 'Modifié']],
        ['message' => 'New', 'languages' => ['en-US' => 'New EN', 'fr-CA' => '']],
    ]))->toBe(['created' => 0, 'added' => 0, 'updated' => 0]);
});

it('imports many new messages in batches, like the messages added one at a time', function () {
    $items = [];
    for ($i = 0; $i < 1200; $i++) {
        $items[] = ['message' => "Batch {$i}", 'languages' => ['fr-CA' => "Lot {$i}"]];
    }
    // The messages only differing by case, accents or spaces, and with emojis, each get their own row
    $variants = ['Café', 'cafe', 'Cafe', 'Cafe ', 'Café 👋'];
    foreach ($variants as $message) {
        $items[] = ['message' => $message, 'languages' => ['en-US' => "[{$message}]"]];
    }

    $result = Translate::getInstance()->messages->importMessages('site', $items);

    expect($result)->toBe(['created' => 1205, 'added' => 1205, 'updated' => 0])
        ->and(msgCountSourceMessages())->toBe(1205)
        ->and(msgStoredTranslation('Batch 1199', 'fr-CA'))->toBe('Lot 1199')
        // A null translation row for the other languages
        ->and(msgStoredTranslation('Batch 1199', 'en-US'))->toBeNull()
        ->and(msgStoredTranslation('Batch 1199', 'fr'))->toBeNull();
    foreach ($variants as $message) {
        expect(msgStoredTranslation($message, 'en-US'))->toBe("[{$message}]")
            ->and(msgStoredTranslation($message, 'fr-CA'))->toBeNull();
    }

    $row = DB::table(SourceMessage::TABLE)->where('id', msgSourceMessageIds('Batch 0')[0])->first();
    expect($row->dateCreated)->not->toBeEmpty()
        ->and($row->uid)->toHaveLength(36);
    // Inserted in the order of the file
    $ids = Translate::getInstance()->sourceMessage->getSourceMessageIdsByCategory('site');
    expect($ids[SourceMessage::hash('Batch 0')])->toBeLessThan($ids[SourceMessage::hash('Batch 1')]);
});

it('only fills the empty translations when the import doesn’t overwrite', function () {
    addMessage('Partial', ['en-US' => 'Kept', 'fr' => '  ']);

    $result = Translate::getInstance()->messages->importMessages('site', [
        ['message' => 'Partial', 'languages' => ['en-US' => 'Not used', 'fr-CA' => 'Rempli', 'fr' => 'Rempli aussi']],
        ['message' => 'New', 'languages' => ['fr' => 'Nouveau']],
    ], false);

    expect($result)->toBe(['created' => 1, 'added' => 3, 'updated' => 0])
        ->and(msgStoredTranslation('Partial', 'en-US'))->toBe('Kept')
        ->and(msgStoredTranslation('Partial', 'fr-CA'))->toBe('Rempli')
        ->and(msgStoredTranslation('Partial', 'fr'))->toBe('Rempli aussi')
        ->and(msgStoredTranslation('New', 'fr'))->toBe('Nouveau');
});

it('imports a message in the list more than once with its last translations', function () {
    $messages = Translate::getInstance()->messages;
    $items = [
        ['message' => 'Twice', 'languages' => ['en-US' => 'First', 'fr-CA' => 'Premier']],
        ['message' => 'Twice', 'languages' => ['fr-CA' => 'Deuxième']],
    ];

    expect($messages->importMessages('site', $items))->toBe(['created' => 1, 'added' => 2, 'updated' => 0])
        // The languages only in the first row are kept
        ->and(msgStoredTranslation('Twice', 'en-US'))->toBe('First')
        // The last row wins
        ->and(msgStoredTranslation('Twice', 'fr-CA'))->toBe('Deuxième')
        ->and(msgSourceMessageIds('Twice'))->toHaveCount(1)
        ->and($messages->importMessages('site', $items))->toBe(['created' => 0, 'added' => 0, 'updated' => 0]);
});

it('imports all the messages or none of them', function () {
    addMessage('Existing', ['fr-CA' => 'Avant']);
    messagesServiceFailOnTranslation('BOOM');

    expect(fn () => Translate::getInstance()->messages->importMessages('site', [
        ['message' => 'Existing', 'languages' => ['fr-CA' => 'Après']],
        ['message' => 'New', 'languages' => ['fr-CA' => 'Nouveau']],
        ['message' => 'Failing', 'languages' => ['fr-CA' => 'BOOM']],
    ]))->toThrow(RuntimeException::class);

    expect(msgStoredTranslation('Existing', 'fr-CA'))->toBe('Avant')
        // The messages created by the import are rolled back
        ->and(msgSourceMessageIds('New'))->toBe([])
        ->and(msgCountSourceMessages())->toBe(1);
});

it('saves the translations of an import on the messages another request added meanwhile', function () {
    msgOutsideTestTransaction(function () {
        // Another request adds a message after the import read the category: the database refuses the import's copy
        $otherRequestId = null;
        $result = messagesServiceImportWhileAnotherRequestRuns(function () use (&$otherRequestId) {
            $otherRequestId = msgInsertRaw('site', 'Meanwhile', db: msgOtherRequest());
        }, [
            ['message' => 'First', 'languages' => ['fr-CA' => 'Premier']],
            ['message' => 'Meanwhile', 'languages' => ['fr-CA' => 'Entre-temps']],
        ]);

        expect(msgSourceMessageIds('Meanwhile'))->toBe([$otherRequestId])
            ->and(msgStoredTranslation('Meanwhile', 'fr-CA'))->toBe('Entre-temps')
            ->and(msgStoredTranslation('First', 'fr-CA'))->toBe('Premier')
            ->and($result)->toBe(['created' => 1, 'added' => 2, 'updated' => 0]);
    });
});

it('keeps the translations another request added meanwhile when the import only fills the empty ones', function () {
    msgOutsideTestTransaction(function () {
        // E.g. with the New message button
        $result = messagesServiceImportWhileAnotherRequestRuns(function () {
            msgInsertRaw('site', 'Meanwhile', ['fr-CA' => 'Déjà traduit', 'en-US' => null], db: msgOtherRequest());
        }, [
            ['message' => 'Meanwhile', 'languages' => ['fr-CA' => 'Importé', 'en-US' => 'Imported']],
        ], false);

        expect(msgStoredTranslation('Meanwhile', 'fr-CA'))->toBe('Déjà traduit')
            ->and(msgStoredTranslation('Meanwhile', 'en-US'))->toBe('Imported')
            ->and($result)->toBe(['created' => 0, 'added' => 1, 'updated' => 0]);
    });
});

it('keeps the translations another request saved after the import read them when it only fills the empty ones', function () {
    msgOutsideTestTransaction(function () {
        $id = msgInsertRaw('site', 'Saved meanwhile', ['fr-CA' => null, 'en-US' => null]);

        // E.g. saved in the control panel during a long import
        $result = messagesServiceImportWhileAnotherRequestRuns(function () use ($id) {
            msgOtherRequest()->table(Message::TABLE)->where('id', $id)->where('language', 'fr-CA')->update(['translation' => 'Enregistré']);
        }, [
            ['message' => 'Saved meanwhile', 'languages' => ['fr-CA' => 'Importé', 'en-US' => 'Imported']],
        ], false);

        expect(msgStoredTranslation('Saved meanwhile', 'fr-CA'))->toBe('Enregistré')
            ->and(msgStoredTranslation('Saved meanwhile', 'en-US'))->toBe('Imported')
            ->and($result)->toBe(['created' => 0, 'added' => 1, 'updated' => 0]);
    });
});

it('doesn’t fill a translation too long for MySQL, rather than saving it cut', function () {
    $withoutRow = addMessage('Without row');
    DB::table(Message::TABLE)->where('id', $withoutRow)->where('language', 'fr')->delete();
    $empty = addMessage('Empty');
    // 80,000 bytes
    $long = str_repeat('é', 40000);

    $saved = Translate::getInstance()->messages->fillEmptyTranslations('fr', [$withoutRow => $long, $empty => $long]);

    // PostgreSQL's text has no limit
    expect($saved)->toEqualCanonicalizing(DbHelper::isMysql() ? [] : [$withoutRow, $empty])
        ->and(translation($withoutRow, 'fr'))->toBe(DbHelper::isMysql() ? null : $long);
});

it('only fills the translations still empty, and returns their IDs', function () {
    $messages = Translate::getInstance()->messages;
    $empty = addMessage('Empty', ['fr' => '  ']);
    $translated = addMessage('Translated', ['fr' => 'Traduit']);
    // Without a row for the language (e.g. a site added since)
    $withoutRow = addMessage('Without row');
    DB::table(Message::TABLE)->where('id', $withoutRow)->where('language', 'fr')->delete();
    $deleted = addMessage('Deleted');
    DB::table(SourceMessage::TABLE)->where('id', $deleted)->delete();
    Event::fake([MessagesSaved::class]);

    $saved = $messages->fillEmptyTranslations('fr', [
        $empty => 'Vide',
        $translated => 'Remplacé ?',
        $withoutRow => 'Sans rangée',
        $deleted => 'Supprimé',
    ]);

    expect($saved)->toEqualCanonicalizing([$empty, $withoutRow])
        ->and(translation($empty, 'fr'))->toBe('Vide')
        ->and(translation($translated, 'fr'))->toBe('Traduit')
        ->and(translation($withoutRow, 'fr'))->toBe('Sans rangée')
        ->and(DB::table(Message::TABLE)->where('id', $deleted)->exists())->toBeFalse();
    Event::assertDispatched(MessagesSaved::class);

    // Nothing saved: no event
    Event::fake([MessagesSaved::class]);
    expect($messages->fillEmptyTranslations('fr', [$translated => 'Encore', $empty => ' ']))->toBe([]);
    Event::assertNotDispatched(MessagesSaved::class);
});

it('deletes messages with their translations', function () {
    $messages = Translate::getInstance()->messages;
    $deleted = addMessage('Deleted', ['fr-CA' => 'Supprimé']);
    $kept = addMessage('Kept', ['fr' => 'Gardé']);

    $messages->deleteMessages([$deleted, 999999]);

    expect(msgSourceMessageIds('Deleted'))->toBe([])
        ->and(DB::table(Message::TABLE)->where('id', $deleted)->exists())->toBeFalse()
        ->and(msgSourceMessageIds('Kept'))->toBe([$kept])
        ->and(msgStoredTranslation('Kept', 'fr'))->toBe('Gardé');

    // A single ID
    $messages->deleteMessages($kept);
    expect(msgSourceMessageIds('Kept'))->toBe([]);

    addMessage('Other', [], 'emails');
    addMessage('Last');
    $messages->deleteAllMessages();
    expect(msgCountSourceMessages())->toBe(0)
        ->and(DB::table(Message::TABLE)->count())->toBe(0);
});

it('dispatches the events of the messages added, saved and deleted', function () {
    $messages = Translate::getInstance()->messages;
    $fired = [];
    foreach ([MessageAdded::class, MessagesSaved::class, MessagesDeleted::class] as $class) {
        Event::listen($class, function (object $event) use (&$fired) {
            $fired[] = $event;
        });
    }
    $expectEvents = function (array $classes, Closure $callback) use (&$fired) {
        $fired = [];
        $callback();
        expect(array_map(fn (object $event) => $event::class, $fired))->toBe($classes);
    };

    $expectEvents([MessageAdded::class], fn () => $messages->addMessage('Event', 'site', ['fr' => 'Événement']));
    $id = msgSourceMessageIds('Event')[0];
    expect($fired[0]->sourceMessage)->toBeInstanceOf(SourceMessage::class)
        ->and($fired[0]->sourceMessage->id)->toBe($id)
        ->and($fired[0]->sourceMessage->category)->toBe('site')
        ->and($fired[0]->sourceMessage->message)->toBe('Event')
        ->and($fired[0]->sourceMessage->getTranslations())->toMatchArray(['fr' => 'Événement', 'en-US' => null]);

    // Not for a message that isn't added
    $expectEvents([], fn () => $messages->addMessage('Event', 'site'));
    $expectEvents([MessagesSaved::class], fn () => $messages->saveTranslations(['fr-CA' => [$id => 'x']]));
    // An import: not MessageAdded for its new messages, and nothing when it changes nothing
    $expectEvents([MessagesSaved::class], fn () => $messages->importMessages('site', [
        ['message' => 'Event', 'languages' => ['fr-CA' => 'y']],
        ['message' => 'Imported', 'languages' => ['fr-CA' => 'Importé']],
    ]));
    $expectEvents([], fn () => $messages->importMessages('site', [['message' => 'Event', 'languages' => ['fr-CA' => 'y']]]));
    // Not for the missing translations added when the pages are visited
    $expectEvents([], fn () => Translate::getInstance()->sourceMessage->getOrCreateSourceMessageId('site', 'Missing'));
    $expectEvents([MessagesDeleted::class], fn () => $messages->deleteMessages([$id]));
    $expectEvents([MessagesDeleted::class], fn () => $messages->deleteAllMessages());
});

it('refuses a message too long for MySQL and MariaDB, and stores it whole on PostgreSQL', function () {
    // More than a TEXT column of MySQL and MariaDB (65,535 bytes)
    $long = str_repeat('a', 70000);
    $import = fn () => Translate::getInstance()->messages->importMessages('site', [
        ['message' => 'Short', 'languages' => ['fr' => 'Court']],
        ['message' => $long, 'languages' => ['fr' => 'Long']],
    ]);

    if (DbHelper::isMysql()) {
        expect($import)->toThrow(InvalidArgumentException::class, 'is too long: the database can save at most 65,535 bytes.')
            ->and(msgCountSourceMessages())->toBe(0);
    } else {
        expect($import())->toBe(['created' => 2, 'added' => 2, 'updated' => 0])
            ->and(msgStoredTranslation($long, 'fr'))->toBe('Long');
    }
});

it('imports a message of the largest size MySQL and MariaDB can save', function () {
    $message = str_repeat('é', 32767).'a';

    expect(Translate::getInstance()->messages->importMessages('site', [['message' => $message, 'languages' => ['fr' => 'Long']]]))
        ->toBe(['created' => 1, 'added' => 1, 'updated' => 0])
        ->and(msgStoredTranslation($message, 'fr'))->toBe('Long');
});

it('refuses to import a key or a translation that isn’t valid UTF-8, instead of saving it cut', function (array $item) {
    // E.g. a Latin-1 PHP translation file: MySQL would save "Caf\xE9" as "Caf"
    expect(fn () => Translate::getInstance()->messages->importMessages('site', [
        ['message' => 'Valid', 'languages' => ['fr' => 'Valide']],
        $item,
    ]))->toThrow(InvalidArgumentException::class, 'isn’t valid UTF-8 text');

    expect(msgCountSourceMessages())->toBe(0);
})->with([
    'key' => [['message' => "Caf\xE9 au lait", 'languages' => ['fr' => 'Café au lait']]],
    'translation' => [['message' => 'Coffee', 'languages' => ['fr' => "Caf\xE9"]]],
]);
