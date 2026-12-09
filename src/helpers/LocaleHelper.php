<?php

namespace mutation\translate\helpers;

use CraftCms\Cms\Site\Exceptions\SiteNotFoundException;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Translation\Locale;

/**
 * Locale helpers
 *
 * @internal
 */
class LocaleHelper
{
    /**
     * Returns the language of the primary site: usually the language of the messages (e.g. the AI translates to the other
     * ones by default).
     */
    public static function getPrimarySiteLocaleId(): ?string
    {
        try {
            return Sites::getPrimarySite()->getLanguage();
        } catch (SiteNotFoundException) {
            return null;
        }
    }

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
