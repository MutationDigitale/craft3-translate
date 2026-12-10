<?php

namespace mutation\translate\services;

use Craft;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use DateTime;
use mutation\translate\helpers\DbHelper;
use mutation\translate\helpers\LocaleHelper;
use mutation\translate\models\Message;
use mutation\translate\models\Settings;
use mutation\translate\models\SourceMessage;
use mutation\translate\resolvers\StaticMessageResolver;
use mutation\translate\Translate;
use yii\base\Component;
use yii\base\Event;
use yii\base\Exception;
use yii\caching\TagDependency;

class MessagesService extends Component
{
    public const EVENT_AFTER_ADD_MESSAGE = 'afterAddMessage';
    public const EVENT_AFTER_SAVE_MESSAGES = 'afterSaveMessages';
    public const EVENT_AFTER_DELETE_MESSAGES = 'afterDeleteMessages';

    /**
     * The rows written per query: small enough for PostgreSQL's limit of parameters per query.
     */
    private const BATCH_SIZE = 500;

    public function addMessage($message, $category, $languages = null)
    {
        // Null if it already exists or couldn't be saved
        $sourceMessage = Translate::getInstance()->sourceMessage->createSourceMessage($category, $message, $languages);

        if ($sourceMessage) {
            $this->invalidateCaches();
            $this->trigger(self::EVENT_AFTER_ADD_MESSAGE, new Event());

            return $sourceMessage;
        }

        return null;
    }

    /**
     * Saves translations, indexed by language and source message ID.
     *
     * @return array Always empty, like the previous versions
     * @deprecated in 4.3.0. {@see saveTranslations()} should be used instead, it returns whether all the translations were saved.
     */
    public function saveMessages($translations)
    {
        Craft::$app->getDeprecator()->log(__METHOD__, '`MessagesService::saveMessages()` has been deprecated. Use `saveTranslations()` instead, which returns whether all the translations were saved.');

        $this->saveTranslations($translations);

        return [];
    }

    /**
     * Saves translations, indexed by language and source message ID.
     *
     * Returns whether all the translations were saved: the ones of other languages or messages that don't exist are skipped.
     */
    public function saveTranslations($translations): bool
    {
        $siteLocaleIds = LocaleHelper::getSiteLocaleIds();
        $success = true;

        $rows = [];
        foreach ($translations as $localeId => $item) {
            if (!in_array($localeId, $siteLocaleIds, true) || !is_array($item)) {
                $success = false;
                continue;
            }

            foreach ($item as $id => $translation) {
                if (filter_var($id, FILTER_VALIDATE_INT) === false || ($translation !== null && !is_scalar($translation))) {
                    $success = false;
                    continue;
                }

                $rows[] = [
                    'id' => (int)$id,
                    'language' => $localeId,
                    'translation' => Message::normalizeTranslation($translation),
                ];
            }
        }

        $existingIds = array_flip(array_map('intval', SourceMessage::find()
            ->select(['id'])
            ->where(['id' => array_unique(array_column($rows, 'id'))])
            ->column()));
        $existingRows = array_filter($rows, fn($row) => isset($existingIds[$row['id']]));
        if (count($existingRows) < count($rows)) {
            $success = false;
        }

        // In batches: one query per translation takes about 0.2 ms each
        Craft::$app->getDb()->transaction(function() use ($existingRows) {
            foreach (array_chunk(array_values($existingRows), self::BATCH_SIZE) as $batch) {
                $this->upsertTranslations($batch);
            }
        });

        $this->invalidateCaches();
        $this->trigger(self::EVENT_AFTER_SAVE_MESSAGES, new Event());

        return $success;
    }

    /**
     * Saves translations of a language only where they're still empty: not the ones saved meanwhile by someone else. The
     * source messages that don't exist anymore are skipped.
     *
     * @param array<int, string> $translations Indexed by source message ID
     * @return int[] The IDs of the saved translations
     */
    public function fillEmptyTranslations(string $language, array $translations): array
    {
        $rows = [];
        foreach ($translations as $id => $translation) {
            $translation = Message::normalizeTranslation($translation);
            if ($translation !== null) {
                $rows[] = ['id' => (int)$id, 'language' => $language, 'translation' => $translation];
            }
        }
        if ($rows === []) {
            return [];
        }

        $saved = Craft::$app->getDb()->transaction(fn() => $this->fillEmptyRows($rows));
        if ($saved !== []) {
            $this->invalidateCaches();
            $this->trigger(self::EVENT_AFTER_SAVE_MESSAGES, new Event());
        }

        return array_values(array_unique(array_column($saved, 'id')));
    }

