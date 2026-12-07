<?php

namespace mutation\translate\console\commands;

use CraftCms\Cms\Console\CraftCommand;
use Illuminate\Console\Command;
use mutation\translate\services\ImportService;

use function CraftCms\Cms\t;

class ImportCommand extends Command
{
    use ChoosesCategoriesAndLanguages;
    use CraftCommand;

    protected $signature = 'translations-admin:import
                            {--category=* : Only import these categories (all of them by default)}
                            {--language=* : Only import these languages (all the site languages by default)}';

    protected $description = 'Imports the PHP translations to the database.';

    protected $aliases = ['translations-admin/utilities/import'];

    public function handle(ImportService $import): int
    {
        $categories = $this->chosenCategories();
        $languages = $categories === false ? false : $this->chosenLanguages();
        if ($categories === false || $languages === false) {
            return self::FAILURE;
        }

        $count = $import->importPhpTranslationsToDatabase($categories, $languages);

        if (is_int($count)) {
            $this->components->success(t('{count} translation(s) imported to the database.', ['count' => $count], 'translations-admin'));

            return self::SUCCESS;
        }

        $this->components->error(t('Translations couldn’t be imported to the database.', category: 'translations-admin'));

        return self::FAILURE;
    }
}
