<?php

namespace mutation\translate\services;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Support\Facades\I18N;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use mutation\translate\helpers\DbHelper;
use mutation\translate\helpers\LocaleHelper;
use mutation\translate\models\Message;
use mutation\translate\models\SourceMessage;
use Throwable;

class SourceMessageService
{
    /**
     * Whether the `messageHash` column exists (only remembered once it does)
     */
    private bool $hasMessageHashColumn = false;

    /**
     * Returns what the empty translations fall back to on the site: what Craft's `t()` returns for them (like the `t` filter
     * of the templates), i.e. the `site` translation files, the parent locale (e.g. `fr` for `fr-CA`), the app's fallback
     * locale, then Laravel's JSON translation files. Only the ones that aren't the message itself.
     *
     * @param  array<int, array{id: int, message: string, languages: array<string, string|null>}>  $sourceMessages  See {@see getSourceMessagesArrayByCategory()}
     * @return array<int, array<string, string>> The fallback translations, by source message ID and language
     */
    public function getFallbacks(string $category, array $sourceMessages): array
    {
        // Without the markers of the `translationDebugOutput` setting (e.g. `$Accueil$`)
        $debugOutput = (bool) Cms::config()->translationDebugOutput;

        $fallbacks = [];
        foreach ($sourceMessages as $sourceMessage) {
            if (! is_string($sourceMessage['message']) || $sourceMessage['message'] === '') {
                continue;
            }
            foreach ($sourceMessage['languages'] as $language => $translation) {
                if (trim((string) $translation) !== '') {
                    continue;
                }
                try {
                    // Without parameters: the translation as it is (with its placeholders)
                    $fallback = I18N::translate($sourceMessage['message'], [], $category, $language);
                } catch (Throwable) {
                    continue;
                }
                if ($debugOutput) {
                    $fallback = mb_substr($fallback, 1, -1);
                }
                if ($fallback !== $sourceMessage['message'] && trim($fallback) !== '') {
                    $fallbacks[$sourceMessage['id']][$language] = $fallback;
                }
            }
        }

        return $fallbacks;
    }

    public function getSourceMessagesArrayByCategory(string $category): array
    {
        $sourceMessages = $this->getSourceMessagesWithTranslations(fn ($query) => $query->where('s.category', $category));

        return array_map(fn ($sourceMessage) => [
            'id' => $sourceMessage['id'],
            'dateCreated' => $sourceMessage['dateCreated'],
            'dateUpdated' => $sourceMessage['dateUpdated'],
            'message' => $sourceMessage['message'],
            'languages' => $sourceMessage['languages'],
        ], $sourceMessages);
    }

    public function getAllSourceMessages(): array
    {
        $sourceMessages = [];
        // Like the previous versions, with the languages that don't have a site anymore
        foreach ($this->getSourceMessagesWithTranslations(null, true) as $sourceMessage) {
            foreach ($sourceMessage['languages'] as $language => $translation) {
                $sourceMessages[$language][$sourceMessage['category']][$sourceMessage['message']] = $translation ?? '';
            }
        }

        return $sourceMessages;
    }

    /**
     * Returns the translations of messages in languages and categories (only the existing translation rows, the translation
     * is null when it's empty).
     *
     * @param  string|string[]  $languages
     * @param  string|string[]  $categories
     */
    public function getSourceMessagesByLanguagesAndCategories(string|array $languages, string|array $categories): array
    {
        $rows = DB::table(SourceMessage::TABLE, 's')
            ->join(Message::TABLE.' as m', 'm.id', '=', 's.id')
            ->whereIn('s.category', (array) $categories)
            ->whereIn('m.language', (array) $languages)
            ->get(['s.message', 's.category', 'm.translation', 'm.language', 'm.dateCreated']);

        return $rows->map(fn ($row) => [
            'key' => $row->message,
            'message' => $row->translation,
            'language' => $row->language,
            'category' => $row->category,
            'dateCreated' => $row->dateCreated,
        ])->all();
    }

