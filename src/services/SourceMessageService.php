<?php

namespace mutation\translate\services;

use Craft;
use craft\db\Query;
use mutation\translate\helpers\DbHelper;
use mutation\translate\helpers\LocaleHelper;
use mutation\translate\models\Message;
use mutation\translate\models\SourceMessage;
use yii\base\Component;
use yii\db\Exception as DbException;
use yii\db\IntegrityException;

class SourceMessageService extends Component
{
    public function getSourceMessagesArrayByCategory($category)
    {
        $sourceMessages = $this->getSourceMessagesWithTranslations(['s.category' => $category]);

        return array_map(fn($sourceMessage) => [
            'id' => $sourceMessage['id'],
            'dateCreated' => $sourceMessage['dateCreated'],
            'message' => $sourceMessage['message'],
            'languages' => $sourceMessage['languages'],
        ], $sourceMessages);
    }

    public function getAllSourceMessages()
    {
        $sourceMessages = [];
        // Like the previous versions, with the languages that don't have a site anymore
        foreach ($this->getSourceMessagesWithTranslations([], true) as $sourceMessage) {
            foreach ($sourceMessage['languages'] as $language => $translation) {
                $sourceMessages[$language][$sourceMessage['category']][$sourceMessage['message']] = $translation ?? '';
            }
        }

        return $sourceMessages;
    }

    /**
     * Returns the translations of messages in languages and categories (only the existing translation rows, the translation
     * is null when it's empty).
     */
    public function getSourceMessagesByLanguagesAndCategories($languages, $categories)
    {
        $rows = (new Query())
            ->select(['s.message', 's.category', 'm.translation', 'm.language', 'm.dateCreated'])
            ->from(['s' => SourceMessage::tableName()])
            ->innerJoin(['m' => Message::tableName()], 'm.id = s.id')
            ->where(['s.category' => $categories, 'm.language' => $languages])
            ->all();

        return array_map(fn($row) => [
            'key' => $row['message'],
            'message' => $row['translation'],
            'language' => $row['language'],
            'category' => $row['category'],
            'dateCreated' => $row['dateCreated'],
        ], $rows);
    }

    /**
     * Returns the ID of a source message by its exact (case and accent sensitive) message, the oldest one if it was added
     * more than once by a previous version.
     *
     * @internal
     */
    public function getSourceMessageId(string $category, string $message): ?int
    {
        $query = (new Query())
            ->select(['id', 'message'])
            ->from(SourceMessage::tableName())
            ->orderBy(['id' => SORT_ASC]);

        if ($this->hasMessageHashColumn()) {
            // Indexed: comparing the messages reads every message of the category
            $query->where(['messageHash' => SourceMessage::messageHash($category, $message)]);
        } else {
            // Before the migration adding the hash (e.g. a queue job run by the console before `craft up`). Like the previous
            // versions: a binary comparison on MySQL and MariaDB, which compare the strings case and accent insensitively, and
            // fail to compare characters a utf8mb3 table can't contain (e.g. emojis)
            $query->where(['category' => $category, DbHelper::caseSensitiveComparisonString('message') => $message]);
        }

        $rows = $query->all();

        foreach ($rows as $row) {
            if ($row['message'] === $message) {
                return (int)$row['id'];
            }
        }

        return null;
    }

    /**
     * Returns whether the `messageHash` column exists: it's added by a migration, and the console commands can run before it.
     * The table schema is cached by Yii (and refreshed by the migrations altering the table).
     */
    private function hasMessageHashColumn(): bool
    {
        return Craft::$app->getDb()->getTableSchema(SourceMessage::tableName())?->getColumn('messageHash') !== null;
    }

    /**
     * Returns the source message IDs of a category, indexed by message hash (see {@see SourceMessage::hash()}).
     *
     * @return array<string, int>
     *
     * @internal
     */
    public function getSourceMessageIdsByCategory(string $category): array
    {
        $rows = (new Query())
            ->select(['id', 'message'])
            ->from(SourceMessage::tableName())
            ->where(['category' => $category])
            ->orderBy(['id' => SORT_ASC])
            ->all();

        $ids = [];
        foreach ($rows as $row) {
            // The oldest message when it was added more than once
            if ($row['message'] !== null) {
                $ids[SourceMessage::hash($row['message'])] ??= (int)$row['id'];
            }
        }

        return $ids;
    }

    /**
     * Returns the translations of a category, indexed by source message ID and language.
     *
     * @return array<int, array<string, string|null>>
     *
     * @internal
     */
    public function getTranslationsByCategory(string $category): array
    {
        return $this->getTranslations(['s.category' => $category]);
    }

    /**
     * Returns the translations of source messages, indexed by source message ID and language.
     *
     * @param int[] $ids
     * @return array<int, array<string, string|null>>
     *
     * @internal
     */
    public function getTranslationsByIds(array $ids): array
    {
        $translations = [];
        // Small enough for PostgreSQL's limit of parameters per query
        foreach (array_chunk(array_values(array_unique($ids)), 500) as $batch) {
            $translations += $this->getTranslations(['s.id' => $batch]);
        }

        return $translations;
    }

