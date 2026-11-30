<?php

namespace mutation\translate\migrations;

use Craft;
use craft\db\Migration;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use mutation\translate\helpers\DbHelper;
use mutation\translate\Translate;
use yii\db\Expression;

/**
 * Adds a unique hash of the category and the message to the source messages, so the database prevents adding the same
 * message twice to a category. The duplicates added by the previous versions are merged into the oldest one first.
 */
class m261130_000000_add_message_hash extends Migration
{
    /**
     * @var string[] The translations dropped by the merge
     */
    private array $droppedTranslations = [];

    /**
     * @inheritdoc
     */
    public function safeUp()
    {
        // On PostgreSQL, no message can be added until the unique index exists (the reads go on). MySQL and MariaDB can't
        // lock the table across the statements altering it: if a duplicate is added meanwhile, creating the index fails, and
        // running the migration again merges it
        if ($this->db->getIsPgsql()) {
            $this->execute('LOCK TABLE {{%source_message}} IN SHARE ROW EXCLUSIVE MODE');
        }

        // Merged before altering the table, so the merge is done in the migration transaction (MySQL and MariaDB commit the
        // transaction on the first statement altering a table)
        $merged = $this->mergeDuplicates();

        foreach ($this->droppedTranslations as $message) {
            Craft::warning($message, __METHOD__);
            echo "    > {$message}\n";
        }
        if ($merged > 0) {
            $dropped = count($this->droppedTranslations);
            echo "    > merged {$merged} duplicate source message(s), {$dropped} different translation(s) were dropped (listed above and in the logs)\n";
        }

        if (!$this->db->columnExists('{{%source_message}}', 'messageHash')) {
            $this->addColumn('{{%source_message}}', 'messageHash', DbHelper::messageHashColumnType($this->db));
        }

        $this->createIndexIfMissing('{{%source_message}}', ['messageHash'], true);

        // The merged translations may differ from the cached ones
        if ($merged > 0) {
            Translate::getInstance()?->messages->invalidateCaches();
        }

        return true;
    }

    /**
     * @inheritdoc
     */
    public function safeDown()
    {
        $index = Db::findIndex('{{%source_message}}', ['messageHash'], true, $this->db);
        if ($index !== null) {
            $this->dropIndex($index, '{{%source_message}}');
        }
        if ($this->db->columnExists('{{%source_message}}', 'messageHash')) {
            $this->dropColumn('{{%source_message}}', 'messageHash');
        }

        return true;
    }

    /**
     * Merges the source messages that were added more than once to the same category into the oldest one.
     *
     * @return int The number of source messages merged
     */
    private function mergeDuplicates(): int
    {
        // The same expression as the hash column, so the merged messages are exactly the ones the unique index would refuse
        $hashExpression = new Expression(DbHelper::messageHashExpression($this->db));

        $hashes = (new Query())
            ->select(['hash' => $hashExpression])
            ->from('{{%source_message}}')
            ->where(['not', ['category' => null]])
            ->andWhere(['not', ['message' => null]])
            ->groupBy($hashExpression)
            ->having('COUNT(*) > 1')
            ->column($this->db);

        $merged = 0;

        // The hashes aren't indexed yet: each query reads the whole table, so the rows of many hashes are read at once
        foreach (array_chunk($hashes, 500) as $batch) {
            $params = [];
            foreach ($batch as $index => $hash) {
                $params[":hash{$index}"] = $hash;
            }
            $rows = (new Query())
                ->select(['id', 'category', 'message', 'hash' => $hashExpression])
                ->from('{{%source_message}}')
                ->where(['not', ['category' => null]])
                ->andWhere(['not', ['message' => null]])
                ->andWhere(new Expression($hashExpression->expression . ' IN (' . implode(', ', array_keys($params)) . ')', $params))
                ->orderBy(['id' => SORT_ASC])
                ->all($this->db);

            $groups = [];
            foreach ($rows as $row) {
                $groups[$row['hash']][] = $row;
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
     * @param array $sourceMessages The source messages, oldest first
     */
    private function mergeSourceMessages(array $sourceMessages): void
    {
        $keptId = (int)$sourceMessages[0]['id'];
        $ids = array_map(fn($sourceMessage) => (int)$sourceMessage['id'], $sourceMessages);
        $duplicateIds = array_slice($ids, 1);

        $rows = (new Query())
            ->select(['id', 'language', 'translation', 'dateCreated', 'dateUpdated'])
            ->from('{{%message}}')
            ->where(['id' => $ids])
            ->orderBy(['dateUpdated' => SORT_DESC, 'id' => SORT_DESC])
            ->all($this->db);

        $rowsByLanguage = [];
        foreach ($rows as $row) {
            $rowsByLanguage[$row['language']][] = $row;
        }

        foreach ($rowsByLanguage as $language => $languageRows) {
            $kept = null;
            foreach ($languageRows as $row) {
                if ((int)$row['id'] === $keptId) {
                    $kept = $row;
                }
            }

            // The most recently updated translation that isn't empty, or the most recently updated row
            $winner = $languageRows[0];
            foreach ($languageRows as $row) {
                if (!$this->isEmpty($row['translation'])) {
                    $winner = $row;
                    break;
                }
            }

            if ($kept === null) {
                $this->db->createCommand()->insert('{{%message}}', [
                    'id' => $keptId,
                    'language' => $language,
                    'translation' => $winner['translation'],
                    'dateCreated' => $winner['dateCreated'],
                    'dateUpdated' => $winner['dateUpdated'],
                    'uid' => StringHelper::UUID(),
                ], false)->execute();
            } elseif ($kept['translation'] !== $winner['translation']) {
                $this->db->createCommand()->update('{{%message}}', [
                    'translation' => $winner['translation'],
                    'dateUpdated' => $winner['dateUpdated'],
                ], ['id' => $keptId, 'language' => $language], [], false)->execute();
            }

            foreach ($languageRows as $row) {
                if (!$this->isEmpty($row['translation']) && $row['translation'] !== $winner['translation']) {
                    $this->addDroppedTranslation($sourceMessages[0], $language, $row, $winner['translation']);
                }
            }
        }

        foreach (array_chunk($duplicateIds, 500) as $batch) {
            $this->db->createCommand()->delete('{{%message}}', ['id' => $batch])->execute();
            $this->db->createCommand()->delete('{{%source_message}}', ['id' => $batch])->execute();
        }
    }

    private function addDroppedTranslation(array $sourceMessage, string $language, array $row, ?string $keptTranslation): void
    {
        $this->droppedTranslations[] = sprintf(
            'Merged the duplicates of the "%s" message of the "%s" category into #%d: dropped the %s translation "%s" (#%d, updated on %s), kept "%s".',
            $sourceMessage['message'],
            $sourceMessage['category'],
            $sourceMessage['id'],
            $language,
            $row['translation'],
            $row['id'],
            $row['dateUpdated'],
            $keptTranslation,
        );
    }

    private function isEmpty(?string $translation): bool
    {
        return $translation === null || trim($translation) === '';
    }
}
