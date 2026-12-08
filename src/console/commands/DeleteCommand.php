<?php

namespace mutation\translate\console\commands;

use CraftCms\Cms\Console\CraftCommand;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use mutation\translate\services\MessagesService;

use function CraftCms\Cms\t;

class DeleteCommand extends Command
{
    use ConfirmableTrait;
    use CraftCommand;

    // Confirmed in production, like Laravel's commands that delete data (e.g. `db:wipe`)
    protected $signature = 'translations-admin:delete {--force : Delete them without confirmation in production}';

    protected $description = 'Deletes all the database translations.';

    protected $aliases = ['translations-admin/utilities/delete'];

    public function handle(MessagesService $messages): int
    {
        if (! $this->confirmToProceed()) {
            return self::FAILURE;
        }

        $messages->deleteAllMessages();

        $this->components->success(t('All translations deleted.', category: 'translations-admin'));

        return self::SUCCESS;
    }
}
