<?php

namespace mutation\translate\services;

use Closure;
use CraftCms\Cms\Support\Facades\Gql;
use CraftCms\DependencyAwareCache\Dependency\TagDependency;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use mutation\translate\events\MessageAdded;
use mutation\translate\events\MessagesDeleted;
use mutation\translate\events\MessagesSaved;
use mutation\translate\gql\StaticMessagesQuery;
use mutation\translate\helpers\DbHelper;
use mutation\translate\helpers\LocaleHelper;
use mutation\translate\models\Message;
use mutation\translate\models\Settings;
use mutation\translate\models\SourceMessage;
use RuntimeException;

use function CraftCms\Cms\t;

class MessagesService
{
    /**
     * Small enough for PostgreSQL's limit of parameters per query.
     */
    private const BATCH_SIZE = 500;

    private bool $deferringCacheInvalidation = false;

    private bool $cacheInvalidationDeferred = false;

    public function __construct(
        private readonly SourceMessageService $sourceMessageService,
        private readonly DbMessageReader $reader,
        private readonly Settings $settings,
    ) {}

    public function addMessage(string $message, string $category, ?array $languages = null): ?SourceMessage
    {
        // Null if it already exists or couldn't be saved
        $sourceMessage = $this->sourceMessageService->createSourceMessage($category, $message, $languages);

        if ($sourceMessage) {
            $this->invalidateCaches();
            event(new MessageAdded($sourceMessage));

            return $sourceMessage;
        }

        return null;
    }

    /**
     * Saves translations, indexed by language and source message ID.
     *
     * Returns whether all the translations were saved: the ones of other languages or messages that don't exist are skipped.
     */
    public function saveTranslations(array $translations): bool
    {
        $siteLocaleIds = LocaleHelper::getSiteLocaleIds();
        $success = true;

        $rows = [];
        foreach ($translations as $localeId => $item) {
            if (! in_array($localeId, $siteLocaleIds, true) || ! is_array($item)) {
                $success = false;

                continue;
            }

            foreach ($item as $id => $translation) {
                if (filter_var($id, FILTER_VALIDATE_INT) === false || ($translation !== null && ! is_scalar($translation))) {
                    $success = false;

                    continue;
                }

                $rows[] = [
                    'id' => (int) $id,
                    'language' => $localeId,
                    'translation' => Message::normalizeTranslation($translation),
                ];
            }
        }

        $existingIds = $this->sourceMessageService->getCategoriesByIds(array_column($rows, 'id'));
        $existingRows = array_filter($rows, fn ($row) => array_key_exists($row['id'], $existingIds));
        if (count($existingRows) < count($rows)) {
            $success = false;
        }

        DB::transaction(function () use ($existingRows) {
            foreach (array_chunk($existingRows, self::BATCH_SIZE) as $batch) {
                $this->upsertTranslations($batch);
            }
        });

        $this->invalidateCaches();
        event(new MessagesSaved);

        return $success;
    }

    /**
     * Saves translations of a language only where they're still empty: not the ones saved meanwhile by someone else (e.g.
     * while an AI was translating them). The source messages that don't exist anymore are skipped.
     *
     * @param  array<int, string>  $translations  Indexed by source message ID
     * @return int[] The IDs of the saved translations
     */
    public function fillEmptyTranslations(string $language, array $translations): array
    {
        $rows = [];
        foreach ($translations as $id => $translation) {
            $translation = Message::normalizeTranslation($translation);
            if ($translation !== null) {
                $rows[] = ['id' => (int) $id, 'language' => $language, 'translation' => $translation];
            }
        }
        if ($rows === []) {
            return [];
        }

        $saved = DB::transaction(fn () => $this->fillEmptyRows($rows));
        if ($saved !== []) {
            $this->invalidateCaches();
            event(new MessagesSaved);
        }

        return array_values(array_unique(array_column($saved, 'id')));
    }

