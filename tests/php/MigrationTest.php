<?php

use CraftCms\Cms\Support\Facades\I18N;
use Illuminate\Console\OutputStyle;
use Illuminate\Support\Facades\DB;
use mutation\translate\helpers\DbHelper;
use mutation\translate\models\Message;
use mutation\translate\models\SourceMessage;
use mutation\translate\Translate;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

require_once __DIR__.'/Support/messageHelpers.php';

/**
 * Upgrades from the 4.2.3 schema, whose tables were created as utf8 (utf8mb3) on MySQL and MariaDB. Outside the transaction
 * of the test, like a migration, and the tables are restored as installed after each test.
 */
beforeEach(function () {
    if (! DbHelper::isMysql()) {
        $this->markTestSkipped('MySQL and MariaDB only');
    }
});

function utf8mb4MigrationRun(string $name, string $direction = 'up'): void
{
    $migration = require dirname(__DIR__, 2)."/database/migrations/{$name}.php";
    $migration->setOutput(new OutputStyle(new ArrayInput([]), new BufferedOutput));
    // In a transaction where the database supports it (PostgreSQL), like Laravel's migrator
    if ($migration->withinTransaction && DbHelper::isPgsql()) {
        DB::transaction(fn () => $migration->$direction());
    } else {
        $migration->$direction();
    }
}

/**
 * Runs a test with the tables of 4.2.3 (without the message hash, converted to utf8mb3), then restores them as installed
 */
function utf8mb4WithOldTables(Closure $test, string $options = ''): void
{
    msgOutsideTestTransaction(function () use ($test, $options) {
        utf8mb4MigrationRun('m261130_000000_add_message_hash', 'down');
        foreach ([SourceMessage::TABLE, Message::TABLE] as $table) {
            DB::statement('ALTER TABLE `'.DB::getTablePrefix().$table."` {$options}CONVERT TO CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci");
        }

        $test();
    }, function () {
        DB::table(SourceMessage::TABLE)->delete();
        utf8mb4MigrationRun('m261029_000000_convert_tables_to_utf8mb4');
        utf8mb4MigrationRun('m261130_000000_add_message_hash');
    });
}

function utf8mb4Dump(): array
{
    return [
        DB::table(SourceMessage::TABLE)->orderBy('id')->get(['id', 'category', 'message'])->map(fn ($row) => (array) $row)->all(),
        DB::table(Message::TABLE)->orderBy('id')->orderBy('language')->get(['id', 'language', 'translation'])->map(fn ($row) => (array) $row)->all(),
    ];
}

it('converts the tables to utf8mb4 with a dynamic row format, without changing the data', function () {
    // Like the tables created by 4.2.3, possibly on an old server
    utf8mb4WithOldTables(function () {
        // 65,535 bytes, the maximum of a utf8mb3 TEXT column
        $long = str_repeat('€', 21845);
        msgInsertRaw('site', 'Accents éàü', ['fr' => 'Traduction éàü']);
        msgInsertRaw('site', $long, ['fr' => 'Long']);
        $before = utf8mb4Dump();

        utf8mb4MigrationRun('m261029_000000_convert_tables_to_utf8mb4');

        foreach ([SourceMessage::TABLE, Message::TABLE] as $table) {
            $status = DB::selectOne(
                'SELECT TABLE_COLLATION AS collation, ROW_FORMAT AS row_format FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
                [DB::getTablePrefix().$table]
            );
            expect($status->collation)->toStartWith('utf8mb4')
                ->and($status->row_format)->toBe('Dynamic');
        }
        expect(utf8mb4Dump())->toBe($before)
            // Any character can be stored
            ->and(Translate::getInstance()->messages->addMessage('Emoji 🎉', 'emails', ['fr' => '🎉']))->not->toBeNull()
            ->and(msgStoredTranslation('Emoji 🎉', 'fr', 'emails'))->toBe('🎉');
    }, 'ROW_FORMAT=COMPACT, ');
});

/**
 * https://github.com/MutationDigitale/craft3-translate/issues/73: on utf8mb3 tables, a message with emojis can't be stored.
 */
it('adds the messages with emojis, and doesn’t fail to look them up before the migration', function () {
    utf8mb4WithOldTables(function () {
        $message = 'DRX Sport 🇭🇺';
        $settings = Translate::getInstance()->getSettings();
        $settings->addMissingTranslations = true;
        $settings->addMissingSiteRequestOnly = false;

        // Before the migration (or when the database charset is utf8), looking up the message must not fail
        expect(Translate::getInstance()->sourceMessage->getSourceMessageId('site', $message))->toBeNull();

        utf8mb4MigrationRun('m261029_000000_convert_tables_to_utf8mb4');
        utf8mb4MigrationRun('m261130_000000_add_message_hash');
        I18N::translate($message, [], 'site', 'fr');

        // Added with its emoji, and found again
        expect(msgSourceMessageIds($message))->toHaveCount(1)
            ->and(Translate::getInstance()->messages->addMessage($message, 'site'))->toBeNull();
    });
});
