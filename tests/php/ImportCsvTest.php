<?php

use CraftCms\Cms\Support\Url;
use Illuminate\Http\UploadedFile;
use mutation\translate\helpers\PermissionHelper;
use mutation\translate\Translate;

function importCsv(string $csv, string $category = 'site')
{
    return test()->post(actionUrl('import/import'), [
        'category' => $category,
        'file' => UploadedFile::fake()->createWithContent('translations.csv', $csv),
    ]);
}

it('imports the translations and adds the new messages', function () {
    $id = addMessage('Home', ['fr' => 'Accueil']);
    $this->actingAs(userWith([Translate::SAVE_TRANSLATIONS_PERMISSION, Translate::IMPORT_TRANSLATIONS_PERMISSION]));

    importCsv("Key,fr\nHome,Maison\nContact,Nous joindre\n")->assertSessionHasNoErrors();

    expect(translation($id, 'fr'))->toBe('Maison')
        ->and(translation(Translate::getInstance()->sourceMessage->getSourceMessageId('site', 'Contact'), 'fr'))->toBe('Nous joindre');
});

it('reads the files of spreadsheet apps', function () {
    $id = addMessage('Home');
    $this->actingAs(userWith([Translate::SAVE_TRANSLATIONS_PERMISSION, Translate::IMPORT_TRANSLATIONS_PERMISSION]));

    // A BOM, semicolons, a language name as the header, and an escaped formula
    importCsv("\xEF\xBB\xBFKey;français\nHome;'=Accueil\n")->assertSessionHasNoErrors();

    expect(translation($id, 'fr'))->toBe('=Accueil');
});

it('returns an error of the file when it can’t be imported', function () {
    $this->actingAs(userWith([Translate::SAVE_TRANSLATIONS_PERMISSION, Translate::IMPORT_TRANSLATIONS_PERMISSION]));

    // No language column: the page keeps the file (see Import.vue)
    importCsv("Foo,Bar\nx,y\n")->assertSessionHasErrors('file');
});

it('refuses new HTML without the Save HTML permission', function () {
    $id = addMessage('Home', ['fr' => 'Accueil']);
    $this->actingAs(userWith([Translate::SAVE_TRANSLATIONS_PERMISSION, Translate::IMPORT_TRANSLATIONS_PERMISSION]));

    importCsv("Key,fr\nHome,<img src=x onerror=alert(1)>\n")->assertSessionHasErrors('file');

    expect(translation($id, 'fr'))->toBe('Accueil');
});

it('only imports the languages the user can save', function () {
    $id = addMessage('Home', ['fr' => 'Accueil', 'en-US' => 'Home']);
    $this->actingAs(userWith([
        Translate::SAVE_TRANSLATIONS_PERMISSION,
        Translate::IMPORT_TRANSLATIONS_PERMISSION,
        ONLY_SOME_LANGUAGES,
        PermissionHelper::languagePermission('fr'),
    ]));

    importCsv("Key,fr,en-US\nHome,Maison,House\nContact,Nous joindre,Contact us\n")->assertSessionHasNoErrors();
    expect(translation($id, 'fr'))->toBe('Maison')
        ->and(translation($id, 'en-US'))->toBe('Home');
    // Also in a new message
    $newId = Translate::getInstance()->sourceMessage->getSourceMessageId('site', 'Contact');
    expect(translation($newId, 'fr'))->toBe('Nous joindre')
        ->and(translation($newId, 'en-US'))->toBeNull();

    importCsv("Key,en-US\nHome,House\n")->assertSessionHasErrors('file');
});

it('only imports in the categories the user can access', function () {
    $this->actingAs(userWith([
        Translate::SAVE_TRANSLATIONS_PERMISSION,
        Translate::IMPORT_TRANSLATIONS_PERMISSION,
        ONLY_SOME_CATEGORIES,
        PermissionHelper::categoryPermission('site'),
    ]));

    // Like an unknown category
    importCsv("Key,fr\nHello,Bonjour\n", 'emails')->assertStatus(400);

    expect(Translate::getInstance()->sourceMessage->getSourceMessageId('emails', 'Hello'))->toBeNull();
});