    /**
     * Creates a source message, with a translation row for each site locale (null when it isn't in the languages).
     *
     * Returns null if it couldn't be saved or if it already exists. The database refuses a message already in the category
     * (unique hash), including one added meanwhile by another request: it waits for that request's transaction if it's not
     * complete yet.
     *
     * @param array<string, string|null>|null $languages The translations, indexed by language (the ones of other languages are ignored)
     *
     * @internal
     */
    public function createSourceMessage(string $category, string $message, ?array $languages = null): ?SourceMessage
    {
        if ($category === '' || $message === '') {
            return null;
        }

        // E.g. a template translating a request param with an invalid character: the page is still shown
        if (!DbHelper::canStoreMessage($message)) {
            Craft::warning('The "' . mb_strimwidth(mb_scrub($message), 0, 80, '…') . "\" message of the \"{$category}\" category wasn't added: it isn't valid UTF-8 text, or is too long for the database.", __METHOD__);
            return null;
        }

        if ($this->getSourceMessageId($category, $message) !== null) {
            return null;
        }

        $sourceMessage = new SourceMessage();
        $sourceMessage->category = $category;
        $sourceMessage->message = $message;
        // Saved by the model, the other languages are ignored
        $sourceMessage->languages = array_intersect_key(array_merge($sourceMessage->languages, $languages ?? []), $sourceMessage->languages);

        $db = Craft::$app->getDb();
        $inTransaction = $db->getTransaction() !== null;

        try {
            // In a transaction (or a savepoint), so the current transaction can go on after a refused insert on PostgreSQL
            $saved = $db->transaction(fn() => $sourceMessage->save());
        } catch (IntegrityException $e) {
            // Added meanwhile by another request
            Craft::info("The \"{$message}\" message of the \"{$category}\" category was added by another request: {$e->getMessage()}", __METHOD__);
            return null;
        } catch (DbException $e) {
            // Waited too long for another request adding it (e.g. in a long transaction), or a deadlock: it's added by a later
            // request. Not in a transaction: a deadlock rolls back the whole transaction on MySQL, so it can't go on
            if ($inTransaction || !$this->isLockError($e)) {
                throw $e;
            }
            Craft::warning("The \"{$message}\" message of the \"{$category}\" category wasn't added because of a database deadlock or lock wait timeout with another request adding it. It will be added by a later request: {$e->getMessage()}", __METHOD__);
            return null;
        }

        return $saved ? $sourceMessage : null;
    }

    /**
     * Returns whether a database error is a deadlock or a lock wait timeout.
     */
    private function isLockError(DbException $e): bool
    {
        $sqlState = $e->errorInfo[0] ?? null;
        $driverCode = (int)($e->errorInfo[1] ?? 0);

        // 40001: deadlock (MySQL, MariaDB) or serialization failure, 40P01: deadlock (PostgreSQL), 55P03: lock timeout
        // (PostgreSQL), 1205: lock wait timeout (MySQL, MariaDB)
        return in_array($sqlState, ['40001', '40P01', '55P03'], true) || $driverCode === 1205;
    }

    /**
     * Returns the ID of a source message, creating it if it doesn't exist yet.
     *
     * @internal
     */
    public function getOrCreateSourceMessageId(string $category, string $message, ?bool &$created = null): ?int
    {
        $created = false;

        // Not looked up either: PostgreSQL refuses the invalid UTF-8 text in a query
        if (!DbHelper::canStoreMessage($message)) {
            return null;
        }

        $id = $this->getSourceMessageId($category, $message);
        if ($id !== null) {
            return $id;
        }

        $sourceMessage = $this->createSourceMessage($category, $message);
        if ($sourceMessage !== null) {
            $created = true;
            return $sourceMessage->id;
        }

        return $this->getSourceMessageId($category, $message);
    }

    /**
     * Returns the source messages with their translations in every site language (an empty string without a translation row).
     *
     * @return array<int, array{id: int, category: string, message: string, dateCreated: string, languages: array<string, string|null>}>
     */
    private function getSourceMessagesWithTranslations(array $condition = [], bool $allLanguages = false): array
    {
        $query = (new Query())
            ->select(['s.id', 's.category', 's.message', 's.dateCreated', 'm.language', 'm.translation'])
            ->from(['s' => SourceMessage::tableName()])
            ->leftJoin(['m' => Message::tableName()], 'm.id = s.id')
            ->where($condition)
            ->orderBy(['s.id' => SORT_ASC]);

        $emptyLanguages = array_fill_keys(LocaleHelper::getSiteLocaleIds(), '');
        $sourceMessages = [];
        // In batches: all the rows of a large category at once take about twice the memory of the messages they're merged
        // into. On the same connection, which sees the rows of a transaction.
        foreach ($query->each(1000) as $row) {
            $id = (int)$row['id'];
            $sourceMessages[$id] ??= [
                'id' => $id,
                'category' => $row['category'],
                'message' => $row['message'],
                'dateCreated' => $row['dateCreated'],
                'languages' => $emptyLanguages,
            ];
            if ($row['language'] !== null && ($allLanguages || array_key_exists($row['language'], $emptyLanguages))) {
                $sourceMessages[$id]['languages'][$row['language']] = $row['translation'];
            }
        }

        return array_values($sourceMessages);
    }

    /**
     * Returns translations, indexed by source message ID and language.
     *
     * @return array<int, array<string, string|null>>
     */
    private function getTranslations(array $condition): array
    {
        $rows = (new Query())
            ->select(['m.id', 'm.language', 'm.translation'])
            ->from(['m' => Message::tableName()])
            ->innerJoin(['s' => SourceMessage::tableName()], 'm.id = s.id')
            ->where($condition)
            ->all();

        $translations = [];
        foreach ($rows as $row) {
            $translations[(int)$row['id']][$row['language']] = $row['translation'];
        }

        return $translations;
    }
}
