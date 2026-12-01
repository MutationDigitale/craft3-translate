<?php

namespace mutation\translate\helpers;

use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Translation\Locale;

/**
 * Locale helpers
 *
 * @internal
 */
class LocaleHelper
{
    /**
     * Returns the site locales, sorted by ID so columns are always in the same order.
     *
     * @return Locale[]
     */
    public static function getSiteLocales(): array
    {
        return I18N::getSiteLocales()
            ->sort(fn (Locale $a, Locale $b) => strcmp($a->id, $b->id))
            ->values()
            ->all();
    }

    /**
     * @return string[]
     */
    public static function getSiteLocaleIds(): array
    {
        return array_map(fn (Locale $locale) => $locale->id, self::getSiteLocales());
    }
}
