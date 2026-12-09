<?php

use CraftCms\Cms\Database\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use mutation\translate\helpers\DbHelper;
use mutation\translate\models\Message;
use mutation\translate\models\SourceMessage;

/**
 * Install migration: the tables of the messages and their translations.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create(SourceMessage::TABLE, function (Blueprint $table) {
            $table->integer('id', true);
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->char('uid', 36)->default('0');

            $table->string('category')->nullable();
            $table->text('message')->nullable();
            // See DbHelper::messageHashExpression()
            $table->char('messageHash', 32)->nullable()->storedAs(DbHelper::messageHashExpression());

            // Named by Laravel, like Craft's indexes: with the table prefix (`prefix_indexes`), so several installs can share
            // a database
            $table->index('category');
            $table->unique('messageHash');
        });

        Schema::create(Message::TABLE, function (Blueprint $table) {
            $table->integer('id');
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->char('uid', 36)->default('0');

            $table->string('language', 16);
            $table->text('translation')->nullable();

            $table->primary(['id', 'language']);
            $table->index('language');
            $table->foreign('id')
                ->references('id')
                ->on(SourceMessage::TABLE)
                ->cascadeOnDelete()
                ->restrictOnUpdate();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(Message::TABLE);
        Schema::dropIfExists(SourceMessage::TABLE);
    }
};
