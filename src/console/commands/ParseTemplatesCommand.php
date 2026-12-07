<?php

namespace mutation\translate\console\commands;

use CraftCms\Cms\Console\CraftCommand;
use Illuminate\Console\Command;
use mutation\translate\models\Settings;
use mutation\translate\services\TemplateService;

use function CraftCms\Cms\t;

class ParseTemplatesCommand extends Command
{
    use CraftCommand;

    protected $signature = 'translations-admin:parse
                            {--category=* : Only parse the messages of these categories (all of them by default)}';

    protected $description = 'Parses the site templates and adds their missing messages to the database.';

    public function handle(TemplateService $template, Settings $settings): int
    {
        $categories = $this->option('category');
        $unknown = array_diff($categories, $settings->getCategories());
        if ($unknown !== []) {
            $this->components->error(t('Unknown categories: {categories}.', ['categories' => implode(', ', $unknown)], 'translations-admin'));

            return self::FAILURE;
        }

        $count = $template->parseTemplates($categories !== [] ? array_values(array_unique($categories)) : null);
        $this->components->success(t('{count} translation(s) imported.', ['count' => $count], 'translations-admin'));

        return self::SUCCESS;
    }
}
