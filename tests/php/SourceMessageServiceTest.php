<?php

use CraftCms\Cms\Gql\Gql;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Translation;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use mutation\translate\gql\StaticMessagesQuery;
use mutation\translate\helpers\DbHelper;
use mutation\translate\models\Message;
use mutation\translate\models\SourceMessage;
use mutation\translate\Translate;

require_once __DIR__.'/Support/messageHelpers.php';

it('counts the empty translations by category and language, like PHP’s trim()', function () {
    addMessage('Home', ['fr' => 'Accueil']);
    $blank = addMessage('Contact', ['fr' => 'x']);
    $noBreakSpace = addMessage('About', ['fr' => 'x']);
    addMessage('Hello', [], 'emails');
    // Saved as is by a previous version
    DB::table(Message::TABLE)->where(['id' => $blank, 'language' => 'fr'])->update(['translation' => " \t\r\n"]);
    DB::table(Message::TABLE)->where(['id' => $noBreakSpace, 'language' => 'fr'])->update(['translation' => "\u{00A0}"]);

    expect(Translate::getInstance()->sourceMessage->getEmptyCounts(['site', 'emails'], ['fr', 'en-US']))->toBe([
        'site' => ['fr' => 1, 'en-US' => 3],
        'emails' => ['fr' => 1, 'en-US' => 1],
    ]);
});

/**
 * Runs the callback with the inserts of source messages preceded by another callback (e.g. another request adding the
 * same message, or a database error)
 */
function sourceMessageBeforeInsert(Closure $callback): void
{
    DB::connection()->beforeExecuting(function (string $query, array $bindings) use ($callback) {
        if (preg_match('/^insert into\s+\S*'.SourceMessage::TABLE.'\b/i', $query)) {
            $callback($bindings);
        }
    });
}

function sourceMessageLockError(array $errorInfo): QueryException
{
    $previous = new PDOException('Lock error');
    $previous->errorInfo = $errorInfo;

    return new QueryException(DB::getDefaultConnection(), 'insert into source_message', [], $previous);
}

it('looks up the exact messages, case, accent and space sensitive', function () {
    $service = Translate::getInstance()->sourceMessage;
    $variants = ['Hello', 'hello', 'Café', 'Cafe', 'Pad', 'Pad ', '123', 'Emoji 🎉'];
    foreach ($variants as $message) {
        expect($service->createSourceMessage('site', $message))->not->toBeNull();
    }

    $ids = [];
    foreach ($variants as $message) {
        $ids[$message] = $service->getSourceMessageId('site', $message);
        expect($ids[$message])->toBe(msgSourceMessageIds($message)[0]);
    }
    expect(array_unique($ids))->toHaveCount(8)
        ->and($service->getSourceMessageId('site', 'Unknown'))->toBeNull()
        ->and($service->getSourceMessageId('emails', 'Hello'))->toBeNull();

    $byHash = $service->getSourceMessageIdsByCategory('site');
    expect($byHash)->toHaveCount(8)
        ->and($byHash[SourceMessage::hash('123')])->toBe($ids['123'])
        ->and($byHash[SourceMessage::hash('Pad ')])->toBe($ids['Pad ']);
});

it('looks up the exact category', function () {
    // MySQL and MariaDB compare the categories case insensitively and without the trailing spaces
    $service = Translate::getInstance()->sourceMessage;
    $id = $service->createSourceMessage('site', 'Category')->id;
    $otherId = msgInsertRaw('Site', 'Category');

    expect($service->getSourceMessageId('site', 'Category'))->toBe($id)
        ->and($service->getSourceMessageId('Site', 'Category'))->toBe($otherId)
        ->and($service->getSourceMessageId('site ', 'Category'))->toBeNull();
});

