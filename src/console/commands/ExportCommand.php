<?php

namespace mutation\translate\console\commands;

use CraftCms\Cms\Console\CraftCommand;
use Illuminate\Console\Command;
use mutation\translate\services\ExportService;

use function CraftCms\Cms\t;

class ExportCommand extends Command
{
    use ChoosesCategoriesAndLanguages;
    use CraftCommand;

    protected $signature = 'translations-admin:export
                            {--category=* : Only export these categories (all of them by default)}
                            {--language=* : Only export these languages (all the site languages by default)}';

    protected $description = 'Exports the database translations to PHP files.';

    protected $aliases = ['translations-admin/utilities/export'];

    public function handle(ExportService $export): int
    {
        $error = $export->phpFilesExportError();
        if ($error !== null) {
            $this->components->error($error);

            return self::FAILURE;
        }

        $categories = $this->chosenCategories();
        $languages = $categories === false ? false : $this->chosenLanguages();
        if ($categories === false || $languages === false) {
            return self::FAILURE;
        }

        $count = $export->exportDatabaseTranslationsToPhp($categories, $languages);

        if (is_int($count)) {
            $this->components->success(t('{count} translation(s) exported to PHP files.', ['count' => $count], 'translations-admin'));

            return self::SUCCESS;
        }

        $this->components->error(t('Translations couldn’t be exported to PHP files.', category: 'translations-admin'));

        return self::FAILURE;
    }
}
