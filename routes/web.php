<?php

use Illuminate\Support\Facades\Route;
use mutation\translate\controllers\UtilitiesController;
use mutation\translate\Translate;

// The site URL of the "Parse templates" utility, like the previous versions (also at `actions/translations-admin/utilities/missing`)
Route::middleware(['auth', 'can:accessCp', 'can:'.Translate::ACCESS_PLUGIN_PERMISSION, 'can:'.Translate::TRANSLATIONS_UTILITIES_PERMISSION])
    ->post('translations-admin/utilities/missing', [UtilitiesController::class, 'missing']);
