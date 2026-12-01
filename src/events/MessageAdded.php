<?php

namespace mutation\translate\events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A source message was added (`MessagesService::addMessage()`).
 */
class MessageAdded
{
    use Dispatchable;

    public function __construct(
        public readonly \mutation\translate\models\SourceMessage $sourceMessage,
    ) {}
}
