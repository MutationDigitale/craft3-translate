<?php

use CraftCms\Cms\Database\Migration;
use Illuminate\Support\Facades\DB;
use mutation\translate\helpers\DbHelper;
use mutation\translate\models\Message;
use mutation\translate\models\SourceMessage;

/**
 * Converts the tables to the charset of the database connection (utf8mb4 by default), so the messages can contain any
 * character (e.g. emojis). The tables of the versions before 4.3.0 were created as utf8 (3 bytes) on MySQL and MariaDB.
 *
 * Kept from the Craft 5 versions, under the same name: the sites updated from 4.3.0 have it applied already.
 */
return new class extends Migration
{
    public function up(): void
    {
        $db = DB::connection();
        if (! DbHelper::isMysql($db)) {
            return;
        }

        $charset = $db->getConfig('charset') ?: 'utf8mb4';
        $collation = $db->getConfig('collation') ?: 'utf8mb4_unicode_ci';

        foreach ([SourceMessage::TABLE, Message::TABLE] as $table) {
            $tableName = $db->getTablePrefix().$table;

            // Tables created with an old row format have a 767 bytes index limit, too small for utf8mb4 indexes
            $rowFormat = $db->scalar(
                'SELECT ROW_FORMAT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
                [$tableName]
            );
            $rowFormatOption = in_array(strtolower((string) $rowFormat), ['compact', 'redundant'], true) ? 'ROW_FORMAT=DYNAMIC, ' : '';

            $db->statement("ALTER TABLE `{$tableName}` {$rowFormatOption}CONVERT TO CHARACTER SET {$charset} COLLATE {$collation}");
        }
    }

    public function down(): void
    {
        // Can't be reverted: the messages could have characters the previous charset doesn't support
    }
};
