<?php

namespace mutation\translate\console\commands;

use CraftCms\Cms\Console\CraftCommand;
use Illuminate\Console\Command;
use mutation\translate\services\MessagesService;

use function CraftCms\Cms\t;

class DeleteCommand extends Command
{
    use CraftCommand;

    protected $signature = 'translations-admin:delete';

    protected $description = 'Deletes all the database translations.';

    protected $aliases = ['translations-admin/utilities/delete'];

    public function handle(MessagesService $messages): int
    {
        $messages->deleteAllMessages();

        $this->components->success(t('All translations deleted.', category: 'translations-admin'));

        return self::SUCCESS;
    }
}
