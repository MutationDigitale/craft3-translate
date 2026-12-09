<?php

namespace mutation\translate\helpers;

use CraftCms\Cms\Site\Exceptions\SiteNotFoundException;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Translation\Locale;
use Throwable;
use Yiisoft\I18n\Locale as YiiLocale;

/**
 * Locale helpers
 *
 * @internal
 */
class LocaleHelper
{
    /**
     * Returns the site locales, indexed by ID.
     *
     * @return array<string, Locale>
     */
    public static function getSiteLocalesById(): array
    {
        return array_column(self::getSiteLocales(), null, 'id');
    }

    /**
     * Returns the parents of a language, in the order Craft's translator falls back to them (e.g. `sr-Latn` then `sr` for
     * `sr-Latn-RS`).
     *
     * @return string[]
     */
    public static function parentLocales(string $language): array
    {
        $parents = [];
        try {
            $locale = new YiiLocale($language);
            while (($parent = $locale->fallbackLocale())->asString() !== $locale->asString()) {
                $parents[] = ($locale = $parent)->asString();
            }
        } catch (Throwable) {
            return [];
        }

        return $parents;
    }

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
