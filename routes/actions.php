<?php

use CraftCms\Cms\Http\Middleware\RequireAdminChanges;
use Illuminate\Support\Facades\Route;
use mutation\translate\controllers\ExportController;
use mutation\translate\controllers\ImportController;
use mutation\translate\controllers\MessagesController;
use mutation\translate\controllers\SettingsController;
use mutation\translate\controllers\UtilitiesController;
use mutation\translate\Translate;

// The actions (`actions/translations-admin/...`). Craft registers them under both the control panel and site action
// prefixes, with the same permissions, and the site one is reachable by guests: they all require a control panel user with
// access to the plugin.
Route::middleware(['auth', 'can:accessCp', 'can:'.Translate::ACCESS_PLUGIN_PERMISSION])->group(function () {
    Route::get('messages/get-translations', [MessagesController::class, 'getTranslations']);
    Route::get('messages/get-fallbacks', [MessagesController::class, 'getFallbacks']);
    Route::post('messages/add', [MessagesController::class, 'add'])->middleware('can:'.Translate::ADD_TRANSLATIONS_PERMISSION);
    // The paste: adds messages with their translations
    Route::post('messages/add-multiple', [MessagesController::class, 'addMultiple'])
        ->middleware(['can:'.Translate::ADD_TRANSLATIONS_PERMISSION, 'can:'.Translate::SAVE_TRANSLATIONS_PERMISSION]);
    Route::post('messages/delete', [MessagesController::class, 'delete'])->middleware('can:'.Translate::DELETE_TRANSLATIONS_PERMISSION);
    Route::post('messages/save', [MessagesController::class, 'save'])->middleware('can:'.Translate::SAVE_TRANSLATIONS_PERMISSION);
    Route::post('messages/translate-with-ai', [MessagesController::class, 'translateWithAi'])
        ->middleware(['can:'.Translate::SAVE_TRANSLATIONS_PERMISSION, 'can:'.Translate::TRANSLATE_WITH_AI_PERMISSION]);
    Route::get('messages/ai-jobs', [MessagesController::class, 'aiJobs'])->middleware('can:'.Translate::TRANSLATE_WITH_AI_PERMISSION);

    Route::post('export/export', [ExportController::class, 'export'])->middleware('can:'.Translate::EXPORT_TRANSLATIONS_PERMISSION);
    Route::post('import/import', [ImportController::class, 'import'])->middleware('can:'.Translate::IMPORT_TRANSLATIONS_PERMISSION);

    Route::middleware('can:'.Translate::TRANSLATIONS_UTILITIES_PERMISSION)->group(function () {
        Route::post('utilities/missing', [UtilitiesController::class, 'missing']);
        // The import saves translations, and the export replaces the files the site falls back to
        Route::post('utilities/import', [UtilitiesController::class, 'import'])->middleware('can:'.Translate::SAVE_TRANSLATIONS_PERMISSION);
        Route::post('utilities/export', [UtilitiesController::class, 'export'])->middleware('can:'.Translate::SAVE_TRANSLATIONS_PERMISSION);
        Route::post('utilities/translate-empty', [UtilitiesController::class, 'translateEmpty'])
            ->middleware(['can:'.Translate::SAVE_TRANSLATIONS_PERMISSION, 'can:'.Translate::TRANSLATE_WITH_AI_PERMISSION]);
    });

    // Admins, when admin changes are allowed (the settings are saved in the project config)
    Route::middleware(RequireAdminChanges::class)->group(function () {
        Route::post('settings/save', [SettingsController::class, 'save']);
        Route::post('settings/render-ui', [SettingsController::class, 'renderUi']);
    });
});