    /**
     * Saves translation rows (`id`, `language`, `translation`) only where they're still empty, in a transaction: the rows are
     * locked until it ends, so a translation saved meanwhile is either read here or waits. Returns the saved rows.
     */
    private function fillEmptyRows(array $rows): array
    {
        // Not the translations too long for the database: MySQL would cut them when inserting a row (`INSERT IGNORE`), and
        // report them saved
        $rows = array_filter($rows, function (array $row) {
            if (DbHelper::canStoreTranslation((string) $row['translation'])) {
                return true;
            }
            Log::warning("Skipped the {$row['language']} translation of the message {$row['id']}: it's too long for the database.");

            return false;
        });

        $saved = [];
        foreach (array_chunk($rows, self::BATCH_SIZE) as $batch) {
            $current = [];
            $found = DB::table(Message::TABLE)
                ->whereIn('id', array_unique(array_column($batch, 'id')))
                ->whereIn('language', array_unique(array_column($batch, 'language')))
                ->lockForUpdate()
                ->get(['id', 'language', 'translation']);
            foreach ($found as $row) {
                $current[(int) $row->id][$row->language] = $row->translation;
            }

            $updates = [];
            $inserts = [];
            foreach ($batch as $row) {
                if (! array_key_exists($row['language'], $current[$row['id']] ?? [])) {
                    $inserts[] = $row;
                } elseif (Message::normalizeTranslation($current[$row['id']][$row['language']]) === null) {
                    $updates[] = $row;
                }
            }
            $this->upsertTranslations($updates);
            $saved = [...$saved, ...$updates];

            // Without a row yet (e.g. a site added since): only for the messages that still exist, and not over a row added
            // meanwhile
            if ($inserts !== []) {
                $existingIds = $this->sourceMessageService->getCategoriesByIds(array_column($inserts, 'id'));
                $inserts = array_values(array_filter($inserts, fn ($row) => array_key_exists($row['id'], $existingIds)));
                $now = now('UTC')->format('Y-m-d H:i:s');
                foreach ($inserts as $row) {
                    $inserted = DB::table(Message::TABLE)->insertOrIgnore($row + [
                        'dateCreated' => $now,
                        'dateUpdated' => $now,
                        'uid' => (string) Str::uuid(),
                    ]);
                    if ($inserted > 0) {
                        $saved[] = $row;
                    }
                }
            }
        }

        return $saved;
    }

    /**
     * Adds or updates messages and their translations in a category.
     *
     * @param  array  $messages  A list of `['message' => string, 'languages' => [language => translation]]`
     * @param  bool  $overwrite  Whether existing translations should be replaced, or only the empty ones filled
     * @return array{created: int, added: int, updated: int} The number of source messages created, and translations added and updated
     *
     * @throws InvalidArgumentException if a message is too long for the database
     */
    public function importMessages(string $category, array $messages, bool $overwrite = true): array
    {
        // When a message is in the list more than once (e.g. twice in a CSV file), its last translations win
        $messagesByHash = [];
        foreach ($messages as $item) {
            $message = (string) $item['message'];
            if (trim($message) === '') {
                continue;
            }

            // MySQL and MariaDB would cut them: the new messages are inserted with INSERT IGNORE, to skip the ones other
            // requests add meanwhile (e.g. "Caf\xE9" of a Latin-1 PHP file would be saved as "Caf")
            $invalidTranslations = array_filter($item['languages'], fn ($translation) => is_string($translation) && ! mb_check_encoding($translation, 'UTF-8'));
            if (! mb_check_encoding($message, 'UTF-8') || $invalidTranslations !== []) {
                throw new InvalidArgumentException(t('The key “{key}” or one of its translations isn’t valid UTF-8 text: save the file as UTF-8.', [
                    'key' => mb_strimwidth(mb_scrub($message), 0, 80, '…'),
                ], 'translations-admin'));
            }
            if (! DbHelper::canStoreMessage($message)) {
                throw new InvalidArgumentException(t('The key “{key}” is too long: the database can save at most {max, number} bytes.', [
                    'key' => mb_strimwidth($message, 0, 80, '…'),
                    'max' => DbHelper::MYSQL_TEXT_MAX_BYTES,
                ], 'translations-admin'));
            }

            $hash = SourceMessage::hash($message);
            $messagesByHash[$hash] = [
                'message' => $message,
                'languages' => array_merge($messagesByHash[$hash]['languages'] ?? [], $item['languages']),
            ];
        }

        // A single transaction, rolled back even when PHP stops (e.g. on a timeout)
        $counts = DB::transaction(fn () => $this->importInTransaction($category, $messagesByHash, $overwrite));

        if (array_sum($counts) > 0) {
            $this->invalidateCaches();
            event(new MessagesSaved);
        }

        return $counts;
    }

