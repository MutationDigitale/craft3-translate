<?php

use CraftCms\Cms\Database\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use mutation\translate\helpers\DbHelper;
use mutation\translate\models\Message;
use mutation\translate\models\SourceMessage;
use mutation\translate\services\MessagesService;

/**
 * Adds a unique hash of the category and the message to the source messages, so the database prevents adding the same
 * message twice to a category. The duplicates added by the versions before 4.3.0 are merged into the oldest one first.
 *
 * Kept from the Craft 5 versions, under the same name: the sites updated from 4.3.0 have it applied already.
 */
return new class extends Migration
{
    /**
     * @var string[] The translations dropped by the merge
     */
    private array $droppedTranslations = [];

    public function up(): void
    {
        $db = DB::connection();

        // On PostgreSQL, no message can be added until the unique index exists (the reads go on, the migration is in a
        // transaction). MySQL and MariaDB can't lock the table across the statements altering it: if a duplicate is added
        // meanwhile, creating the index fails, and running the migration again merges it.
        if (DbHelper::isPgsql($db)) {
            $db->statement('LOCK TABLE '.$db->getQueryGrammar()->wrapTable(SourceMessage::TABLE).' IN SHARE ROW EXCLUSIVE MODE');
        }

        // Merged before altering the table: MySQL and MariaDB commit the transaction on the first statement altering a table
        $merged = $db->transaction(fn () => $this->mergeDuplicates());

        foreach ($this->droppedTranslations as $message) {
            Log::warning($message);
            $this->line("    > {$message}");
        }
        if ($merged > 0) {
            $dropped = count($this->droppedTranslations);
            $this->line("    > merged {$merged} duplicate source message(s), {$dropped} different translation(s) were dropped (listed above and in the logs)");
        }

        if (! Schema::hasColumn(SourceMessage::TABLE, 'messageHash')) {
            Schema::table(SourceMessage::TABLE, function (Blueprint $table) {
                // See DbHelper::messageHashExpression()
                $table->char('messageHash', 32)->nullable()->storedAs(DbHelper::messageHashExpression());
            });
        }

        if (! $this->hasUniqueHashIndex()) {
            Schema::table(SourceMessage::TABLE, function (Blueprint $table) {
                $table->unique('messageHash');
            });
        }

        // The merged translations may differ from the cached ones
        if ($merged > 0) {
            try {
                app(MessagesService::class)->invalidateCaches();
            } catch (Throwable $e) {
                Log::warning('The caches couldn’t be cleared after merging the duplicate messages: '.$e->getMessage());
            }
        }
    }

    public function down(): void
    {
        if ($this->hasUniqueHashIndex()) {
            Schema::table(SourceMessage::TABLE, function (Blueprint $table) {
                $table->dropUnique($this->uniqueHashIndexName());
            });
        }
        if (Schema::hasColumn(SourceMessage::TABLE, 'messageHash')) {
            Schema::table(SourceMessage::TABLE, function (Blueprint $table) {
                $table->dropColumn('messageHash');
            });
        }
    }

    private function hasUniqueHashIndex(): bool
    {
        return $this->uniqueHashIndexName() !== null;
    }

    /**
     * Returns the name of the unique index of the hash (named by Craft 5 when it was added by 4.3.0, by Laravel otherwise).
     */
    private function uniqueHashIndexName(): ?string
    {
        foreach (Schema::getIndexes(SourceMessage::TABLE) as $index) {
            if ($index['unique'] && $index['columns'] === ['messageHash']) {
                return $index['name'];
            }
        }

        return null;
    }

    /**
     * Merges the source messages that were added more than once to the same category into the oldest one.
     *
     * @return int The number of source messages merged
     */
    private function mergeDuplicates(): int
    {
        // The same expression as the hash column, so the merged messages are exactly the ones the unique index would refuse
        $hashExpression = DbHelper::messageHashExpression();

        $hashes = DB::table(SourceMessage::TABLE)
            ->selectRaw("{$hashExpression} as hash")
            ->whereNotNull('category')
            ->whereNotNull('message')
            ->groupByRaw($hashExpression)
            ->havingRaw('COUNT(*) > 1')
            ->pluck('hash')
            ->all();

        $merged = 0;

        // The hashes aren't indexed yet: each query reads the whole table, so the rows of many hashes are read at once
        foreach (array_chunk($hashes, 500) as $batch) {
            $rows = DB::table(SourceMessage::TABLE)
                ->select(['id', 'category', 'message'])
                ->selectRaw("{$hashExpression} as hash")
                ->whereNotNull('category')
                ->whereNotNull('message')
                ->whereRaw("{$hashExpression} IN (".implode(', ', array_fill(0, count($batch), '?')).')', $batch)
                ->orderBy('id')
                ->get();

            $groups = [];
            foreach ($rows as $row) {
                $groups[$row->hash][] = $row;
            }

            foreach ($groups as $group) {
                if (count($group) > 1) {
                    $this->mergeSourceMessages($group);
                    $merged += count($group) - 1;
                }
            }
        }

        return $merged;
    }

    /**
     * Merges source messages into the first one (the oldest).
     *
     * For each language, the most recently updated translation that isn't empty is kept. The other translations are
     * logged, so they can be recovered.
     *
     * @param  stdClass[]  $sourceMessages  The source messages, oldest first
     */
    private function mergeSourceMessages(array $sourceMessages): void
    {
        $keptId = (int) $sourceMessages[0]->id;
        $ids = array_map(fn ($sourceMessage) => (int) $sourceMessage->id, $sourceMessages);
        $duplicateIds = array_slice($ids, 1);

        $rows = DB::table(Message::TABLE)
            ->select(['id', 'language', 'translation', 'dateCreated', 'dateUpdated'])
            ->whereIn('id', $ids)
            ->orderByDesc('dateUpdated')
            ->orderByDesc('id')
            ->get();

        $rowsByLanguage = [];
        foreach ($rows as $row) {
            $rowsByLanguage[$row->language][] = $row;
        }

        foreach ($rowsByLanguage as $language => $languageRows) {
            $kept = null;
            foreach ($languageRows as $row) {
                if ((int) $row->id === $keptId) {
                    $kept = $row;
                }
            }

            // The most recently updated translation that isn't empty, or the most recently updated row
            $winner = $languageRows[0];
            foreach ($languageRows as $row) {
                if (! $this->isEmpty($row->translation)) {
                    $winner = $row;
                    break;
                }
            }

            if ($kept === null) {
                DB::table(Message::TABLE)->insert([
                    'id' => $keptId,
                    'language' => $language,
                    'translation' => $winner->translation,
                    'dateCreated' => $winner->dateCreated,
                    'dateUpdated' => $winner->dateUpdated,
                    'uid' => (string) Str::uuid(),
                ]);
            } elseif ($kept->translation !== $winner->translation) {
                DB::table(Message::TABLE)
                    ->where('id', $keptId)
                    ->where('language', $language)
                    ->update([
                        'translation' => $winner->translation,
                        'dateUpdated' => $winner->dateUpdated,
                    ]);
            }

            foreach ($languageRows as $row) {
                if (! $this->isEmpty($row->translation) && $row->translation !== $winner->translation) {
                    $this->droppedTranslations[] = sprintf(
                        'Merged the duplicates of the "%s" message of the "%s" category into #%d: dropped the %s translation "%s" (#%d, updated on %s), kept "%s".',
                        $sourceMessages[0]->message,
                        $sourceMessages[0]->category,
                        $sourceMessages[0]->id,
                        $language,
                        $row->translation,
                        $row->id,
                        $row->dateUpdated,
                        $winner->translation,
                    );
                }
            }
        }

        foreach (array_chunk($duplicateIds, 500) as $batch) {
            DB::table(Message::TABLE)->whereIn('id', $batch)->delete();
            DB::table(SourceMessage::TABLE)->whereIn('id', $batch)->delete();
        }
    }

    private function isEmpty(?string $translation): bool
    {
        return $translation === null || trim($translation) === '';
    }
};
