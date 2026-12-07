<?php

namespace mutation\translate\helpers;

use CraftCms\Aliases\Aliases;
use CraftCms\Cms\Support\File;

/**
 * The translation files of the "PHP translation files" utility.
 *
 * @internal
 */
class TranslationFileHelper
{
    /**
     * Returns the PHP translation file of a category in a language, or null when it would be outside the translations folder
     * (e.g. a `../config/db` category): the file would be written or included anywhere on the server.
     *
     * The translations folder is `lang/` (Laravel's `lang_path()`), the one read by Craft's translator.
     */
    public static function getCategoryFile(string $language, string $category): ?string
    {
        // The file functions fail on a null byte
        if (str_contains($language.$category, "\0")) {
            return null;
        }

        $translationsPath = File::normalizePath(lang_path());
        $folder = File::normalizePath($translationsPath.DIRECTORY_SEPARATOR.$language);
        $file = File::normalizePath($folder.DIRECTORY_SEPARATOR.$category.'.php');

        // The language folder in the translations folder, and the file in the language folder
        return self::isWithin($folder, $translationsPath) && self::isWithin($file, $folder) ? $file : null;
    }

    /**
     * Returns the folder of the `@translations` alias of a Craft 5 project when it isn't `lang/`: Craft 6 doesn't read the
     * translation files there, so they must be moved to `lang/`. Relative to the project when it's in it.
     */
    public static function ignoredTranslationsFolder(): ?string
    {
        $alias = Aliases::get('@translations', false);
        if (! is_string($alias) || $alias === '') {
            return null;
        }

        $folder = rtrim(File::normalizePath($alias), DIRECTORY_SEPARATOR);
        if ($folder === rtrim(File::normalizePath(lang_path()), DIRECTORY_SEPARATOR)) {
            return null;
        }

        $base = rtrim(File::normalizePath(base_path()), DIRECTORY_SEPARATOR);

        return self::isWithin($folder, $base) ? substr($folder, strlen($base) + 1) : $folder;
    }

    private static function isWithin(string $path, string $parent): bool
    {
        return str_starts_with($path, rtrim($parent, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR);
    }
}