it('creates a source message with a translation row for each site language', function () {
    $service = Translate::getInstance()->sourceMessage;

    expect($service->createSourceMessage('site', 'Emoji 🎉', ['fr-CA' => 'Émoji 🎉', 'xx-XX' => 'Unknown language']))->not->toBeNull()
        ->and(msgStoredTranslation('Emoji 🎉', 'en-US'))->toBeNull()
        ->and(msgStoredTranslation('Emoji 🎉', 'fr'))->toBeNull()
        ->and(msgStoredTranslation('Emoji 🎉', 'fr-CA'))->toBe('Émoji 🎉')
        // The languages without a site are ignored
        ->and(msgStoredTranslation('Emoji 🎉', 'xx-XX'))->toBeFalse()
        // Not twice in a category
        ->and($service->createSourceMessage('site', 'Emoji 🎉'))->toBeNull()
        ->and($service->createSourceMessage('emails', 'Emoji 🎉'))->not->toBeNull()
        ->and($service->createSourceMessage('site', ''))->toBeNull()
        ->and($service->createSourceMessage('', 'No category'))->toBeNull()
        ->and(msgSourceMessageIds('Emoji 🎉'))->toHaveCount(1);

    $sourceMessage = $service->createSourceMessage('site', 'Blank', ['fr-CA' => '   ', 'en-US' => '0', 'fr' => ' Espace ']);
    $translations = $sourceMessage->getTranslations();
    ksort($translations);
    expect(msgStoredTranslation('Blank', 'fr-CA'))->toBeNull()
        ->and(msgStoredTranslation('Blank', 'en-US'))->toBe('0')
        ->and(msgStoredTranslation('Blank', 'fr'))->toBe(' Espace ')
        ->and($sourceMessage->id)->toBe(msgSourceMessageIds('Blank')[0])
        ->and($sourceMessage->category)->toBe('site')
        ->and($sourceMessage->message)->toBe('Blank')
        ->and($sourceMessage->dateCreated)->toMatch('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/')
        ->and($translations)->toBe(['en-US' => '0', 'fr' => ' Espace ', 'fr-CA' => null]);
});

it('deletes the translations of a deleted source message (foreign key)', function () {
    $id = addMessage('Deleted', ['fr-CA' => 'Supprimé']);

    expect(DB::table(SourceMessage::TABLE)->where('id', $id)->delete())->toBe(1)
        ->and(DB::table(Message::TABLE)->where('id', $id)->count())->toBe(0);
});

it('finds a message created in the same transaction again', function () {
    // E.g. an import
    $service = Translate::getInstance()->sourceMessage;

    DB::transaction(function () use ($service) {
        expect($service->createSourceMessage('site', 'In transaction'))->not->toBeNull()
            ->and($service->createSourceMessage('site', 'In transaction'))->toBeNull();
    });

    expect(msgSourceMessageIds('In transaction'))->toHaveCount(1);
});

it('has a database that refuses a message twice in a category, with the hash of SourceMessage::messageHash()', function () {
    addMessage('Unique');

    // In a savepoint: PostgreSQL aborts the transaction on an error
    try {
        DB::transaction(fn () => msgInsertRaw('site', 'Unique'));
        $this->fail('The duplicate should have been refused');
    } catch (QueryException $e) {
        expect((string) $e->getCode())->toStartWith('23');
    }

    // Only the exact same category and message are refused
    msgInsertRaw('emails', 'Unique');
    msgInsertRaw('Site', 'Unique');
    foreach (['unique', 'Uniqué', 'Unique ', 'Unique 👋'] as $message) {
        msgInsertRaw('site', $message);
    }
    // The category and the message can't be split differently
    msgInsertRaw('a:b', 'c');
    msgInsertRaw('a', 'b:c');
    msgInsertRaw('ab', 'c');
    msgInsertRaw('a', 'bc');
    // Multibyte categories and messages: the length is in bytes on every side
    msgInsertRaw('Catégorie 🎉', 'Unique');
    msgInsertRaw('site', 'Ünïcödé 日本語 🇭🇺');
    // Long messages (60,000 bytes)
    msgInsertRaw('site', str_repeat('€', 20000));
    // Not refused without a category or a message (rows inserted outside the plugin)
    msgInsertRaw(null, 'Unique');
    msgInsertRaw(null, 'Unique');
    msgInsertRaw('site', null);
    msgInsertRaw('site', null);
    expect(msgCountSourceMessages())->toBe(18);

    // The hash generated by the database, and its expression, are the ones of SourceMessage::messageHash()
    $rows = DB::table(SourceMessage::TABLE)
        ->select(['category', 'message', 'messageHash'])
        ->selectRaw(DbHelper::messageHashExpression().' as expression')
        ->get();
    foreach ($rows as $row) {
        $expected = $row->category === null || $row->message === null ? null : SourceMessage::messageHash($row->category, $row->message);
        expect($row->messageHash)->toBe($expected)
            ->and($row->expression)->toBe($expected);
    }
});

