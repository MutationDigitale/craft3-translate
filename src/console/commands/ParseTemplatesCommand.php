<?php

namespace mutation\translate\console\commands;

use CraftCms\Cms\Console\CraftCommand;
use Illuminate\Console\Command;
use mutation\translate\services\TemplateService;

use function CraftCms\Cms\t;

class ParseTemplatesCommand extends Command
{
    use ChoosesCategoriesAndLanguages;
    use CraftCommand;

    protected $signature = 'translations-admin:parse
                            {--category=* : Only parse the messages of these categories (all of them by default)}';

    protected $description = 'Parses the site templates and adds their missing messages to the database.';

    protected $aliases = ['translations-admin/utilities/parse'];

    public function handle(TemplateService $template): int
    {
        $categories = $this->chosenCategories();
        if ($categories === false) {
            return self::FAILURE;
        }

        $count = $template->parseTemplates($categories);
        $this->components->success(t('{count} translation(s) imported.', ['count' => $count], 'translations-admin'));

        return self::SUCCESS;
    }
}
