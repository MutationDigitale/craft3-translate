<?php

namespace mutation\translate\helpers;

use CraftCms\Cms\Support\Facades\Path;
use CraftCms\Cms\Support\File;

/**
 * The PHP translation files of the "Import PHP translations to DB" and "Export DB translations to PHP" utilities.
 *
 * @internal
 */
class TranslationFileHelper
{
    /**
     * Returns the PHP translation file of a category in a language, or null when it would be outside the translations folder
     * (e.g. a `../config/db` category): the file would be written or included anywhere on the server.
     */
    public static function getCategoryFile(string $language, string $category): ?string
    {
        // The file functions fail on a null byte
        if (str_contains($language . $category, "\0")) {
            return null;
        }

        $translationsPath = File::normalizePath(Path::siteTranslations());
        $folder = File::normalizePath($translationsPath . DIRECTORY_SEPARATOR . $language);
        $file = File::normalizePath($folder . DIRECTORY_SEPARATOR . $category . '.php');

        // The language folder in the translations folder, and the file in the language folder
        return self::isWithin($folder, $translationsPath) && self::isWithin($file, $folder) ? $file : null;
    }

    private static function isWithin(string $path, string $parent): bool
    {
        return str_starts_with($path, rtrim($parent, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR);
    }
}