it('doesn’t add a message that another request added meanwhile', function () {
    msgOutsideTestTransaction(function () {
        $service = Translate::getInstance()->sourceMessage;
        // Another request adds the message after it was looked up, before it's inserted
        $otherRequestId = null;
        sourceMessageBeforeInsert(function (array $bindings) use (&$otherRequestId) {
            if ($otherRequestId === null) {
                $otherRequestId = msgInsertRaw('site', $bindings[0] === 'site' ? $bindings[1] : 'Meanwhile', db: msgOtherRequest());
            }
        });

        expect($service->getOrCreateSourceMessageId('site', 'Meanwhile', $created))->toBe($otherRequestId)
            ->and($created)->toBeFalse()
            ->and(msgSourceMessageIds('Meanwhile'))->toBe([$otherRequestId]);

        // In a transaction: it goes on after the refused insert (PostgreSQL aborts a transaction on an error)
        $otherRequestId = null;
        DB::transaction(function () use ($service) {
            expect($service->createSourceMessage('site', 'In transaction'))->toBeNull()
                ->and($service->createSourceMessage('site', 'After the refused insert'))->not->toBeNull();
        });

        expect(msgSourceMessageIds('In transaction'))->toHaveCount(1)
            ->and(msgSourceMessageIds('After the refused insert'))->toHaveCount(1);
    });
});

it('skips a message on a deadlock or lock wait timeout, outside a transaction', function () {
    msgOutsideTestTransaction(function () {
        $service = Translate::getInstance()->sourceMessage;
        $error = null;
        sourceMessageBeforeInsert(function () use (&$error) {
            throw $error;
        });

        // It's added by a later request
        foreach ([['40001', 1213], ['40P01', 7], ['55P03', 7], ['HY000', 1205]] as $errorInfo) {
            $error = sourceMessageLockError($errorInfo);
            expect($service->getOrCreateSourceMessageId('site', 'Locked', $created))->toBeNull()
                ->and($created)->toBeFalse();
        }

        // In a transaction, it can't go on: a deadlock rolls back the whole transaction on MySQL
        $error = sourceMessageLockError(['40001', 1213]);
        expect(fn () => DB::transaction(fn () => $service->createSourceMessage('site', 'Locked')))->toThrow(Exception::class);

        // The other errors are thrown
        $error = sourceMessageLockError(['42S02', 1146]);
        expect(fn () => $service->createSourceMessage('site', 'Locked'))->toThrow(fn (QueryException $e) => expect($e)->toBe($error))
            ->and(msgSourceMessageIds('Locked'))->toBe([]);
    });
});

it('recognizes the deadlocks and lock wait timeouts of every database', function (array $errorInfo, bool $lockError) {
    expect(DbHelper::isLockError(sourceMessageLockError($errorInfo)))->toBe($lockError);
})->with([
    'MySQL deadlock' => [['40001', 1213], true],
    'PostgreSQL deadlock' => [['40P01', 7], true],
    'PostgreSQL lock timeout' => [['55P03', 7], true],
    'MySQL lock wait timeout' => [['HY000', 1205], true],
    'Duplicate' => [['23000', 1062], false],
    'Missing table' => [['42S02', 1146], false],
]);

it('doesn’t take other errors for lock errors', function () {
    expect(DbHelper::isLockError(new RuntimeException('Deadlock', 1205)))->toBeFalse();
});

it('gets or creates the ID of a message', function () {
    $service = Translate::getInstance()->sourceMessage;

    $id = $service->getOrCreateSourceMessageId('site', 'Get or create', $created);
    expect($id)->toBe(msgSourceMessageIds('Get or create')[0])
        ->and($created)->toBeTrue()
        ->and($service->getOrCreateSourceMessageId('site', 'Get or create', $created))->toBe($id)
        ->and($created)->toBeFalse();
});

it('returns the messages of a category for the control panel, in every site language', function () {
    $translated = addMessage('Translated', ['fr-CA' => 'Traduit']);
    msgInsertRaw('site', 'Without translation rows', [], '2021-01-01 00:00:00');
    msgInsertRaw('site', 'Old language only', ['de' => 'Alt']);
    addMessage('Other category', [], 'emails');
    // The last change of the message or of one of its translations
    $changed = msgInsertRaw('site', 'Changed translation', ['fr' => 'Avant', 'en-US' => null], '2020-01-01 00:00:00');
    DB::table(Message::TABLE)->where(['id' => $changed, 'language' => 'fr'])->update(['dateUpdated' => '2024-05-06 07:08:09']);

    $messages = array_column(Translate::getInstance()->sourceMessage->getSourceMessagesArrayByCategory('site'), null, 'message');

    expect(array_keys($messages))->toBe(['Translated', 'Without translation rows', 'Old language only', 'Changed translation'])
        ->and(array_keys($messages['Translated']))->toBe(['id', 'dateCreated', 'dateUpdated', 'message', 'languages'])
        ->and($messages['Translated']['id'])->toBe($translated)
        ->and($messages['Translated']['languages'])->toBe(['en-US' => null, 'fr' => null, 'fr-CA' => 'Traduit'])
        ->and($messages['Without translation rows']['languages'])->toBe(['en-US' => '', 'fr' => '', 'fr-CA' => ''])
        // The languages without a site aren't listed
        ->and($messages['Old language only']['languages'])->toBe(['en-US' => '', 'fr' => '', 'fr-CA' => ''])
        ->and($messages['Without translation rows']['dateCreated'])->toBe('2021-01-01 00:00:00')
        ->and($messages['Without translation rows']['dateUpdated'])->toBe('2021-01-01 00:00:00')
        ->and($messages['Changed translation']['dateCreated'])->toBe('2020-01-01 00:00:00')
        ->and($messages['Changed translation']['dateUpdated'])->toBe('2024-05-06 07:08:09')
        ->and($messages['Changed translation']['languages'])->toBe(['en-US' => null, 'fr' => 'Avant', 'fr-CA' => '']);
});

