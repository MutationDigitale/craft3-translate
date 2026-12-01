<?php

use CraftCms\Cms\Http\Middleware\RequireCpRequest;
use Illuminate\Support\Facades\Route;
use mutation\translate\controllers\ExportController;
use mutation\translate\controllers\ImportController;
use mutation\translate\controllers\MessagesController;
use mutation\translate\controllers\SettingsController;
use mutation\translate\controllers\UtilitiesController;
use mutation\translate\Translate;

// The actions (`actions/translations-admin/...`). Craft registers them under both the control panel and site action
// prefixes, and the site one is reachable by guests: they all require a control panel user with access to the plugin.
Route::middleware(['auth', 'can:accessCp', 'can:' . Translate::ACCESS_PLUGIN_PERMISSION])->group(function () {
    Route::get('messages/get-translations', [MessagesController::class, 'getTranslations']);
    Route::post('messages/add', [MessagesController::class, 'add'])->middleware('can:' . Translate::ADD_TRANSLATIONS_PERMISSION);
    Route::post('messages/add-multiple', [MessagesController::class, 'addMultiple'])->middleware('can:' . Translate::ADD_TRANSLATIONS_PERMISSION);
    Route::post('messages/delete', [MessagesController::class, 'delete'])->middleware('can:' . Translate::DELETE_TRANSLATIONS_PERMISSION);
    Route::post('messages/save', [MessagesController::class, 'save'])->middleware('can:' . Translate::SAVE_TRANSLATIONS_PERMISSION);

    Route::post('export/export', [ExportController::class, 'export'])->middleware('can:' . Translate::EXPORT_TRANSLATIONS_PERMISSION);
    Route::post('import/import', [ImportController::class, 'import'])->middleware('can:' . Translate::IMPORT_TRANSLATIONS_PERMISSION);

    Route::middleware('can:' . Translate::TRANSLATIONS_UTILITIES_PERMISSION)->group(function () {
        // Also from the site: it parses the site templates (the site URL rule of the previous versions)
        Route::post('utilities/missing', [UtilitiesController::class, 'missing']);
        Route::post('utilities/import', [UtilitiesController::class, 'import'])->middleware(RequireCpRequest::class);
        Route::post('utilities/export', [UtilitiesController::class, 'export'])->middleware(RequireCpRequest::class);
        Route::post('utilities/delete', [UtilitiesController::class, 'delete'])->middleware(RequireCpRequest::class);
    });

    Route::middleware(['can:' . Translate::CHANGE_TRANSLATIONS_SETTINGS_PERMISSION, RequireCpRequest::class])->group(function () {
        Route::post('settings/save', [SettingsController::class, 'save']);
        Route::post('settings/render-ui', [SettingsController::class, 'renderUi']);
    });
});