    /**
     * Creates the source messages and saves the translations of an import.
     *
     * @return array{created: int, added: int, updated: int}
     */
    private function importInTransaction(string $category, array $messagesByHash, bool $overwrite): array
    {
        $siteLocaleIds = LocaleHelper::getSiteLocaleIds();

        $ids = $this->sourceMessageService->getSourceMessageIdsByCategory($category);
        $existingTranslations = $this->sourceMessageService->getTranslationsByCategory($category);

        $counts = ['created' => 0, 'added' => 0, 'updated' => 0];

        $newMessages = array_diff_key($messagesByHash, $ids);
        if (! empty($newMessages)) {
            // The messages added meanwhile by other requests are updated like the existing ones
            $foundIds = $this->insertSourceMessages($category, $newMessages, $siteLocaleIds, $counts);
            if (! empty($foundIds)) {
                $ids += $foundIds;
                $existingTranslations += $this->getCurrentTranslations(array_values($foundIds));
            }
        }

        $rows = [];
        foreach (array_intersect_key($messagesByHash, $ids) as $hash => $item) {
            $id = $ids[$hash];

            foreach ($item['languages'] as $language => $translation) {
                if (! in_array($language, $siteLocaleIds, true)) {
                    continue;
                }

                $translation = Message::normalizeTranslation($translation);
                $currentTranslation = Message::normalizeTranslation($existingTranslations[$id][$language] ?? null);

                if ($currentTranslation === $translation || (! $overwrite && $currentTranslation !== null)) {
                    continue;
                }

                $rows[] = ['id' => $id, 'language' => $language, 'translation' => $translation];
                $counts[$currentTranslation === null ? 'added' : 'updated']++;
            }
        }

        if ($overwrite) {
            foreach (array_chunk($rows, self::BATCH_SIZE) as $batch) {
                $this->upsertTranslations($batch);
            }
        } else {
            // Only the translations still empty: not the ones saved meanwhile (all of them were counted as added, see above)
            $counts['added'] -= count($rows) - count($this->fillEmptyRows($rows));
        }

        return $counts;
    }

    /**
     * Inserts or updates translation rows (`id`, `language`, `translation`).
     */
    private function upsertTranslations(array $rows): void
    {
        if ($rows === []) {
            return;
        }

        $now = now('UTC')->format('Y-m-d H:i:s');
        $values = array_map(fn ($row) => $row + [
            'dateCreated' => $now,
            'dateUpdated' => $now,
            'uid' => (string) Str::uuid(),
        ], $rows);

        DB::table(Message::TABLE)->upsert($values, ['id', 'language'], ['translation', 'dateUpdated']);
    }

    /**
     * Inserts the new source messages of an import, with a translation row for each site locale (null without a translation),
     * like the ones added one at a time. In batches: saving them one by one takes about 2 ms per message.
     *
     * The messages added meanwhile by other requests are skipped by the database (unique hash).
     *
     * @param  array<string, array{message: string, languages: array}>  $newMessages  Indexed by hash
     * @return array<string, int> The IDs of the messages added meanwhile by other requests, indexed by hash
     */
    private function insertSourceMessages(string $category, array $newMessages, array $siteLocaleIds, array &$counts): array
    {
        $now = now('UTC')->format('Y-m-d H:i:s');

        // Each row gets its own uid, to know which rows the import inserted
        $uids = [];
        foreach (array_chunk($newMessages, self::BATCH_SIZE, true) as $batch) {
            $rows = [];
            foreach ($batch as $hash => $item) {
                $uids[$hash] = (string) Str::uuid();
                $rows[] = [
                    'category' => $category,
                    'message' => $item['message'],
                    'dateCreated' => $now,
                    'dateUpdated' => $now,
                    'uid' => $uids[$hash],
                ];
            }
            DB::table(SourceMessage::TABLE)->insertOrIgnore($rows);
        }

        // The rows the import inserted, found by their uid (the category's index is used to find them)
        $hashesByUid = array_flip($uids);
        $createdIds = [];
        foreach (DB::table(SourceMessage::TABLE)->where('category', $category)->get(['id', 'uid']) as $row) {
            if (isset($hashesByUid[$row->uid])) {
                $createdIds[$hashesByUid[$row->uid]] = (int) $row->id;
            }
        }

        $foundIds = $this->findSourceMessagesAddedMeanwhile($category, array_diff_key($newMessages, $createdIds));

        $rows = [];
        foreach ($createdIds as $hash => $id) {
            $counts['created']++;
            foreach ($siteLocaleIds as $language) {
                $translation = Message::normalizeTranslation($newMessages[$hash]['languages'][$language] ?? null);
                $rows[] = [
                    'id' => $id,
                    'language' => $language,
                    'translation' => $translation,
                    'dateCreated' => $now,
                    'dateUpdated' => $now,
                    'uid' => (string) Str::uuid(),
                ];
                if ($translation !== null) {
                    $counts['added']++;
                }
            }
        }

        foreach (array_chunk($rows, self::BATCH_SIZE) as $batch) {
            DB::table(Message::TABLE)->insert($batch);
        }

        return $foundIds;
    }