it('returns the messages of categories for the PHP files, in the site languages', function () {
    addMessage('Translated', ['fr-CA' => 'Traduit']);
    msgInsertRaw('site', 'Without translation rows');
    msgInsertRaw('emails', 'Old language', ['de' => 'Alt', 'fr-CA' => 'Courriel']);

    $all = Translate::getInstance()->sourceMessage->getAllSourceMessages();

    expect($all['fr-CA']['site']['Translated'])->toBe('Traduit')
        ->and($all['en-US']['site']['Translated'])->toBe('')
        ->and($all['fr-CA']['site']['Without translation rows'])->toBe('')
        ->and($all['fr-CA']['emails']['Old language'])->toBe('Courriel')
        ->and($all)->not->toHaveKey('de')
        ->and(array_keys(Translate::getInstance()->sourceMessage->getAllSourceMessages(['emails'])['fr-CA']))->toBe(['emails']);
});

it('returns the translation rows of languages and categories for GraphQL, null when they’re empty', function () {
    $service = Translate::getInstance()->sourceMessage;
    addMessage('Translated', ['fr-CA' => 'Traduit']);
    addMessage('Other category', ['fr-CA' => 'Autre'], 'emails');
    msgInsertRaw('site', 'Without translation rows');

    $rows = $service->getSourceMessagesByLanguagesAndCategories(['fr-CA', 'en-US'], ['site']);
    $messages = [];
    foreach ($rows as $row) {
        expect(array_keys($row))->toBe(['key', 'message', 'language', 'category', 'dateCreated'])
            ->and($row['category'])->toBe('site')
            ->and($row['dateCreated'])->not->toBeEmpty();
        $messages[$row['language']][$row['key']] = $row['message'];
    }
    ksort($messages);

    // Like the previous versions: the existing translation rows, null when they're empty
    expect($messages)->toBe(['en-US' => ['Translated' => null], 'fr-CA' => ['Translated' => 'Traduit']])
        // A language and a category as strings
        ->and(array_column($service->getSourceMessagesByLanguagesAndCategories('fr-CA', 'emails'), 'message', 'key'))->toBe(['Other category' => 'Autre']);
});

it('queries the static messages of the current language and the site category by default', function () {
    addMessage('Translated', ['fr' => 'Traduit']);
    addMessage('Other category', ['fr' => 'Autre'], 'emails');
    $gql = app(Gql::class);
    $gql->setActiveSchema($gql->getPublicSchema());
    app()->setLocale('fr');

    $rows = StaticMessagesQuery::resolve(null, []);

    expect(array_map(fn ($row) => [$row['key'], $row['message'], $row['language'], $row['category']], $rows))
        ->toBe([['Translated', 'Traduit', 'fr', 'site']]);
});

it('returns the translations of source messages by ID and language', function () {
    $home = addMessage('Home', ['fr' => 'Accueil']);
    $contact = addMessage('Contact', [], 'emails');
    $withoutRows = msgInsertRaw('site', 'Without rows');

    $translations = Translate::getInstance()->sourceMessage->getTranslationsByIds([$home, $contact, $home, $withoutRows, 999999]);
    ksort($translations[$home]);

    expect(array_keys($translations))->toEqualCanonicalizing([$home, $contact])
        ->and($translations[$home])->toBe(['en-US' => null, 'fr' => 'Accueil', 'fr-CA' => null])
        ->and($translations[$contact]['fr'])->toBeNull()
        ->and(Translate::getInstance()->sourceMessage->getTranslationsByIds([]))->toBe([]);
});

it('counts the messages of categories', function () {
    addMessage('Home');
    addMessage('Contact');
    addMessage('Hello', [], 'emails');

    expect(Translate::getInstance()->sourceMessage->getMessageCounts(['emails', 'site', 'empty']))->toBe(['emails' => 1, 'site' => 2, 'empty' => 0])
        ->and(Translate::getInstance()->sourceMessage->getMessageCounts([]))->toBe([]);
});

