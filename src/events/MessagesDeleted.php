<?php

namespace mutation\translate\events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Source messages were deleted, with their translations.
 */
class MessagesDeleted
{
    use Dispatchable;
}
