<?php

use CraftCms\Cms\Http\Middleware\RequireAdmin;
use Illuminate\Support\Facades\Route;
use mutation\translate\controllers\ExportController;
use mutation\translate\controllers\ImportController;
use mutation\translate\controllers\MessagesController;
use mutation\translate\controllers\SettingsController;
use mutation\translate\controllers\UtilitiesController;
use mutation\translate\Translate;

// The control panel pages (under the control panel trigger, e.g. `admin/translations-admin`)
Route::middleware(['can:'.Translate::ACCESS_PLUGIN_PERMISSION])->prefix('translations-admin')->group(function () {
    Route::get('export-messages', [ExportController::class, 'index'])->middleware('can:'.Translate::EXPORT_TRANSLATIONS_PERMISSION);
    Route::get('import-messages', [ImportController::class, 'index'])->middleware('can:'.Translate::IMPORT_TRANSLATIONS_PERMISSION);
    // With the permission of one of the utilities (see UtilitiesController::index())
    Route::get('translations-utilities', [UtilitiesController::class, 'index']);
    // Like Craft's settings: for the admins, and read-only when admin changes are disallowed
    Route::get('plugin-settings', [SettingsController::class, 'index'])->middleware(RequireAdmin::class);
    // Also the categories with slashes (e.g. `forms/contact`, from the config file or a previous version): Craft 6 doesn't
    // translate them, but their messages can still be seen, exported and copied to a new category
    Route::get('{category?}', [MessagesController::class, 'index'])->where('category', '.+');
});
