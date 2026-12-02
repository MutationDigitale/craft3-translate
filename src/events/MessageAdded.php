<?php

namespace mutation\translate\events;

use Illuminate\Foundation\Events\Dispatchable;
use mutation\translate\models\SourceMessage;

/**
 * A source message was added (`MessagesService::addMessage()`).
 */
class MessageAdded
{
    use Dispatchable;

    public function __construct(
        public readonly SourceMessage $sourceMessage,
    ) {}
}
