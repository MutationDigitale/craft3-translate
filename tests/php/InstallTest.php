<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use mutation\translate\models\Message;
use mutation\translate\models\SourceMessage;
use mutation\translate\Translate;

use function CraftCms\Cms\t;

// Craft can read the schema version of composer.json instead of the plugin's: a different one wouldn't be saved, so the
// migrations checking it (e.g. the permissions one) wouldn't know they ran
it('has the schema version of the plugin in composer.json', function () {
    $composer = json_decode(file_get_contents(dirname(__DIR__, 2).'/composer.json'), true);

    expect($composer['extra']['schemaVersion'])
        ->toBe((new ReflectionClass(Translate::class))->getProperty('schemaVersion')->getDefaultValue());
});

/**
 * Uninstalling the plugin's tables and installing them again. Its DDL ends the transaction of the test on MySQL: the next test
 * installs Craft again.
 */
it('uninstalls its tables and installs them again', function () {
    addMessage('Hello', ['fr' => 'Bonjour']);
    $install = require dirname(__DIR__, 2).'/database/migrations/Install.php';

    $install->down();
    expect(Schema::hasTable(SourceMessage::TABLE))->toBeFalse()
        ->and(Schema::hasTable(Message::TABLE))->toBeFalse();

    $install->up();
    expect(Schema::hasTable(SourceMessage::TABLE))->toBeTrue()
        ->and(Schema::hasTable(Message::TABLE))->toBeTrue()
        ->and(Translate::getInstance()->messages->addMessage('Hello', 'site', ['fr' => 'Bonjour']))->not->toBeNull()
        // Duplicates are prevented
        ->and(Translate::getInstance()->messages->addMessage('Hello', 'site'))->toBeNull()
        ->and(t('Hello', category: 'site', locale: 'fr'))->toBe('Bonjour');
});

it('works with a table prefix, also next to the tables of another install in the database', function () {
    $install = require dirname(__DIR__, 2).'/database/migrations/Install.php';
    $connection = DB::connection();
    // Next to the tables without a prefix: the names of the indexes and foreign keys are unique in the database (MySQL) or
    // the schema (PostgreSQL)
    $connection->setTablePrefix('ta_');

    try {
        $install->up();
        addMessage('Hello', ['fr' => 'Bonjour']);
        addMessage('Goodbye');

        // The prefix is also added to the aliases of the queries
        expect(Translate::getInstance()->sourceMessage->getEmptyCounts(['site'], ['fr']))->toBe(['site' => ['fr' => 1]]);
    } finally {
        $install->down();
        $connection->setTablePrefix('');
    }
});
