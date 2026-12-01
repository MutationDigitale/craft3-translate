<?php

namespace mutation\translate\models;

/**
 * The `message` table: the translations of the source messages, one row per language.
 */
class Message
{
    public const TABLE = 'message';

    /**
     * Returns a translation as it's stored: a blank translation is null, the other ones are kept as is (e.g. with a trailing space).
     *
     * @internal
     */
    public static function normalizeTranslation(mixed $translation): ?string
    {
        if ($translation === null || trim((string) $translation) === '') {
            return null;
        }

        return (string) $translation;
    }
}