    /**
     * Returns the ID of a source message by its exact (case and accent sensitive) message, the oldest one if it was added
     * more than once by a previous version.
     *
     * @internal
     */
    public function getSourceMessageId(string $category, string $message): ?int
    {
        $query = DB::table(SourceMessage::TABLE)->orderBy('id');

        if ($this->hasMessageHashColumn()) {
            // Indexed: comparing the messages reads every message of the category
            $query->where('messageHash', SourceMessage::messageHash($category, $message));
        } elseif (DbHelper::isMysql()) {
            // Before the migration adding the hash, like the previous versions (e.g. a queue job or a console command run before
            // the migrations of an update from 4.2): a binary comparison, MySQL and MariaDB compare the strings case and accent
            // insensitively, and fail to compare characters a utf8mb3 table can't contain (e.g. emojis)
            $query->where('category', $category)->whereRaw('BINARY '.$query->getGrammar()->wrap('message').' = ?', [$message]);
        } else {
            $query->where('category', $category)->where('message', $message);
        }

        $rows = $query->get(['id', 'message']);

        foreach ($rows as $row) {
            if ($row->message === $message) {
                return (int) $row->id;
            }
        }

        return null;
    }

    /**
     * Returns whether the `messageHash` column exists: it's added by a migration of 4.3.0, and the console can run before it
     * (e.g. `craft:up` itself, before the plugin migrations). Cached for the process once it exists.
     */
    private function hasMessageHashColumn(): bool
    {
        if (! $this->hasMessageHashColumn) {
            $this->hasMessageHashColumn = Schema::hasColumn(SourceMessage::TABLE, 'messageHash');
        }

        return $this->hasMessageHashColumn;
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
        $rows = DB::table(SourceMessage::TABLE)
            ->where('category', $category)
            ->orderBy('id')
            ->get(['id', 'message']);

        $ids = [];
        foreach ($rows as $row) {
            // The oldest message when it was added more than once
            if ($row->message !== null) {
                $ids[SourceMessage::hash($row->message)] ??= (int) $row->id;
            }
        }

        return $ids;
    }

