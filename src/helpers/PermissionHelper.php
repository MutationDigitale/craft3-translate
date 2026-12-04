<?php

namespace mutation\translate\helpers;

use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;

/**
 * The optional limits of the users: the languages they can save translations in, and the categories they can access.
 * Without the "Only some languages" or "Only some categories" permission, a user has every language or category, like the
 * previous versions.
 *
 * @internal
 */
class PermissionHelper
{
    /**
     * Nested under "Save translations": only the languages of the nested permissions
     */
    public const LIMIT_LANGUAGES_PERMISSION = 'saveTranslationsOnlySomeLanguages';

    /**
     * Followed by the locale ID (e.g. `saveTranslationsIn:fr-ca`), nested under {@see LIMIT_LANGUAGES_PERMISSION}
     */
    public const LANGUAGE_PERMISSION_PREFIX = 'saveTranslationsIn:';

    /**
     * Only the categories of the nested permissions
     */
    public const LIMIT_CATEGORIES_PERMISSION = 'translationsOnlySomeCategories';

    /**
     * Followed by the category (e.g. `translationsCategory:site`), nested under {@see LIMIT_CATEGORIES_PERMISSION}
     */
    public const CATEGORY_PERMISSION_PREFIX = 'translationsCategory:';

    public static function languagePermission(string $language): string
    {
        return self::LANGUAGE_PERMISSION_PREFIX.strtolower($language);
    }

    public static function categoryPermission(string $category): string
    {
        return self::CATEGORY_PERMISSION_PREFIX.$category;
    }

    /**
     * Returns whether the user (the current one by default) can save the translations of a language (the "Save
     * translations" permission is checked separately).
     */
    public static function canSaveLanguage(string $language, ?Authenticatable $user = null): bool
    {
        $gate = self::gate($user);

        return ! $gate->check(self::LIMIT_LANGUAGES_PERMISSION) || $gate->check(self::languagePermission($language));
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
        $gate = self::gate($user);

        return ! $gate->check(self::LIMIT_CATEGORIES_PERMISSION) || $gate->check(self::categoryPermission($category));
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

    /**
     * The permissions of a user, or of the current one
     */
    private static function gate(?Authenticatable $user): GateContract
    {
        return $user ? Gate::forUser($user) : Gate::getFacadeRoot();
    }
}
