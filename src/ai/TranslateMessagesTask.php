<?php

namespace mutation\translate\ai;

use CraftCms\Cms\Ai\Enums\Capability;
use CraftCms\Cms\Ai\Task;

use function CraftCms\Cms\t;

/**
 * The AI task of the plugin: translates the static messages, with the provider and model chosen in Settings → AI.
 */
class TranslateMessagesTask extends Task
{
    public static function handle(): string
    {
        return 'translations-admin:translate';
    }

    public static function label(): string
    {
        return t('Translate static messages', category: 'translations-admin');
    }

    public static function description(): ?string
    {
        return t('Translates the static messages of the Translations plugin, from the messages page or its utilities.', category: 'translations-admin');
    }

    public static function requirements(): array
    {
        // The translations are returned as JSON, one per message
        return [Capability::StructuredOutput];
    }
}
