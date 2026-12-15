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
use yii\db\Expression;
use yii\db\IntegrityException;

class SourceMessageService extends Component
{
    public function getSourceMessagesArrayByCategory($category)
    {
        $sourceMessages = $this->getSourceMessagesWithTranslations(['s.category' => $category]);

        return array_map(fn($sourceMessage) => [
            'id' => $sourceMessage['id'],
            'dateCreated' => $sourceMessage['dateCreated'],
            'dateUpdated' => $sourceMessage['dateUpdated'],
            'message' => $sourceMessage['message'],
            'languages' => $sourceMessage['languages'],
        ], $sourceMessages);
    }

    /**
     * Returns the number of messages of categories.
     *
     * @param string[] $categories
     * @return array<string, int> By category
     */
    public function getMessageCounts(array $categories): array
    {
        if ($categories === []) {
            return [];
        }

        $counts = (new Query())
            ->select(['category', 'total' => 'COUNT(*)'])
            ->from(SourceMessage::tableName())
            ->where(['category' => $categories])
            ->groupBy(['category'])
            ->pairs();

        return array_combine($categories, array_map(fn(string $category) => (int)($counts[$category] ?? 0), $categories));
    }

    /**
     * Returns the number of empty translations of the messages, by category and language: the ones without a translation, or
     * a blank one.
     *
     * @param string[] $categories
     * @param string[] $languages
     * @param array<string, int>|null $totals The numbers of messages of the categories, when they're already known (see
     * getMessageCounts())
     * @return array<string, array<string, int>> By category and language
     */
    public function getEmptyCounts(array $categories, array $languages, ?array $totals = null): array
    {
        if ($categories === [] || $languages === []) {
            return [];
        }

        $totals ??= $this->getMessageCounts($categories);

        // Not blank like PHP's trim() (e.g. only line breaks): SQL's TRIM() only removes the spaces. The whitespace is removed
        // rather than trimmed, in every database (not NUL: PostgreSQL texts can't contain it), and the length is compared:
        // MySQL's collations can consider other characters equal to '' (e.g. a non-breaking space)
        $params = [];
        $expression = '[[m.translation]]';
        foreach ([' ', "\t", "\n", "\r", "\x0B"] as $i => $character) {
            $expression = "REPLACE($expression, :blank$i, '')";
            $params[":blank$i"] = $character;
        }
        $rows = (new Query())
            ->select(['s.category', 'm.language', 'count' => 'COUNT(*)'])
            ->from(['s' => SourceMessage::tableName()])
            ->innerJoin(['m' => Message::tableName()], '[[m.id]] = [[s.id]]')
            ->where(['s.category' => $categories, 'm.language' => $languages])
            ->andWhere(['not', ['m.translation' => null]])
            ->andWhere(new Expression("LENGTH($expression) > 0", $params))
            ->groupBy(['s.category', 'm.language'])
            ->all();
        $translated = [];
        foreach ($rows as $row) {
            $translated[$row['category']][$row['language']] = (int)$row['count'];
        }

        $counts = [];
        foreach ($categories as $category) {
            foreach ($languages as $language) {
                $counts[$category][$language] = max(0, ($totals[$category] ?? 0) - ($translated[$category][$language] ?? 0));
            }
        }

        return $counts;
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
     * The date updated is the last change of the message or of one of its translations.
     *
     * @return array<int, array{id: int, category: string, message: string, dateCreated: string, dateUpdated: string, languages: array<string, string|null>}>
     */
    private function getSourceMessagesWithTranslations(array $condition = [], bool $allLanguages = false): array
    {
        $query = (new Query())
            ->select(['s.id', 's.category', 's.message', 's.dateCreated', 's.dateUpdated', 'm.language', 'm.translation', 'translationDateUpdated' => 'm.dateUpdated'])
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
                'dateUpdated' => $row['dateUpdated'],
                'languages' => $emptyLanguages,
            ];
            // The dates of the database (Y-m-d H:i:s) compare as strings
            if ($row['translationDateUpdated'] !== null && $row['translationDateUpdated'] > $sourceMessages[$id]['dateUpdated']) {
                $sourceMessages[$id]['dateUpdated'] = $row['translationDateUpdated'];
            }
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
