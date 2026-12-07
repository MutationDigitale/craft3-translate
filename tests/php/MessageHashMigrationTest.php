<?php

use CraftCms\Cms\Gql\Gql;
use CraftCms\Cms\Support\Facades\I18N;
use Illuminate\Console\OutputStyle;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use mutation\translate\helpers\DbHelper;
use mutation\translate\models\Message;
use mutation\translate\models\SourceMessage;
use mutation\translate\Translate;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

require_once __DIR__.'/Support/messageHelpers.php';

/**
 * Upgrades from the schema without the unique hash (before 4.3.0), where the same message could be added more than once to a
 * category. Outside the transaction of the test, like a migration: the tables are altered (on MySQL and MariaDB, that would
 * commit the test's transaction), and restored as installed after each test.
 */

/**
 * Runs a migration of the plugin
 *
 * @return string Its output
 */
function hashMigrationRun(string $name, string $direction = 'up'): string
{
    $migration = require dirname(__DIR__, 2)."/database/migrations/{$name}.php";
    $migration->setOutput(new OutputStyle(new ArrayInput([]), $output = new BufferedOutput));
    // In a transaction where the database supports it (PostgreSQL), like Laravel's migrator
    if ($migration->withinTransaction && DbHelper::isPgsql()) {
        DB::transaction(fn () => $migration->$direction());
    } else {
        $migration->$direction();
    }

    return $output->fetch();
}

/**
 * Runs a test with the schema before the message hash, then restores the tables as installed
 */
function hashMigrationWithOldSchema(Closure $test): void
{
    msgOutsideTestTransaction(function () use ($test) {
        hashMigrationRun('m261130_000000_add_message_hash', 'down');
        expect(Schema::hasColumn(SourceMessage::TABLE, 'messageHash'))->toBeFalse();

        $test();
    }, function () {
        // Leave the tables as installed for the other tests
        DB::table(SourceMessage::TABLE)->delete();
        hashMigrationRun('m261029_000000_convert_tables_to_utf8mb4');
        hashMigrationRun('m261130_000000_add_message_hash');
    });
}

function hashMigrationHasUniqueIndex(): bool
{
    foreach (Schema::getIndexes(SourceMessage::TABLE) as $index) {
        if ($index['unique'] && $index['columns'] === ['messageHash']) {
            return true;
        }
    }

    return false;
}

function hashMigrationSetCachedResult(): void
{
    app(Gql::class)->setCachedResult('translations', ['data' => 'translations']);
}

