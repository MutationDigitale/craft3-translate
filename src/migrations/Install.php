<?php

namespace mutation\translate\migrations;

use craft\db\Migration;
use mutation\translate\helpers\DbHelper;

/**
 * Install migration.
 */
class Install extends Migration
{
    /**
     * @inheritdoc
     */
    public function safeUp()
    {
        $this->createTable(
            '{{%source_message}}',
            [
                'id' => $this->primaryKey(),
                'dateCreated' => $this->dateTime()->notNull(),
                'dateUpdated' => $this->dateTime()->notNull(),
                'uid' => $this->uid(),

                'category' => $this->string(),
                'message' => $this->text(),
                // See DbHelper::messageHashColumnType()
                'messageHash' => DbHelper::messageHashColumnType($this->db),
            ]
        );

        $this->createTable(
            '{{%message}}',
            [
                'id' => $this->integer()->notNull(),
                'dateCreated' => $this->dateTime()->notNull(),
                'dateUpdated' => $this->dateTime()->notNull(),
                'uid' => $this->uid(),

                'language' => $this->string(16)->notNull(),
                'translation' => $this->text(),

                'PRIMARY KEY([[id]], [[language]])',
            ]
        );

        // Named by Craft, unique with the table prefix: the names of the foreign keys are unique in the database (MySQL) or in
        // the schema (PostgreSQL, also the indexes), e.g. next to the tables of another install with another prefix
        $this->addForeignKey(
            null,
            '{{%message}}',
            'id',
            '{{%source_message}}',
            'id',
            'CASCADE',
            'RESTRICT'
        );
        $this->createIndex(null, '{{%source_message}}', 'category');
        $this->createIndex(null, '{{%source_message}}', 'messageHash', true);
        $this->createIndex(null, '{{%message}}', 'language');
    }

    /**
     * @inheritdoc
     */
    public function safeDown()
    {
        // With its foreign key (also the ones named by previous versions)
        $this->dropTableIfExists('{{%message}}');
        $this->dropTableIfExists('{{%source_message}}');
    }
}
