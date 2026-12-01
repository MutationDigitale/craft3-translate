<?php

namespace mutation\translate\console\commands;

use CraftCms\Cms\Console\CraftCommand;
use Illuminate\Console\Command;
use mutation\translate\services\ExportService;

use function CraftCms\Cms\t;

class ExportCommand extends Command
{
    use CraftCommand;

    protected $signature = 'translations-admin:export';

    protected $description = 'Exports the database translations to PHP files.';

    protected $aliases = ['translations-admin/utilities/export'];

    public function handle(ExportService $export): int
    {
        $count = $export->exportDatabaseTranslationsToPhp();

        if (is_int($count)) {
            $this->components->success(t('{count} translation(s) exported to PHP files.', ['count' => $count], 'translations-admin'));

            return self::SUCCESS;
        }

        $this->components->error(t('Translations couldn’t be exported to PHP files.', category: 'translations-admin'));

        return self::FAILURE;
    }
}