it('merges the duplicates into the oldest message, keeping the most recent translations', function () {
    hashMigrationWithOldSchema(function () {
        $oldest = msgInsertRaw('site', 'Dup', ['fr' => 'Ancien', 'en-US' => null], '2020-01-01 00:00:00');
        $recent = msgInsertRaw('site', 'Dup', ['fr' => 'Récent', 'en-US' => 'Recent EN'], '2021-01-01 00:00:00');
        // The most recent row, but empty translations never replace filled ones
        $empty = msgInsertRaw('site', 'Dup', ['fr' => '  ', 'de' => 'Alt'], '2022-01-01 00:00:00');
        $single = msgInsertRaw('site', 'Single', ['fr' => 'Seul']);
        // Not the same message
        $case = msgInsertRaw('site', 'dup', ['fr' => 'minuscule']);
        $categoryCase = msgInsertRaw('Site', 'Dup', ['fr' => 'Autre catégorie']);
        $otherCategory = msgInsertRaw('emails', 'Dup');
        $spaces = msgInsertRaw('site', 'Dup ');
        // Rows without a category are left as they are
        $withoutCategory = [msgInsertRaw(null, 'Dup'), msgInsertRaw(null, 'Dup')];
        hashMigrationSetCachedResult();

        $output = hashMigrationRun('m261130_000000_add_message_hash');

        // The cached translations are cleared
        expect(app(Gql::class)->getCachedResult('translations'))->toBeNull()
            // Merged into the oldest one
            ->and(msgSourceMessageIds('Dup'))->toBe([$oldest])
            ->and(msgStoredTranslation('Dup', 'fr'))->toBe('Récent')
            ->and(msgStoredTranslation('Dup', 'en-US'))->toBe('Recent EN')
            // The translations of the other languages are kept
            ->and(msgStoredTranslation('Dup', 'de'))->toBe('Alt')
            ->and(DB::table(Message::TABLE)->whereIn('id', [$recent, $empty])->count())->toBe(0)
            ->and($output)->toContain('merged 2 duplicate source message(s), 1 different translation(s) were dropped')
            // The dropped translations are listed
            ->and($output)->toContain('dropped the fr translation "Ancien"');

        expect(msgSourceMessageIds('Single'))->toBe([$single])
            ->and(msgSourceMessageIds('dup'))->toBe([$case])
            ->and(msgSourceMessageIds('Dup', 'Site'))->toBe([$categoryCase])
            ->and(msgStoredTranslation('Dup', 'fr', 'Site'))->toBe('Autre catégorie')
            ->and(msgSourceMessageIds('Dup', 'emails'))->toBe([$otherCategory])
            ->and(msgSourceMessageIds('Dup '))->toBe([$spaces])
            ->and(DB::table(SourceMessage::TABLE)->whereIn('id', $withoutCategory)->count())->toBe(2);

        // The duplicates are refused from now on
        expect(hashMigrationHasUniqueIndex())->toBeTrue()
            ->and(fn () => msgInsertRaw('site', 'Dup'))->toThrow(QueryException::class)
            ->and(Translate::getInstance()->messages->addMessage('Dup', 'site'))->toBeNull()
            ->and(Translate::getInstance()->messages->addMessage('New', 'site'))->not->toBeNull();

        foreach (DB::table(SourceMessage::TABLE)->whereNotNull('category')->get(['category', 'message', 'messageHash']) as $row) {
            expect($row->messageHash)->toBe(SourceMessage::messageHash($row->category, $row->message));
        }

        // Running it again changes nothing
        expect(hashMigrationRun('m261130_000000_add_message_hash'))->not->toContain('merged')
            ->and(msgSourceMessageIds('Dup'))->toBe([$oldest]);
    });
});

it('adds the hash without changing anything when there are no duplicates', function () {
    hashMigrationWithOldSchema(function () {
        $id = msgInsertRaw('site', 'Hello', ['fr' => 'Bonjour']);
        hashMigrationSetCachedResult();

        $output = hashMigrationRun('m261130_000000_add_message_hash');

        expect($output)->not->toContain('merged')
            // Nothing changed
            ->and(app(Gql::class)->getCachedResult('translations'))->not->toBeNull()
            ->and(msgSourceMessageIds('Hello'))->toBe([$id])
            ->and(hashMigrationHasUniqueIndex())->toBeTrue()
            ->and(DB::table(SourceMessage::TABLE)->where('id', $id)->value('messageHash'))->toBe(SourceMessage::messageHash('site', 'Hello'))
            ->and(I18N::translate('Hello', [], 'site', 'fr'))->toBe('Bonjour');
    });
});

