<?php

namespace mutation\translate\events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Translations were saved or imported.
 */
class MessagesSaved
{
    use Dispatchable;
}
