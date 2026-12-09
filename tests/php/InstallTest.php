<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use mutation\translate\models\Message;
use mutation\translate\models\SourceMessage;
use mutation\translate\Translate;

use function CraftCms\Cms\t;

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

it('works with a table prefix, which is also added to the aliases of the queries', function () {
    $install = require dirname(__DIR__, 2).'/database/migrations/Install.php';
    $connection = DB::connection();
    // Not the tables without the prefix: PostgreSQL's index names are unique in the schema
    $install->down();
    $connection->setTablePrefix('ta_');

    try {
        $install->up();
        addMessage('Hello', ['fr' => 'Bonjour']);
        addMessage('Goodbye');

        expect(Translate::getInstance()->sourceMessage->getEmptyCounts(['site'], ['fr']))->toBe(['site' => ['fr' => 1]]);
    } finally {
        $install->down();
        $connection->setTablePrefix('');
        $install->up();
    }
});