it('tells the counts and the ignored columns', function () {
    addMessage('Home', ['fr' => 'Accueil']);
    $this->actingAs(userWith([Translate::SAVE_TRANSLATIONS_PERMISSION, Translate::IMPORT_TRANSLATIONS_PERMISSION]));

    test()->post(actionUrl('import/import'), [
        'category' => 'site',
        'file' => UploadedFile::fake()->createWithContent('translations.csv', "Key,Notes,French,Deutsch\nHome,x,Maison,Haus\nContact,y,Nous joindre,Kontakt\n"),
    ], ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJson(['message' => '1 translation added. 1 translation updated. 1 key created. Ignored columns: Notes, Deutsch.']);
});

it('refuses a file with only languages the user can’t save', function () {
    $id = addMessage('Home', ['fr' => 'Accueil', 'en-US' => 'Home']);
    $this->actingAs(userWith([
        Translate::SAVE_TRANSLATIONS_PERMISSION,
        Translate::IMPORT_TRANSLATIONS_PERMISSION,
        ONLY_SOME_LANGUAGES,
        PermissionHelper::languagePermission('fr'),
    ]));

    importCsv("Key,English (United States),fr-CA\nHome,House,Maison\n")
        ->assertSessionHasErrors(['file' => 'You aren’t allowed to save the translations of the languages of this file (en-US, fr-CA).']);

    expect(translation($id, 'en-US'))->toBe('Home')
        ->and(translation($id, 'fr-CA'))->toBeNull();
});

it('imports the unchanged HTML without the Save HTML permission', function () {
    $id = addMessage('Home', ['fr' => '<b>Accueil</b>', 'fr-CA' => 'Accueil']);
    $this->actingAs(userWith([Translate::SAVE_TRANSLATIONS_PERMISSION, Translate::IMPORT_TRANSLATIONS_PERMISSION]));

    // E.g. an export of the category, with other translations changed
    importCsv("Key,fr,fr-CA\nHome,<b>Accueil</b>,Page d’accueil\n")->assertSessionHasNoErrors();

    expect(translation($id, 'fr'))->toBe('<b>Accueil</b>')
        ->and(translation($id, 'fr-CA'))->toBe('Page d’accueil');
});

it('refuses HTML in a new message without the Save HTML permission', function () {
    $this->actingAs(userWith([Translate::SAVE_TRANSLATIONS_PERMISSION, Translate::IMPORT_TRANSLATIONS_PERMISSION]));

    // Nothing is imported, not even the other rows
    importCsv("Key,fr\nContact,Nous joindre\nNew,<script>alert(1)</script>\n")
        ->assertSessionHasErrors(['file' => 'You aren’t allowed to save HTML in the translations (“<script>alert(1)</script>” of “New”).']);

    expect(Translate::getInstance()->sourceMessage->getSourceMessageId('site', 'Contact'))->toBeNull()
        ->and(Translate::getInstance()->sourceMessage->getSourceMessageId('site', 'New'))->toBeNull();
});

it('imports new HTML with the Save HTML permission', function () {
    $id = addMessage('Home', ['fr' => 'Accueil']);
    $this->actingAs(userWith([Translate::SAVE_TRANSLATIONS_PERMISSION, Translate::IMPORT_TRANSLATIONS_PERMISSION, Translate::SAVE_HTML_TRANSLATIONS_PERMISSION]));

    importCsv("Key,fr\nHome,<b>Accueil</b>\n")->assertSessionHasNoErrors();

    expect(translation($id, 'fr'))->toBe('<b>Accueil</b>');
});

it('lists the headers of the site languages on the import page', function () {
    $this->actingAs(userWith([Translate::SAVE_TRANSLATIONS_PERMISSION, Translate::IMPORT_TRANSLATIONS_PERMISSION]));

    $response = $this->get(Url::cpUrl('translations-admin/import-messages'));

    preg_match('/<script data-page="app" type="application\/json">(.*?)<\/script>/s', $response->assertOk()->getContent(), $matches);
    $page = json_decode($matches[1] ?? 'null', true);

    expect($page['component'] ?? null)->toBe('translations-admin/Import')
        ->and($page['props']['languageHeaders'] ?? null)->toBe([
            'en-US' => ['English (United States)', 'anglais (États-Unis)', 'en-US'],
            'fr' => ['français', 'French', 'fr'],
            'fr-CA' => ['français (Canada)', 'French (Canada)', 'fr-CA'],
        ]);
});