it('upgrades the tables of 4.2.3, with long and accented duplicates', function () {
    hashMigrationWithOldSchema(function () {
        // Like the tables created by 4.2.3: utf8 (utf8mb3) on MySQL and MariaDB, possibly with an old row format
        if (DbHelper::isMysql()) {
            foreach ([SourceMessage::TABLE, Message::TABLE] as $table) {
                $rawTable = DB::getTablePrefix().$table;
                DB::statement("ALTER TABLE `{$rawTable}` ROW_FORMAT=COMPACT, CONVERT TO CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci");
            }
        }
        // 65,535 bytes, the maximum of a utf8mb3 TEXT column
        $long = str_repeat('€', 21845);
        $oldest = msgInsertRaw('site', $long, ['fr' => 'Long ancien'], '2020-01-01 00:00:00');
        msgInsertRaw('site', $long, ['fr' => 'Long récent'], '2021-01-01 00:00:00');
        $accents = msgInsertRaw('site', 'Accents éàü', ['fr' => 'Traduction éàü']);
        msgInsertRaw('site', 'Accents éàü');

        hashMigrationRun('m261029_000000_convert_tables_to_utf8mb4');
        hashMigrationRun('m261130_000000_add_message_hash');

        $messages = Translate::getInstance()->messages;
        expect(msgSourceMessageIds($long))->toBe([$oldest])
            ->and(msgStoredTranslation($long, 'fr'))->toBe('Long récent')
            ->and(msgSourceMessageIds('Accents éàü'))->toBe([$accents])
            ->and(msgStoredTranslation('Accents éàü', 'fr'))->toBe('Traduction éàü')
            ->and($messages->addMessage('Emoji 🎉', 'site'))->not->toBeNull()
            ->and($messages->addMessage('Emoji 🎉', 'site'))->toBeNull()
            ->and($messages->addMessage($long, 'site'))->toBeNull();
    });
});

it('completes a partly applied migration', function () {
    hashMigrationWithOldSchema(function () {
        // On MySQL and MariaDB, the column is committed before the index is created: if a duplicate was added meanwhile, the
        // index fails, and the migration is run again
        Schema::table(SourceMessage::TABLE, function (Blueprint $table) {
            $table->char('messageHash', 32)->nullable()->storedAs(DbHelper::messageHashExpression());
        });
        msgInsertRaw('site', 'Added meanwhile', ['fr' => 'Premier'], '2020-01-01 00:00:00');
        msgInsertRaw('site', 'Added meanwhile', ['fr' => 'Second'], '2021-01-01 00:00:00');

        hashMigrationRun('m261130_000000_add_message_hash');

        expect(msgSourceMessageIds('Added meanwhile'))->toHaveCount(1)
            ->and(msgStoredTranslation('Added meanwhile', 'fr'))->toBe('Second')
            ->and(hashMigrationHasUniqueIndex())->toBeTrue();
    });
});

it('works before the migration', function () {
    hashMigrationWithOldSchema(function () {
        // Craft keeps serving the site while a plugin's migration is pending
        $messages = Translate::getInstance()->messages;
        $service = Translate::getInstance()->sourceMessage;

        $id = $messages->addMessage('Before', 'site', ['fr' => 'Avant'])->id;
        expect($messages->addMessage('Before', 'site'))->toBeNull()
            ->and($service->getSourceMessageId('site', 'before'))->toBeNull()
            ->and($service->getOrCreateSourceMessageId('site', 'Before', $created))->toBe($id)
            ->and($created)->toBeFalse()
            ->and($service->getOrCreateSourceMessageId('site', 'Created before', $created))->not->toBeNull()
            ->and($created)->toBeTrue()
            ->and($messages->importMessages('site', [
                ['message' => 'Before', 'languages' => ['fr' => 'Importé']],
                ['message' => 'Imported before', 'languages' => ['fr' => 'Nouveau']],
            ]))->toBe(['created' => 1, 'added' => 1, 'updated' => 1])
            ->and($messages->saveTranslations(['fr' => [$id => 'Enregistré']]))->toBeTrue()
            ->and(I18N::translate('Before', [], 'site', 'fr'))->toBe('Enregistré');

        // The missing translations are added
        $settings = Translate::getInstance()->getSettings();
        $settings->addMissingTranslations = true;
        $settings->addMissingSiteRequestOnly = false;
        I18N::translate('Missing before', [], 'site', 'fr');
        expect(msgSourceMessageIds('Missing before'))->toHaveCount(1);

        $messages->deleteMessages([$id]);
        expect(msgSourceMessageIds('Before'))->toBe([]);
    });
});
