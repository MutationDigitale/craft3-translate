<?php

namespace mutation\translate\console\controllers;

use Closure;
use Craft;
use craft\console\Controller;
use craft\helpers\Console;
use mutation\translate\helpers\LocaleHelper;
use mutation\translate\Translate;
use yii\console\ExitCode;

/**
 * Admin translations utilities commands
 */
class UtilitiesController extends Controller
{
    /**
     * @var string[] Only handle these categories, separated by commas (all of them by default), e.g. `--category=site,emails`
     */
    public array $category = [];

    /**
     * @var string[] Only handle these languages, separated by commas (all of them by default), e.g. `--language=fr,fr-CA`
     */
    public array $language = [];

    /**
     * @var bool Delete them without confirmation in production
     */
    public bool $force = false;

    public function options($actionID): array
    {
        $options = parent::options($actionID);

        return match ($actionID) {
            'import', 'export' => [...$options, 'category', 'language'],
            'parse' => [...$options, 'category'],
            'delete' => [...$options, 'force'],
            default => $options,
        };
    }

    /**
     * Import PHP translations to the database
     */
    public function actionImport()
    {
        $categories = $this->chosenCategories();
        $languages = $this->chosenLanguages();
        if ($categories === false || $languages === false) {
            return ExitCode::USAGE;
        }

        $translationsImported = Translate::getInstance()->import->importPhpTranslationsToDatabase($categories, $languages);

        if (is_int($translationsImported)) {
            $this->stdout(Craft::t(
                'translations-admin',
                '{count} translation(s) imported to the database.',
                ['count' => $translationsImported]
            ) . PHP_EOL, Console::FG_GREEN);
            return ExitCode::OK;
        }

        $this->stderr(Craft::t('translations-admin', 'Translations couldn’t be imported to the database.') . PHP_EOL, Console::FG_RED);
        return ExitCode::UNSPECIFIED_ERROR;
    }

    /**
     * Export Database translations to PHP files
     */
    public function actionExport()
    {
        $error = Translate::getInstance()->export->phpFilesExportError();
        if ($error !== null) {
            $this->stderr($error . PHP_EOL, Console::FG_RED);
            return ExitCode::UNSPECIFIED_ERROR;
        }

        $categories = $this->chosenCategories();
        $languages = $this->chosenLanguages();
        if ($categories === false || $languages === false) {
            return ExitCode::USAGE;
        }

        $translationsExported = Translate::getInstance()->export->exportDatabaseTranslationsToPhp($categories, $languages);

        if (is_int($translationsExported)) {
            $this->stdout(Craft::t(
                'translations-admin',
                '{count} translation(s) exported to PHP files.',
                ['count' => $translationsExported]
            ) . PHP_EOL, Console::FG_GREEN);
            return ExitCode::OK;
        }

        $this->stderr(Craft::t('translations-admin', 'Translations couldn’t be exported to PHP files.') . PHP_EOL, Console::FG_RED);
        return ExitCode::UNSPECIFIED_ERROR;
    }

    /**
     * Parse the site templates and add their missing messages to the database (e.g. in a deploy script)
     */
    public function actionParse()
    {
        $categories = $this->chosenCategories();
        if ($categories === false) {
            return ExitCode::USAGE;
        }

        $count = Translate::getInstance()->template->parseTemplates($categories);

        $this->stdout(Craft::t('translations-admin', '{count} translation(s) imported.', ['count' => $count]) . PHP_EOL, Console::FG_GREEN);
        return ExitCode::OK;
    }

    /**
     * Delete all database translations
     */
    public function actionDelete()
    {
        // Confirmed in production, like the commands that delete data. Not without a prompt (e.g. in a deploy script): Yii's
        // confirm() would answer yes
        if (!$this->force && Craft::$app->env === 'production') {
            if (!$this->interactive) {
                $this->stderr(Craft::t('translations-admin', 'Pass --force to delete them in production.') . PHP_EOL, Console::FG_RED);
                return ExitCode::USAGE;
            }
            if (!$this->confirm(Craft::t('translations-admin', 'Are you sure you want to delete all database translations? This action is irreversible.'))) {
                return ExitCode::OK;
            }
        }

        Translate::getInstance()->messages->deleteAllMessages();

        $this->stdout(Craft::t('translations-admin', 'All translations deleted.') . PHP_EOL, Console::FG_GREEN);
        return ExitCode::OK;
    }

    /**
     * Returns the categories of the `--category` option, in the order of the settings: null without the option (all of them),
     * or false after showing an error when one isn't in the settings.
     *
     * @return string[]|false|null
     */
    private function chosenCategories(): array|false|null
    {
        return $this->chosenValues($this->category, Translate::getInstance()->settings->getCategories(),
            fn(string $values) => Craft::t('translations-admin', 'Unknown categories: {values}.', ['values' => $values]));
    }

    /**
     * Returns the languages of the `--language` option, in the order of the sites: null without the option (all of them), or
     * false after showing an error when one isn't a site language.
     *
     * @return string[]|false|null
     */
    private function chosenLanguages(): array|false|null
    {
        return $this->chosenValues($this->language, LocaleHelper::getSiteLocaleIds(),
            fn(string $values) => Craft::t('translations-admin', 'Languages without a site: {values}.', ['values' => $values]));
    }

    /**
     * @param string[] $values
     * @param string[] $known
     * @param Closure(string): string $error The error, from the unknown values
     * @return string[]|false|null
     */
    private function chosenValues(array $values, array $known, Closure $error): array|false|null
    {
        $values = array_values(array_filter(array_map('trim', $values), fn($value) => $value !== ''));
        if ($values === []) {
            return null;
        }

        $unknown = array_values(array_unique(array_diff($values, $known)));
        if ($unknown !== []) {
            $this->stderr($error(implode(', ', $unknown)) . PHP_EOL, Console::FG_RED);
            return false;
        }

        return array_values(array_intersect($known, $values));
    }
}
