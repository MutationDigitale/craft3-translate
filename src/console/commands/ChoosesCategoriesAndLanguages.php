<?php

namespace mutation\translate\console\commands;

use Closure;
use mutation\translate\helpers\LocaleHelper;
use mutation\translate\Translate;

use function CraftCms\Cms\t;

/**
 * The `--category` and `--language` options of the commands, like the choices of the utilities.
 */
trait ChoosesCategoriesAndLanguages
{
    /**
     * Returns the categories of the `--category` options, in the order of the settings: null without the option (all of
     * them), or false after showing an error when one isn't in the settings.
     *
     * @return string[]|false|null
     */
    protected function chosenCategories(): array|false|null
    {
        return $this->chosenValues('category', Translate::getInstance()->getSettings()->getCategories(),
            fn (string $values) => t('Unknown categories: {values}.', ['values' => $values], 'translations-admin'));
    }

    /**
     * Returns the languages of the `--language` options, in the order of the sites: null without the option (all of them),
     * or false after showing an error when one isn't a site language.
     *
     * @return string[]|false|null
     */
    protected function chosenLanguages(): array|false|null
    {
        return $this->chosenValues('language', LocaleHelper::getSiteLocaleIds(),
            fn (string $values) => t('Languages without a site: {values}.', ['values' => $values], 'translations-admin'));
    }

    /**
     * @param  string[]  $known
     * @param  Closure(string): string  $error  The error, from the unknown values
     * @return string[]|false|null
     */
    private function chosenValues(string $option, array $known, Closure $error): array|false|null
    {
        // Also separated by commas, like the Craft 5 commands (e.g. `--language=fr,fr-CA`)
        $values = array_values(array_filter(array_map('trim', explode(',', implode(',', $this->option($option)))), fn (string $value) => $value !== ''));
        if ($values === []) {
            return null;
        }

        $unknown = array_values(array_unique(array_diff($values, $known)));
        if ($unknown !== []) {
            $this->components->error($error(implode(', ', $unknown)));

            return false;
        }

        return array_values(array_intersect($known, $values));
    }
}