    /**
     * Returns the translations of source messages, indexed by source message ID and language.
     *
     * @param  int[]  $ids
     * @return array<int, array<string, string|null>>
     *
     * @internal
     */
    public function getTranslationsByIds(array $ids): array
    {
        $translations = [];
        foreach (array_chunk(array_values(array_unique($ids)), 1000) as $chunk) {
            foreach (DB::table(Message::TABLE)->whereIn('id', $chunk)->get(['id', 'language', 'translation']) as $row) {
                $translations[(int) $row->id][$row->language] = $row->translation;
            }
        }

        return $translations;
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
        $rows = DB::table(Message::TABLE, 'm')
            ->join(SourceMessage::TABLE.' as s', 'm.id', '=', 's.id')
            ->where('s.category', $category)
            ->get(['m.id', 'm.language', 'm.translation']);

        $translations = [];
        foreach ($rows as $row) {
            $translations[(int) $row->id][$row->language] = $row->translation;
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
     * @param  array<string, string|null>|null  $languages  The translations, indexed by language (the ones of other languages are ignored)
     *
     * @internal
     */
    public function createSourceMessage(string $category, string $message, ?array $languages = null): ?SourceMessage
    {
        if ($category === '' || $message === '') {
            return null;
        }

        if ($this->getSourceMessageId($category, $message) !== null) {
            return null;
        }

        $siteLocaleIds = LocaleHelper::getSiteLocaleIds();
        $translations = [];
        foreach ($siteLocaleIds as $language) {
            $translations[$language] = Message::normalizeTranslation($languages[$language] ?? null);
        }

        $db = DB::connection();
        $inTransaction = $db->transactionLevel() > 0;
        $now = now('UTC')->format('Y-m-d H:i:s');

        try {
            // In a transaction (or a savepoint), so the current transaction can go on after a refused insert on PostgreSQL
            $id = $db->transaction(function () use ($db, $category, $message, $translations, $now) {
                $id = (int) $db->table(SourceMessage::TABLE)->insertGetId([
                    'category' => $category,
                    'message' => $message,
                    'dateCreated' => $now,
                    'dateUpdated' => $now,
                    'uid' => (string) Str::uuid(),
                ]);

                $rows = [];
                foreach ($translations as $language => $translation) {
                    $rows[] = [
                        'id' => $id,
                        'language' => $language,
                        'translation' => $translation,
                        'dateCreated' => $now,
                        'dateUpdated' => $now,
                        'uid' => (string) Str::uuid(),
                    ];
                }
                if ($rows !== []) {
                    $db->table(Message::TABLE)->insert($rows);
                }

                return $id;
            });
        } catch (QueryException $e) {
            // Added meanwhile by another request (integrity constraint violation)
            if (str_starts_with((string) $e->getCode(), '23')) {
                Log::info("The \"{$message}\" message of the \"{$category}\" category was added by another request: {$e->getMessage()}");

                return null;
            }

            // Waited too long for another request adding it (e.g. in a long transaction), or a deadlock: it's added by a later
            // request. Not in a transaction: a deadlock rolls back the whole transaction on MySQL, so it can't go on
            if ($inTransaction || ! DbHelper::isLockError($e)) {
                throw $e;
            }
            Log::warning("The \"{$message}\" message of the \"{$category}\" category wasn't added because of a database deadlock or lock wait timeout with another request adding it. It will be added by a later request: {$e->getMessage()}");

            return null;
        }

        return new SourceMessage($id, $category, $message, $now, $translations);
    }

    /**
     * Returns the ID of a source message, creating it if it doesn't exist yet.
     *
     * @internal
     */
    public function getOrCreateSourceMessageId(string $category, string $message, ?bool &$created = null): ?int
    {
        $created = false;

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
     * Returns the categories of the source messages that exist, indexed by ID.
     *
     * @param  int[]  $ids
     * @return array<int, string|null>
     *
     * @internal
     */
    public function getCategoriesByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $categories = [];
        foreach (array_chunk(array_unique($ids), 500) as $batch) {
            foreach (DB::table(SourceMessage::TABLE)->whereIn('id', $batch)->get(['id', 'category']) as $row) {
                $categories[(int) $row->id] = $row->category;
            }
        }

        return $categories;
    }

    /**
     * Returns the source messages with their translations in every site language (an empty string without a translation row).
     *
     * The date updated is the last change of the message or of one of its translations.
     *
     * @return array<int, array{id: int, category: string, message: string, dateCreated: string, dateUpdated: string, languages: array<string, string|null>}>
     */
    private function getSourceMessagesWithTranslations(?\Closure $condition = null, bool $allLanguages = false): array
    {
        $query = DB::table(SourceMessage::TABLE, 's')
            ->leftJoin(Message::TABLE.' as m', 'm.id', '=', 's.id')
            ->orderBy('s.id');

        if ($condition !== null) {
            $condition($query);
        }

        $emptyLanguages = array_fill_keys(LocaleHelper::getSiteLocaleIds(), '');
        $sourceMessages = [];
        foreach ($query->get(['s.id', 's.category', 's.message', 's.dateCreated', 's.dateUpdated', 'm.language', 'm.translation', 'm.dateUpdated as translationDateUpdated']) as $row) {
            $id = (int) $row->id;
            $sourceMessages[$id] ??= [
                'id' => $id,
                'category' => $row->category,
                'message' => $row->message,
                'dateCreated' => $row->dateCreated,
                'dateUpdated' => $row->dateUpdated,
                'languages' => $emptyLanguages,
            ];
            // The dates of the database (Y-m-d H:i:s) compare as strings
            if ($row->translationDateUpdated !== null && $row->translationDateUpdated > $sourceMessages[$id]['dateUpdated']) {
                $sourceMessages[$id]['dateUpdated'] = $row->translationDateUpdated;
            }
            if ($row->language !== null && ($allLanguages || array_key_exists($row->language, $emptyLanguages))) {
                $sourceMessages[$id]['languages'][$row->language] = $row->translation;
            }
        }

        return array_values($sourceMessages);
    }
}