it('counts a message without a translation row as empty', function () {
    msgInsertRaw('site', 'Without rows');
    addMessage('Home', ['fr' => 'Accueil']);

    expect(Translate::getInstance()->sourceMessage->getEmptyCounts(['site'], ['fr', 'fr-CA']))->toBe(['site' => ['fr' => 1, 'fr-CA' => 2]])
        ->and(Translate::getInstance()->sourceMessage->getEmptyCounts([], ['fr']))->toBe([])
        ->and(Translate::getInstance()->sourceMessage->getEmptyCounts(['site'], []))->toBe([]);
});

describe('fallbacks', function () {
    beforeEach(function () {
        $this->sourceMessageLangPath = sys_get_temp_dir().'/translations-admin-tests-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($this->sourceMessageLangPath.'/fr');
        $this->app->useLangPath($this->sourceMessageLangPath);
        // The site translations are read from the lang folder of the translator: resolved again with the temp folder
        $this->app->forgetInstance(Translation\I18N::class);
        I18N::clearResolvedInstance();
    });

    afterEach(function () {
        File::deleteDirectory($this->sourceMessageLangPath);
    });

    /**
     * The fallbacks of the messages of the site category, by message
     */
    function sourceMessageFallbacks(string $category = 'site'): array
    {
        $service = Translate::getInstance()->sourceMessage;
        $messages = $service->getSourceMessagesArrayByCategory($category);
        $fallbacks = $service->getFallbacks($category, $messages);

        $byMessage = [];
        foreach ($messages as $message) {
            if (isset($fallbacks[$message['id']])) {
                $byMessage[$message['message']] = $fallbacks[$message['id']];
                ksort($byMessage[$message['message']]);
            }
        }

        return $byMessage;
    }

    it('falls back to the translation of the parent language', function () {
        addMessage('Home', ['fr' => 'Accueil', 'en-US' => 'Home page']);

        // Not for the languages with a translation, nor the ones that fall back to the message itself
        expect(sourceMessageFallbacks())->toBe(['Home' => ['fr-CA' => ['text' => 'Accueil', 'from' => 'fr']]]);
    });

    it('falls back to the base language of the app’s fallback locale', function () {
        // `en`, not the `en-US` site: with `en-US` and `fr` sites, an empty French translation shows the message. `en` isn't
        // a site language: no language to show where it comes from
        addMessage('Hello', ['en-US' => 'Hello there']);
        msgInsertRaw('site', 'Welcome', ['en' => 'Welcome here', 'fr' => null]);
        Translate::getInstance()->messages->invalidateCaches();

        expect(sourceMessageFallbacks())->toBe(['Welcome' => [
            'en-US' => ['text' => 'Welcome here', 'from' => null],
            'fr' => ['text' => 'Welcome here', 'from' => null],
            'fr-CA' => ['text' => 'Welcome here', 'from' => null],
        ]]);
    });

    it('falls back to the PHP translation files of the site category, without a language', function () {
        File::put($this->sourceMessageLangPath.'/fr/site.php', "<?php\n\nreturn ['Contact' => 'Nous joindre', 'Home' => 'Maison'];\n");
        addMessage('Contact');
        // The database translation wins over the file
        addMessage('Home', ['fr' => 'Accueil']);

        expect(sourceMessageFallbacks())->toBe([
            'Contact' => ['fr' => ['text' => 'Nous joindre', 'from' => null], 'fr-CA' => ['text' => 'Nous joindre', 'from' => null]],
            'Home' => ['fr-CA' => ['text' => 'Accueil', 'from' => 'fr']],
        ]);
    });

    it('falls back for a blank translation, and not to a blank one', function () {
        $id = addMessage('Home', ['fr' => 'Accueil']);
        // Saved as is by a previous version
        DB::table(Message::TABLE)->where(['id' => $id, 'language' => 'fr-CA'])->update(['translation' => '  ']);
        DB::table(Message::TABLE)->where(['id' => $id, 'language' => 'en-US'])->update(['translation' => "\t"]);

        expect(sourceMessageFallbacks())->toBe(['Home' => ['fr-CA' => ['text' => 'Accueil', 'from' => 'fr']]]);
    });

    it('keeps the placeholders of the translation it falls back to', function () {
        addMessage('Hello {name}', ['fr' => 'Bonjour {name}']);

        expect(sourceMessageFallbacks())->toBe(['Hello {name}' => ['fr-CA' => ['text' => 'Bonjour {name}', 'from' => 'fr']]]);
    });
});