    /**
     * Adds or updates messages and their translations in a category.
     *
     * @param array $messages A list of `['message' => string, 'languages' => [language => translation]]`
     * @param bool $overwrite Whether existing translations should be replaced, or only the empty ones filled
     * @return array{created: int, added: int, updated: int} The number of source messages created, and translations added and updated
     */
    public function importMessages(string $category, array $messages, bool $overwrite = true): array
    {
        $sourceMessageService = Translate::getInstance()->sourceMessage;

        // When a message is in the list more than once (e.g. twice in a CSV file), its last translations win
        $messagesByHash = [];
        foreach ($messages as $item) {
            $message = (string)$item['message'];
            if (trim($message) === '') {
                continue;
            }

            $hash = SourceMessage::hash($message);
            $messagesByHash[$hash] = [
                'message' => $message,
                'languages' => array_merge($messagesByHash[$hash]['languages'] ?? [], $item['languages']),
            ];
        }

        // A single transaction, rolled back even when PHP stops (e.g. on a timeout)
        $counts = Craft::$app->getDb()->transaction(fn() => $this->importInTransaction($category, $messagesByHash, $overwrite));

        if (array_sum($counts) > 0) {
            $this->invalidateCaches();
            $this->trigger(self::EVENT_AFTER_SAVE_MESSAGES, new Event());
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
        $sourceMessageService = Translate::getInstance()->sourceMessage;
        $siteLocaleIds = LocaleHelper::getSiteLocaleIds();

        $ids = $sourceMessageService->getSourceMessageIdsByCategory($category);
        $existingTranslations = $sourceMessageService->getTranslationsByCategory($category);

        $counts = ['created' => 0, 'added' => 0, 'updated' => 0];

        $newMessages = array_diff_key($messagesByHash, $ids);
        if (!empty($newMessages)) {
            // The messages added meanwhile by other requests are updated like the existing ones
            $foundIds = $this->insertSourceMessages($category, $newMessages, $siteLocaleIds, $counts);
            if (!empty($foundIds)) {
                $ids += $foundIds;
                $existingTranslations += $this->getCurrentTranslations(array_values($foundIds));
            }
        }

        $rows = [];
        foreach (array_intersect_key($messagesByHash, $ids) as $hash => $item) {
            $id = $ids[$hash];

            foreach ($item['languages'] as $language => $translation) {
                if (!in_array($language, $siteLocaleIds, true)) {
                    continue;
                }

                $translation = Message::normalizeTranslation($translation);
                $currentTranslation = Message::normalizeTranslation($existingTranslations[$id][$language] ?? null);

                if ($currentTranslation === $translation || (!$overwrite && $currentTranslation !== null)) {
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
     * Saves translation rows (`id`, `language`, `translation`) only where they're still empty, in the current transaction:
     * the rows are locked until it ends, so a translation saved meanwhile is either read here or waits. Returns the saved
     * rows.
     */
    private function fillEmptyRows(array $rows): array
    {
        // Not the translations too long for the database: MySQL would cut them when inserting a row (`INSERT IGNORE`), and
        // report them saved
        $rows = array_values(array_filter($rows, function(array $row) {
            if (DbHelper::canStoreTranslation((string)$row['translation'])) {
                return true;
            }
            Craft::warning("Skipped the {$row['language']} translation of the message {$row['id']}: it's too long for the database.", __METHOD__);

            return false;
        }));

        $db = Craft::$app->getDb();
        $saved = [];
        foreach (array_chunk($rows, self::BATCH_SIZE) as $batch) {
            $command = (new Query())
                ->select(['id', 'language', 'translation'])
                ->from(Message::tableName())
                ->where(['id' => array_values(array_unique(array_column($batch, 'id')))])
                ->andWhere(['language' => array_values(array_unique(array_column($batch, 'language')))])
                ->createCommand($db);
            $current = [];
            foreach ($db->createCommand($command->getSql() . ' FOR UPDATE', $command->params)->queryAll() as $row) {
                $current[(int)$row['id']][$row['language']] = $row['translation'];
            }

            $updates = [];
            $inserts = [];
            foreach ($batch as $row) {
                if (!array_key_exists($row['language'], $current[$row['id']] ?? [])) {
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
                $existingIds = array_flip(array_map('intval', (new Query())
                    ->select(['id'])
                    ->from(SourceMessage::tableName())
                    ->where(['id' => array_values(array_unique(array_column($inserts, 'id')))])
                    ->column()));
                $now = Db::prepareDateForDb(new DateTime());
                foreach ($inserts as $row) {
                    if (!isset($existingIds[$row['id']])) {
                        continue;
                    }
                    $inserted = $this->batchInsertSkippingDuplicates(Message::tableName(), ['id', 'language', 'translation', 'dateCreated', 'dateUpdated', 'uid'], [
                        [$row['id'], $row['language'], $row['translation'], $now, $now, StringHelper::UUID()],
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
     * Inserts or updates translation rows (`id`, `language`, `translation`) in one query, like `Db::upsert()` for each row:
     * the new rows get their dates and a uid, the updated ones their `dateUpdated`.
     */
    private function upsertTranslations(array $rows): void
    {
        if ($rows === []) {
            return;
        }

        $db = Craft::$app->getDb();
        $now = Db::prepareDateForDb(new DateTime());
        $values = array_map(fn(array $row) => [$row['id'], $row['language'], $row['translation'], $now, $now, StringHelper::UUID()], $rows);
        $params = [];
        $sql = $db->getQueryBuilder()->batchInsert(Message::tableName(), ['id', 'language', 'translation', 'dateCreated', 'dateUpdated', 'uid'], $values, $params);
        $sql .= $db->getIsPgsql()
            ? ' ON CONFLICT ([[id]], [[language]]) DO UPDATE SET [[translation]] = EXCLUDED.[[translation]], [[dateUpdated]] = EXCLUDED.[[dateUpdated]]'
            : ' ON DUPLICATE KEY UPDATE [[translation]] = VALUES([[translation]]), [[dateUpdated]] = VALUES([[dateUpdated]])';
        $db->createCommand($sql, $params)->execute();
    }

    /**
     * Inserts the new source messages of an import, with a translation row for each site locale (null without a translation),
     * like the ones added one at a time. In batches: saving them one by one takes about 2 ms per message.
     *
     * The messages added meanwhile by other requests are skipped by the database (unique hash).
     *
     * @param array<string, array{message: string, languages: array}> $newMessages Indexed by hash
     * @return array<string, int> The IDs of the messages added meanwhile by other requests, indexed by hash
     */
    private function insertSourceMessages(string $category, array $newMessages, array $siteLocaleIds, array &$counts): array
    {
        // Small enough for PostgreSQL's limit of parameters per query
        $batchSize = 500;
        $now = Db::prepareDateForDb(new DateTime());

        // Each row gets its own uid, to know which rows the import inserted
        $uids = [];
        foreach (array_chunk($newMessages, $batchSize, true) as $batch) {
            $rows = [];
            foreach ($batch as $hash => $item) {
                $uids[$hash] = StringHelper::UUID();
                $rows[] = [$category, $item['message'], $now, $now, $uids[$hash]];
            }
            $this->batchInsertSkippingDuplicates(SourceMessage::tableName(), ['category', 'message', 'dateCreated', 'dateUpdated', 'uid'], $rows);
        }

        // The rows the import inserted, found by their uid (the category's index is used to find them)
        $hashesByUid = array_flip($uids);
        $createdIds = [];
        $rows = (new Query())
            ->select(['id', 'uid'])
            ->from(SourceMessage::tableName())
            ->where(['category' => $category])
            ->all();
        foreach ($rows as $row) {
            if (isset($hashesByUid[$row['uid']])) {
                $createdIds[$hashesByUid[$row['uid']]] = (int)$row['id'];
            }
        }

        $foundIds = $this->findSourceMessagesAddedMeanwhile($category, array_diff_key($newMessages, $createdIds));

        $rows = [];
        foreach ($createdIds as $hash => $id) {
            $counts['created']++;
            foreach ($siteLocaleIds as $language) {
                $translation = Message::normalizeTranslation($newMessages[$hash]['languages'][$language] ?? null);
                $rows[] = [$id, $language, $translation];
                if ($translation !== null) {
                    $counts['added']++;
                }
            }
        }

        foreach (array_chunk($rows, $batchSize) as $batch) {
            Db::batchInsert(Message::tableName(), ['id', 'language', 'translation'], $batch);
        }

        return $foundIds;
    }

    /**
     * Returns the IDs of the messages of an import that the database skipped, because other requests added them meanwhile.
     *
     * @param array<string, array{message: string, languages: array}> $messages Indexed by hash
     * @return array<string, int> Indexed by hash
     * @throws Exception if a message can't be found
     */
    private function findSourceMessagesAddedMeanwhile(string $category, array $messages): array
    {
        if (empty($messages)) {
            return [];
        }

        $ids = [];

        foreach (array_chunk($messages, 500, true) as $batch) {
            $hashes = [];
            foreach ($batch as $hash => $item) {
                $hashes[SourceMessage::messageHash($category, $item['message'])] = $hash;
            }

            $rows = $this->queryCommittedRows((new Query())
                ->select(['id', 'messageHash'])
                ->from(SourceMessage::tableName())
                ->where(['messageHash' => array_keys($hashes)]));

            foreach ($rows as $row) {
                $ids[$hashes[$row['messageHash']]] = (int)$row['id'];
            }
        }

        $missing = array_diff_key($messages, $ids);
        if (!empty($missing)) {
            throw new Exception(sprintf('The "%s" message of the "%s" category could not be imported.', reset($missing)['message'], $category));
        }

        return $ids;
    }

    /**
     * Returns the current translations of source messages added meanwhile by other requests, indexed by ID and language.
     *
     * @param int[] $sourceMessageIds
     * @return array<int, array<string, string|null>>
     */
    private function getCurrentTranslations(array $sourceMessageIds): array
    {
        $translations = [];

        foreach (array_chunk($sourceMessageIds, 500) as $batch) {
            $rows = $this->queryCommittedRows((new Query())
                ->select(['id', 'language', 'translation'])
                ->from(Message::tableName())
                ->where(['id' => $batch]));

            foreach ($rows as $row) {
                $translations[(int)$row['id']][$row['language']] = $row['translation'];
            }
        }

        return $translations;
    }

    /**
     * Returns the rows of a query including the ones committed by other requests during the current transaction: a locking
     * read on MySQL and MariaDB, whose plain reads return the transaction's snapshot.
     */
    private function queryCommittedRows(Query $query): array
    {
        $db = Craft::$app->getDb();
        $command = $query->createCommand($db);
        $sql = $command->getSql() . ($db->getIsMysql() ? ' LOCK IN SHARE MODE' : '');

        return $db->createCommand($sql, $command->params)->queryAll();
    }

    /**
     * Inserts rows, skipping the ones that would duplicate a unique key.
     */
    private function batchInsertSkippingDuplicates(string $table, array $columns, array $rows): int
    {
        $db = Craft::$app->getDb();
        $params = [];
        $sql = $db->getQueryBuilder()->batchInsert($table, $columns, $rows, $params);
        $sql .= $db->getIsPgsql() ? ' ON CONFLICT DO NOTHING' : ' ON DUPLICATE KEY UPDATE [[id]] = [[id]]';

        return $db->createCommand($sql, $params)->execute();
    }

    public function deleteMessages($sourceMessageIds)
    {
        $this->delete(['id' => $sourceMessageIds]);
    }

    public function deleteAllMessages()
    {
        $this->delete(null);
    }

    /**
     * Invalidates the cached GraphQL results, all of them or only the `staticMessages` ones (see the `gqlCacheInvalidation`
     * setting).
     *
     * @internal
     */
    public function invalidateCaches()
    {
        if (Translate::getInstance()->settings->gqlCacheInvalidation === Settings::GQL_CACHE_INVALIDATION_STATIC_MESSAGES) {
            $this->invalidateStaticMessagesCaches();
            return;
        }

        // Every result: the other queries can also output translations (e.g. a Twig template rendered by a field)
        Craft::$app->getGql()->invalidateCaches();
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
        TagDependency::invalidate(Craft::$app->getCache(), StaticMessageResolver::CACHE_TAG);
    }

    private function delete(?array $condition)
    {
        Craft::$app->getDb()->transaction(function() use ($condition) {
            Message::deleteAll($condition);
            SourceMessage::deleteAll($condition);
        });

        $this->invalidateCaches();
        $this->trigger(self::EVENT_AFTER_DELETE_MESSAGES, new Event());
    }
}
