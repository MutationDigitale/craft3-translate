<?php

use CraftCms\Cms\User\Models\User;
use mutation\translate\helpers\PermissionHelper;
use mutation\translate\Translate;

function saveTranslations(array $translations, array $originals = [], bool $overwrite = false)
{
    return test()->postJson(actionUrl('messages/save'), ['translations' => $translations, 'originals' => $originals, 'overwrite' => $overwrite]);
}

it('needs the Save translations permission', function () {
    $id = addMessage('Home', ['fr' => 'Accueil']);
    $this->actingAs(userWith());

    saveTranslations(['fr' => [$id => 'Maison']])->assertForbidden();

    expect(translation($id, 'fr'))->toBe('Accueil');
});

it('saves translations', function () {
    $id = addMessage('Home', ['fr' => 'Accueil']);
    $this->actingAs(userWith([Translate::SAVE_TRANSLATIONS_PERMISSION]));

    saveTranslations(['fr' => [$id => 'Maison']])->assertOk()->assertJson(['success' => true]);

    expect(translation($id, 'fr'))->toBe('Maison');
});

it('keeps the spaces and line breaks around a translation', function () {
    $id = addMessage('Hello ');
    $this->actingAs(userWith([Translate::SAVE_TRANSLATIONS_PERMISSION]));

    // Laravel trims the inputs of the other requests
    saveTranslations(['fr' => [$id => "  Bonjour \n"]])->assertJson(['success' => true]);

    expect(translation($id, 'fr'))->toBe("  Bonjour \n");
});

it('saves a blank translation as empty', function () {
    $id = addMessage('Home', ['fr' => 'Accueil']);
    $this->actingAs(userWith([Translate::SAVE_TRANSLATIONS_PERMISSION]));

    saveTranslations(['fr' => [$id => '  ']])->assertJson(['success' => true]);

    expect(translation($id, 'fr'))->toBeNull();
});

it('returns the translations changed by someone else as conflicts', function () {
    $id = addMessage('Home', ['fr' => 'Accueil']);
    $this->actingAs(userWith([Translate::SAVE_TRANSLATIONS_PERMISSION]));
    // Changed since the page was loaded
    Translate::getInstance()->messages->saveTranslations(['fr' => [$id => 'Page d’accueil']]);

    saveTranslations(['fr' => [$id => 'Maison']], ['fr' => [$id => 'Accueil']])
        ->assertJson(['conflicts' => [['id' => $id, 'language' => 'fr', 'translation' => 'Page d’accueil']]]);
    expect(translation($id, 'fr'))->toBe('Page d’accueil');

    saveTranslations(['fr' => [$id => 'Maison']], ['fr' => [$id => 'Accueil']], overwrite: true)->assertJson(['conflicts' => []]);
    expect(translation($id, 'fr'))->toBe('Maison');
});

it('has no conflict after saving a blank translation', function () {
    $id = addMessage('Home', ['fr' => 'Accueil']);
    $this->actingAs(userWith([Translate::SAVE_TRANSLATIONS_PERMISSION]));

    saveTranslations(['fr' => [$id => '  ']], ['fr' => [$id => 'Accueil']]);
    // The page keeps the blank value as the original one
    saveTranslations(['fr' => [$id => 'Maison']], ['fr' => [$id => '  ']])->assertJson(['conflicts' => []]);

    expect(translation($id, 'fr'))->toBe('Maison');
});

it('only saves the languages the user can save', function () {
    $id = addMessage('Home', ['fr' => 'Accueil', 'en-US' => 'Home']);
    $this->actingAs(userWith([
        Translate::SAVE_TRANSLATIONS_PERMISSION,
        ONLY_SOME_LANGUAGES,
        PermissionHelper::languagePermission('fr'),
    ]));

    saveTranslations(['en-US' => [$id => 'House']])->assertJson(['success' => false]);
    expect(translation($id, 'en-US'))->toBe('Home');

    saveTranslations(['fr' => [$id => 'Maison']])->assertJson(['success' => true]);
    expect(translation($id, 'fr'))->toBe('Maison');
});