    /**
     * Returns the IDs of the messages of an import that the database skipped, because other requests added them meanwhile.
     *
     * @param  array<string, array{message: string, languages: array}>  $messages  Indexed by hash
     * @return array<string, int> Indexed by hash
     *
     * @throws RuntimeException if a message can't be found
     */
    private function findSourceMessagesAddedMeanwhile(string $category, array $messages): array
    {
        if (empty($messages)) {
            return [];
        }

        $ids = [];

        foreach (array_chunk($messages, self::BATCH_SIZE, true) as $batch) {
            $hashes = [];
            foreach ($batch as $hash => $item) {
                $hashes[SourceMessage::messageHash($category, $item['message'])] = $hash;
            }

            $rows = $this->committedRows(DB::table(SourceMessage::TABLE)
                ->whereIn('messageHash', array_keys($hashes)), ['id', 'messageHash']);

            foreach ($rows as $row) {
                $ids[$hashes[$row->messageHash]] = (int) $row->id;
            }
        }

        $missing = array_diff_key($messages, $ids);
        if (! empty($missing)) {
            throw new RuntimeException(sprintf('The "%s" message of the "%s" category could not be imported.', reset($missing)['message'], $category));
        }

        return $ids;
    }

    /**
     * Returns the current translations of source messages added meanwhile by other requests, indexed by ID and language.
     *
     * @param  int[]  $sourceMessageIds
     * @return array<int, array<string, string|null>>
     */
    private function getCurrentTranslations(array $sourceMessageIds): array
    {
        $translations = [];

        foreach (array_chunk($sourceMessageIds, self::BATCH_SIZE) as $batch) {
            $rows = $this->committedRows(DB::table(Message::TABLE)->whereIn('id', $batch), ['id', 'language', 'translation']);

            foreach ($rows as $row) {
                $translations[(int) $row->id][$row->language] = $row->translation;
            }
        }

        return $translations;
    }

    /**
     * Returns the rows of a query including the ones committed by other requests during the current transaction: a locking
     * read on MySQL and MariaDB, whose plain reads return the transaction's snapshot.
     */
    private function committedRows(Builder $query, array $columns): iterable
    {
        if (DbHelper::isMysql($query->getConnection())) {
            $query->sharedLock();
        }

        return $query->get($columns);
    }

    /**
     * @param  int[]  $sourceMessageIds
     */
    /**
     * @param  int|int[]  $sourceMessageIds
     */
    public function deleteMessages(int|array $sourceMessageIds): void
    {
        $this->delete(array_map('intval', (array) $sourceMessageIds));
    }

    public function deleteAllMessages(): void
    {
        $this->delete(null);
    }

    /**
     * Runs a callback that saves translations several times (e.g. the batches of a translation with AI), and invalidates the
     * cached GraphQL results once, after it, rather than after each save.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     *
     * @internal
     */
    public function deferCacheInvalidation(Closure $callback): mixed
    {
        if ($this->deferringCacheInvalidation) {
            return $callback();
        }

        $this->deferringCacheInvalidation = true;
        $this->cacheInvalidationDeferred = false;
        try {
            return $callback();
        } finally {
            $this->deferringCacheInvalidation = false;
            if ($this->cacheInvalidationDeferred) {
                $this->invalidateCaches();
            }
        }
    }

    /**
     * Invalidates the cached GraphQL results, all of them or only the `staticMessages` ones (see the `gqlCacheInvalidation`
     * setting).
     *
     * @internal
     */
    public function invalidateCaches(): void
    {
        $this->reader->reset();
        if ($this->deferringCacheInvalidation) {
            $this->cacheInvalidationDeferred = true;

            return;
        }

        if ($this->settings->gqlCacheInvalidation === Settings::GQL_CACHE_INVALIDATION_STATIC_MESSAGES) {
            $this->invalidateStaticMessagesCaches();

            return;
        }

        // Every result: the other queries can also output translations (e.g. a Twig template rendered by a field)
        Gql::invalidateCaches();
    }

    /**
     * Invalidates only the cached GraphQL results with a `staticMessages` query, whatever the `gqlCacheInvalidation` setting.
     *
     * For the messages added without a translation (e.g. the missing translations added when the pages are visited): they
     * translate to the message itself like before, so only the `staticMessages` results change (they list the new key).
     *
     * @internal
     */
    public function invalidateStaticMessagesCaches(): void
    {
        // Tagged by the resolver
        TagDependency::invalidate(StaticMessagesQuery::CACHE_TAG);
    }

    /**
     * @param  int[]|null  $ids  The source message IDs, or null for all of them
     */
    private function delete(?array $ids): void
    {
        DB::transaction(function () use ($ids) {
            if ($ids === null) {
                DB::table(Message::TABLE)->delete();
                DB::table(SourceMessage::TABLE)->delete();

                return;
            }

            foreach (array_chunk($ids, self::BATCH_SIZE) as $batch) {
                DB::table(Message::TABLE)->whereIn('id', $batch)->delete();
                DB::table(SourceMessage::TABLE)->whereIn('id', $batch)->delete();
            }
        });

        $this->invalidateCaches();
        event(new MessagesDeleted);
    }
}
