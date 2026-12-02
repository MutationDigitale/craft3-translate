<?php

use CraftCms\Cms\Database\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use mutation\translate\models\Message;
use mutation\translate\models\SourceMessage;

/**
 * The tables of the messages, for the installs of the versions before 2019 that don't have them yet (kept from the Craft 5
 * versions, under the same name: the sites updated from them have it applied already).
 *
 * The next migrations convert them to the database charset and add the message hash, like the tables of the Install
 * migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable(SourceMessage::TABLE)) {
            Schema::create(SourceMessage::TABLE, function (Blueprint $table) {
                $table->integer('id', true);
                $table->dateTime('dateCreated');
                $table->dateTime('dateUpdated');
                $table->char('uid', 36)->default('0');

                $table->string('category')->nullable();
                $table->text('message')->nullable();

                $table->index('category', 'idx_source_message_category');
            });
        }

        if (! Schema::hasTable(Message::TABLE)) {
            Schema::create(Message::TABLE, function (Blueprint $table) {
                $table->integer('id');
                $table->dateTime('dateCreated');
                $table->dateTime('dateUpdated');
                $table->char('uid', 36)->default('0');

                $table->string('language', 16);
                $table->text('translation')->nullable();

                $table->primary(['id', 'language']);
                $table->index('language', 'idx_message_language');
                $table->foreign('id', 'fk_message_source_message')
                    ->references('id')
                    ->on(SourceMessage::TABLE)
                    ->cascadeOnDelete()
                    ->restrictOnUpdate();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists(Message::TABLE);
        Schema::dropIfExists(SourceMessage::TABLE);
    }
};
