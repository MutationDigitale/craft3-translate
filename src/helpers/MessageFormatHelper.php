<?php

namespace mutation\translate\helpers;

use IntlException;
use MessageFormatter;

/**
 * The ICU syntax of the translations (e.g. `{count, plural, =1{# item} other{# items}}`).
 *
 * @internal
 */
class MessageFormatHelper
{
    /**
     * Returns whether a translation can be formatted: an invalid one (e.g. an unclosed brace) would fail every page that
     * translates its message with parameters.
     */
    public static function isValid(?string $translation, string $locale): bool
    {
        // Only the braces are ICU syntax
        if ($translation === null || ! str_contains($translation, '{')) {
            return true;
        }

        try {
            return MessageFormatter::create($locale, $translation) !== null;
        } catch (IntlException) {
            return false;
        }
    }
}
