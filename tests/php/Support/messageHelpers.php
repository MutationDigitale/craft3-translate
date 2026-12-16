<?php

/**
 * Database helpers of the tests that read or write the messages directly (e.g. MessagesServiceTest, CsvTest,
 * MessageHashMigrationTest), prefixed with `msg` (Pest functions are global).
 */

use Illuminate\Console\OutputStyle;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use mutation\translate\helpers\DbHelper;
use mutation\translate\models\Message;
use mutation\translate\models\SourceMessage;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * The IDs of the source messages with this exact category and message (case and accent sensitive), oldest first
 *
 * @return int[]
 */
function msgSourceMessageIds(?string $message, ?string $category = 'site', ?Connection $db = null): array
{
    return ($db ?? DB::connection())->table(SourceMessage::TABLE)
        ->where('category', $category)
        ->orderBy('id')
        ->get(['id', 'category', 'message'])
        // Exact: MySQL and MariaDB compare the strings case and accent insensitively
        ->filter(fn ($row) => $row->category === $category && $row->message === $message)
        ->map(fn ($row) => (int) $row->id)
        ->values()
        ->all();
}

/**
 * The translation of a message as stored in the database, or false without a translation row
 */
function msgStoredTranslation(string $message, string $language, string $category = 'site'): string|null|false
{
    $ids = msgSourceMessageIds($message, $category);
    if ($ids === []) {
        return false;
    }

    $row = DB::table(Message::TABLE)->whereIn('id', $ids)->where('language', $language)->orderBy('id')->first(['translation']);

    return $row === null ? false : $row->translation;
}

function msgCountSourceMessages(): int
{
    return DB::table(SourceMessage::TABLE)->count();
}

/**
 * Inserts a source message and its translations directly, like the rows inserted outside the plugin (or by another request
 * with another connection)
 *
 * @param  array<string, string|null>  $translations
 */
function msgInsertRaw(?string $category, ?string $message, array $translations = [], string $date = '2020-01-01 00:00:00', ?Connection $db = null): int
{
    $db ??= DB::connection();
    $id = (int) $db->table(SourceMessage::TABLE)->insertGetId([
        'category' => $category,
        'message' => $message,
        'dateCreated' => $date,
        'dateUpdated' => $date,
        'uid' => (string) Str::uuid(),
    ]);

    foreach ($translations as $language => $translation) {
        $db->table(Message::TABLE)->insert([
            'id' => $id,
            'language' => $language,
            'translation' => $translation,
            'dateCreated' => $date,
            'dateUpdated' => $date,
            'uid' => (string) Str::uuid(),
        ]);
    }

    return $id;
}

/**
 * Another database connection, like another request: its writes are committed at once (it doesn't see the uncommitted rows
 * of the test)
 */
function msgOtherRequest(): Connection
{
    if (config('database.connections.translationsOtherRequest') === null) {
        config(['database.connections.translationsOtherRequest' => DB::connection()->getConfig()]);
    }

    return DB::connection('translationsOtherRequest');
}

/**
 * Runs a callback outside the transaction of the test, like a request (e.g. so another connection's rows are seen, and the
 * plugin's own transactions are real ones), then deletes the messages and starts the test's transaction again.
 *
 * @param  Closure|null  $cleanup  Run before the messages are deleted (e.g. restoring the tables of a migration test)
 */
function msgOutsideTestTransaction(Closure $callback, ?Closure $cleanup = null): mixed
{
    $db = DB::connection();
    // Starts the lazy refresh of the database (and the test's transaction)
    $db->select('select 1');
    $level = $db->transactionLevel();
    $db->rollBack(0);

    try {
        return $callback();
    } finally {
        while ($db->transactionLevel() > 0) {
            $db->rollBack(0);
        }
        try {
            if ($cleanup !== null) {
                $cleanup();
            }
        } finally {
            DB::table(Message::TABLE)->delete();
            DB::table(SourceMessage::TABLE)->delete();
            msgOtherRequest()->disconnect();
            while ($db->transactionLevel() < $level) {
                $db->beginTransaction();
            }
        }
    }
}

/**
 * Runs a migration of the plugin
 *
 * @return string Its output
 */
function msgRunMigration(string $name, string $direction = 'up'): string
{
    $migration = require dirname(__DIR__, 3)."/database/migrations/{$name}.php";
    $migration->setOutput(new OutputStyle(new ArrayInput([]), $output = new BufferedOutput));
    // In a transaction where the database supports it (PostgreSQL), like Laravel's migrator
    if ($migration->withinTransaction && DbHelper::isPgsql()) {
        DB::transaction(fn () => $migration->$direction());
    } else {
        $migration->$direction();
    }

    return $output->fetch();
}