it('only saves the categories the user can access', function () {
    $siteId = addMessage('Home', ['fr' => 'Accueil']);
    $emailId = addMessage('Hello', ['fr' => 'Bonjour'], 'emails');
    $this->actingAs(userWith([
        Translate::SAVE_TRANSLATIONS_PERMISSION,
        ONLY_SOME_CATEGORIES,
        PermissionHelper::categoryPermission('site'),
    ]));

    saveTranslations(['fr' => [$siteId => 'Maison', $emailId => 'Salut']])->assertJson(['success' => false]);

    expect(translation($siteId, 'fr'))->toBe('Maison')
        ->and(translation($emailId, 'fr'))->toBe('Bonjour');
});

it('needs the Save HTML permission for new HTML', function () {
    $id = addMessage('Home', ['fr' => '<b>Accueil</b>']);
    $this->actingAs(userWith([Translate::SAVE_TRANSLATIONS_PERMISSION]));

    saveTranslations(['fr' => [$id => '<img src=x onerror=alert(1)>']])->assertJson(['success' => false]);
    expect(translation($id, 'fr'))->toBe('<b>Accueil</b>');

    // The HTML already saved can be sent again
    saveTranslations(['fr' => [$id => '<b>Accueil</b>']])->assertJson(['success' => true]);
});

it('saves HTML with the Save HTML permission', function () {
    $id = addMessage('Home', ['fr' => 'Accueil']);
    $this->actingAs(userWith([Translate::SAVE_TRANSLATIONS_PERMISSION, Translate::SAVE_HTML_TRANSLATIONS_PERMISSION]));

    saveTranslations(['fr' => [$id => '<i>Accueil</i>']])->assertJson(['success' => true]);

    expect(translation($id, 'fr'))->toBe('<i>Accueil</i>');
});

it('refuses invalid translations', function () {
    $this->actingAs(userWith([Translate::SAVE_TRANSLATIONS_PERMISSION]));

    $this->postJson(actionUrl('messages/save'), ['translations' => 'x'])->assertStatus(400);
    $this->postJson(actionUrl('messages/save'), ['translations' => ['fr' => [1 => ['x']]]])->assertStatus(400);
});

it('needs the plugin access', function () {
    $id = addMessage('Home', ['fr' => 'Accueil']);
    $this->actingAs(User::factory()->withPermissions(['accessCp', Translate::SAVE_TRANSLATIONS_PERMISSION])->create());

    saveTranslations(['fr' => [$id => 'Maison']])->assertForbidden();

    expect(translation($id, 'fr'))->toBe('Accueil');
});

it('only saves the messages of the categories of the settings', function () {
    $allowed = addMessage('Allowed');
    $legacy = addMessage('Legacy category', ['fr' => 'Ancienne catégorie'], 'legacy');
    $this->actingAs(userWith([Translate::SAVE_TRANSLATIONS_PERMISSION]));

    saveTranslations(['fr' => [$allowed => 'Permis']])->assertExactJson(['success' => true, 'conflicts' => [], 'deleted' => []]);
    expect(translation($allowed, 'fr'))->toBe('Permis');

    saveTranslations(['fr' => [$allowed => 'Encore', $legacy => 'Modifié']])->assertJson(['success' => false]);
    expect(translation($allowed, 'fr'))->toBe('Encore')
        ->and(translation($legacy, 'fr'))->toBe('Ancienne catégorie');
});

it('ignores the messages deleted in the meantime', function () {
    $id = addMessage('Home');
    $this->actingAs(userWith([Translate::SAVE_TRANSLATIONS_PERMISSION]));

    // E.g. by another user: it doesn't make every following save fail
    saveTranslations(['fr' => [$id => 'Accueil', 999999 => 'Supprimé'], 'en-US' => [999999 => 'Deleted']])
        // Returned once, so the page tells that their changes weren't saved
        ->assertJson(['success' => true, 'deleted' => [999999]]);

    expect(translation($id, 'fr'))->toBe('Accueil');
});

it('saves nothing when a translation is invalid', function () {
    $id = addMessage('Home');
    $this->actingAs(userWith([Translate::SAVE_TRANSLATIONS_PERMISSION]));

    // The valid translations were still saved before 5.0
    saveTranslations(['fr' => [$id => ['x']], 'en-US' => [$id => 'Home page']])->assertStatus(400);

    expect(translation($id, 'fr'))->toBeNull()
        ->and(translation($id, 'en-US'))->toBeNull();
});
