<?php

namespace mutation\translate\helpers;

use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;

/**
 * The languages and categories of the users, granted like Craft's permissions (each one adds what the user can do):
 * - The languages they can translate (e.g. "Translate “French”"), whatever the sites of these languages
 * - The categories they're given access to (e.g. "Access the “site” category")
 *
 * @internal
 */
class PermissionHelper
{
    /**
     * Followed by the category (e.g. `translationsCategory:site`)
     */
    public const CATEGORY_PERMISSION_PREFIX = 'translationsCategory:';

    /**
     * Followed by the lowercase locale ID (e.g. `translateLanguage:fr-ca`)
     */
    public const LANGUAGE_PERMISSION_PREFIX = 'translateLanguage:';

    public static function categoryPermission(string $category): string
    {
        return self::CATEGORY_PERMISSION_PREFIX.$category;
    }

    public static function languagePermission(string $language): string
    {
        return self::LANGUAGE_PERMISSION_PREFIX.self::normalizeLanguage($language);
    }

    /**
     * Returns whether the user (the current one by default) can save the translations of a language: with its permission.
     * A language without a site (e.g. of the PHP translation files) is only for the users who can translate every site
     * language. The permission of the action (e.g. "Save translations") is checked separately.
     */
    public static function canSaveLanguage(string $language, ?Authenticatable $user = null): bool
    {
        $gate = self::gate($user);
        $siteLanguages = array_map(self::normalizeLanguage(...), LocaleHelper::getSiteLocaleIds());
        $languages = in_array(self::normalizeLanguage($language), $siteLanguages, true) ? [$language] : $siteLanguages;

        return array_all($languages, fn (string $language) => $gate->check(self::languagePermission($language)));
    }

    /**
     * Returns the languages of a list the user (the current one by default) can save translations in.
     *
     * @param  string[]  $languages
     * @return string[]
     */
    public static function savableLanguages(array $languages, ?Authenticatable $user = null): array
    {
        return array_values(array_filter($languages, fn (string $language) => self::canSaveLanguage($language, $user)));
    }

    public static function canAccessCategory(string $category, ?Authenticatable $user = null): bool
    {
        return self::gate($user)->check(self::categoryPermission($category));
    }

    /**
     * Returns the categories of a list the user (the current one by default) can access.
     *
     * @param  string[]  $categories
     * @return string[]
     */
    public static function accessibleCategories(array $categories, ?Authenticatable $user = null): array
    {
        return array_values(array_filter($categories, fn (string $category) => self::canAccessCategory($category, $user)));
    }

    private static function normalizeLanguage(string $language): string
    {
        return strtolower(str_replace('_', '-', $language));
    }

    /**
     * The permissions of a user, or of the current one
     */
    private static function gate(?Authenticatable $user): GateContract
    {
        return $user ? Gate::forUser($user) : Gate::getFacadeRoot();
    }
}
