<?php

use CraftCms\Aliases\Aliases;
use CraftCms\Cms\Support\Url;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use mutation\translate\helpers\LocaleHelper;
use mutation\translate\helpers\PermissionHelper;
use mutation\translate\helpers\TranslationFileHelper;
use mutation\translate\models\Message;
use mutation\translate\models\SourceMessage;
use mutation\translate\Translate;

beforeEach(function () {
    $this->langPath = sys_get_temp_dir().'/translations-admin-tests-'.bin2hex(random_bytes(4));
    File::ensureDirectoryExists($this->langPath);
    $this->app->useLangPath($this->langPath);
});

afterEach(function () {
    File::deleteDirectory($this->langPath);
});

function langFile(string $language, string $category): string
{
    return test()->langPath."/{$language}/{$category}.php";
}

it('exports the translations, not the empty ones', function () {
    addMessage('Home', ['fr' => 'Accueil']);
    addMessage('Contact', ['fr' => '  ']);

    expect(Translate::getInstance()->export->exportDatabaseTranslationsToPhp(['site']))->toBe(1)
        ->and(include langFile('fr', 'site'))->toBe(['Home' => 'Accueil'])
        // No file without translations
        ->and(langFile('en-US', 'site'))->not->toBeFile();
});

it('empties the file of a category without translations', function () {
    File::ensureDirectoryExists($this->langPath.'/fr');
    File::put(langFile('fr', 'emails'), "<?php\n\nreturn ['Old' => 'Ancien'];\n");

    Translate::getInstance()->export->exportDatabaseTranslationsToPhp();

    expect(include langFile('fr', 'emails'))->toBe([]);
});

it('only exports the chosen categories and languages', function () {
    addMessage('Home', ['fr' => 'Accueil', 'en-US' => 'Home']);
    addMessage('Hello', ['fr' => 'Bonjour'], 'emails');

    Translate::getInstance()->export->exportDatabaseTranslationsToPhp(['site'], ['fr']);

    expect(langFile('fr', 'site'))->toBeFile()
        ->and(langFile('en-US', 'site'))->not->toBeFile()
        ->and(langFile('fr', 'emails'))->not->toBeFile();
});

it('imports the files in the empty translations', function () {
    $home = addMessage('Home', ['fr' => 'Accueil']);
    $contact = addMessage('Contact');
    File::ensureDirectoryExists($this->langPath.'/fr');
    File::put(langFile('fr', 'site'), "<?php\n\nreturn ['Home' => 'Maison', 'Contact' => 'Nous joindre', 'New' => 'Nouveau'];\n");

    Translate::getInstance()->import->importPhpTranslationsToDatabase(['site'], ['fr']);

    expect(translation($home, 'fr'))->toBe('Accueil')
        ->and(translation($contact, 'fr'))->toBe('Nous joindre')
        ->and(translation(Translate::getInstance()->sourceMessage->getSourceMessageId('site', 'New'), 'fr'))->toBe('Nouveau');
});

/**
 * Writes a PHP translation file
 */
function phpFilesWrite(string $language, string $category, array|string $translations): void
{
    File::ensureDirectoryExists(dirname(langFile($language, $category)));
    File::put(langFile($language, $category), is_string($translations) ? $translations : '<?php return '.var_export($translations, true).';');
}

/**
 * The translations of a PHP file, sorted by key
 */
function phpFilesRead(string $language, string $category): array
{
    $translations = include langFile($language, $category);
    ksort($translations);

    return $translations;
}

/**
 * Inserts a message and its translations directly in the database, like rows of a removed language or category
 *
 * @param  array<string, string|null>  $translations
 */
function phpFilesInsertRaw(string $category, string $message, array $translations = []): int
{
    $now = '2020-01-01 00:00:00';
    $id = (int) DB::table(SourceMessage::TABLE)->insertGetId(['category' => $category, 'message' => $message, 'dateCreated' => $now, 'dateUpdated' => $now, 'uid' => (string) Str::uuid()]);
    foreach ($translations as $language => $translation) {
        DB::table(Message::TABLE)->insert(['id' => $id, 'language' => $language, 'translation' => $translation, 'dateCreated' => $now, 'dateUpdated' => $now, 'uid' => (string) Str::uuid()]);
    }

    return $id;
}

function phpFilesMessageId(string $message, string $category = 'site'): ?int
{
    return Translate::getInstance()->sourceMessage->getSourceMessageId($category, $message);
}

it('exports every category and language to lang/<language>/<category>.php', function () {
    $messages = Translate::getInstance()->messages;
    $messages->addMessage('Translated', 'site', ['fr-CA' => 'Traduit']);
    $messages->addMessage('Emoji 🎉', 'site', ['fr-CA' => 'Émoji 🎉']);
    $messages->addMessage('Other category', 'emails', ['fr-CA' => 'Autre']);
    phpFilesInsertRaw('site', 'Without translation rows');

    expect(Translate::getInstance()->export->exportDatabaseTranslationsToPhp())->toBe(3)
        ->and(phpFilesRead('fr-CA', 'site'))->toBe(['Emoji 🎉' => 'Émoji 🎉', 'Translated' => 'Traduit'])
        ->and(phpFilesRead('fr-CA', 'emails'))->toBe(['Other category' => 'Autre'])
        ->and(file_get_contents(langFile('fr-CA', 'site')))->toStartWith("<?php\n\nreturn ")
        // The languages without translations have no file
        ->and(langFile('en-US', 'site'))->not->toBeFile()
        ->and(langFile('fr', 'site'))->not->toBeFile();
});

it('doesn’t export the languages without a site', function () {
    phpFilesInsertRaw('site', 'Old language', ['de' => 'Alt', 'fr-CA' => 'Vieux']);

    expect(Translate::getInstance()->export->exportDatabaseTranslationsToPhp())->toBe(1)
        ->and(phpFilesRead('fr-CA', 'site'))->toBe(['Old language' => 'Vieux'])
        ->and(langFile('de', 'site'))->not->toBeFile();
});

it('imports back the exported translations', function () {
    Translate::getInstance()->messages->addMessage('Translated', 'site', ['fr-CA' => 'Traduit']);
    phpFilesInsertRaw('site', 'Without translation rows');
    Translate::getInstance()->export->exportDatabaseTranslationsToPhp();

    Translate::getInstance()->messages->deleteAllMessages();
    Translate::getInstance()->import->importPhpTranslationsToDatabase();

    expect(translation(phpFilesMessageId('Translated'), 'fr-CA'))->toBe('Traduit')
        // Not in the files anymore (5.0.0)
        ->and(phpFilesMessageId('Without translation rows'))->toBeNull();
});

it('only fills the empty translations, with the file of a parent language not imported as a fallback', function () {
    $existing = addMessage('Existing', ['fr-CA' => 'Gardé']);
    phpFilesWrite('fr-CA', 'site', ['Existing' => 'Remplacé ?', 'From file' => 'Du fichier', '123' => 'Numérique']);
    phpFilesWrite('en', 'site', ['From file' => 'From the en fallback file']);

    expect(Translate::getInstance()->import->importPhpTranslationsToDatabase())->toBe(3)
        ->and(translation($existing, 'fr-CA'))->toBe('Gardé')
        ->and(translation(phpFilesMessageId('From file'), 'fr-CA'))->toBe('Du fichier')
        // en-US falls back to the en file
        ->and(translation(phpFilesMessageId('From file'), 'en-US'))->toBe('From the en fallback file')
        ->and(translation(phpFilesMessageId('123'), 'fr-CA'))->toBe('Numérique')
        // Importing again changes nothing
        ->and(Translate::getInstance()->import->importPhpTranslationsToDatabase())->toBe(0);
});

it('doesn’t copy the file of a parent language imported too: the site falls back to its translations', function () {
    phpFilesWrite('fr', 'site', ['Hello' => 'Bonjour']);

    expect(Translate::getInstance()->import->importPhpTranslationsToDatabase())->toBe(1)
        ->and(translation(phpFilesMessageId('Hello'), 'fr'))->toBe('Bonjour')
        // Still empty: shown in French, and changed with it
        ->and(translation(phpFilesMessageId('Hello'), 'fr-CA'))->toBeNull()
        ->and(\CraftCms\Cms\t('Hello', category: 'site', locale: 'fr-CA'))->toBe('Bonjour')
        // Unless French isn't imported (e.g. by a translator of French (Canada) only)
        ->and(Translate::getInstance()->import->importPhpTranslationsToDatabase(languages: ['fr-CA']))->toBe(1)
        ->and(translation(phpFilesMessageId('Hello'), 'fr-CA'))->toBe('Bonjour');
});

it('uses the files of the parents in the order Craft falls back to them', function () {
    expect(LocaleHelper::parentLocales('sr-Latn-RS'))->toBe(['sr-Latn', 'sr'])
        ->and(LocaleHelper::parentLocales('zh-Hant-TW'))->toBe(['zh-Hant', 'zh'])
        ->and(LocaleHelper::parentLocales('fr'))->toBe([]);
});

it('skips the values of the files that aren’t translations', function () {
    phpFilesWrite('fr-CA', 'site', ['First' => 'Premier', 'Nested' => ['not' => 'a string'], 'Last' => 'Dernier']);

    expect(Translate::getInstance()->import->importPhpTranslationsToDatabase())->toBe(2)
        ->and(translation(phpFilesMessageId('First'), 'fr-CA'))->toBe('Premier')
        ->and(translation(phpFilesMessageId('Last'), 'fr-CA'))->toBe('Dernier')
        ->and(phpFilesMessageId('Nested'))->toBeNull();
});

it('skips the files that aren’t arrays', function () {
    phpFilesWrite('fr-CA', 'site', "<?php return 'Not an array';");
    phpFilesWrite('fr-CA', 'emails', ['Kept' => 'Gardé']);

    expect(Translate::getInstance()->import->importPhpTranslationsToDatabase())->toBe(1)
        ->and(DB::table(SourceMessage::TABLE)->count())->toBe(1)
        ->and(translation(phpFilesMessageId('Kept', 'emails'), 'fr-CA'))->toBe('Gardé');
});

it('doesn’t export the categories that aren’t in the settings', function () {
    addMessage('Configured', ['fr-CA' => 'Configuré']);
    phpFilesInsertRaw('legacy', 'Removed from the settings', ['fr-CA' => 'Retiré']);

    expect(Translate::getInstance()->export->exportDatabaseTranslationsToPhp())->toBe(1)
        ->and(langFile('fr-CA', 'site'))->toBeFile()
        ->and(langFile('fr-CA', 'legacy'))->not->toBeFile();
});

it('fails cleanly on an invalid file', function () {
    phpFilesWrite('fr-CA', 'site', '<?php return [ broken');

    expect(Translate::getInstance()->import->importPhpTranslationsToDatabase())->toBeNull()
        ->and(DB::table(SourceMessage::TABLE)->count())->toBe(0);
});

it('fails cleanly when a file can’t be written', function () {
    addMessage('Translated', ['fr-CA' => 'Traduit']);
    // A file where the language folder should be
    File::put($this->langPath.'/fr-CA', 'not a folder');

    expect(Translate::getInstance()->export->exportDatabaseTranslationsToPhp())->toBeNull()
        ->and(file_get_contents($this->langPath.'/fr-CA'))->toBe('not a folder');
});

it('keeps the category files inside their language folder', function () {
    $folder = CraftCms\Cms\Support\File::normalizePath($this->langPath.'/fr-CA');

    expect(TranslationFileHelper::getCategoryFile('fr-CA', 'site'))->toBe($folder.DIRECTORY_SEPARATOR.'site.php')
        // Inside the language folder, like the categories with slashes were read
        ->and(TranslationFileHelper::getCategoryFile('fr-CA', 'forms/contact'))->toBe(CraftCms\Cms\Support\File::normalizePath("{$folder}/forms/contact.php"))
        ->and(TranslationFileHelper::getCategoryFile('fr-CA', 'forms/../site'))->toBe(CraftCms\Cms\Support\File::normalizePath("{$folder}/site.php"));

    foreach (['../escaped', '../../config/db', 'forms/../../escaped', '..\\escaped', "site\0"] as $category) {
        expect(TranslationFileHelper::getCategoryFile('fr-CA', $category))->toBeNull($category);
    }
    // The language is checked too
    expect(TranslationFileHelper::getCategoryFile('../fr-CA', 'site'))->toBeNull();
});

it('exports and imports the categories with subfolders of the config file', function () {
    // Refused by the settings page, but a config file can set them: they stay inside the language folder
    Translate::getInstance()->getSettings()->categories = ['site', 'forms/contact'];
    Translate::getInstance()->messages->addMessage('Subfolder', 'forms/contact', ['fr-CA' => 'Sous-dossier']);

    Translate::getInstance()->export->exportDatabaseTranslationsToPhp();
    expect((include langFile('fr-CA', 'forms/contact'))['Subfolder'])->toBe('Sous-dossier');

    Translate::getInstance()->messages->deleteAllMessages();
    Translate::getInstance()->import->importPhpTranslationsToDatabase();
    expect(translation(phpFilesMessageId('Subfolder', 'forms/contact'), 'fr-CA'))->toBe('Sous-dossier');
});

it('skips the categories that can’t be file names', function () {
    // E.g. set in the config file
    Translate::getInstance()->getSettings()->categories = ['site', '../escaped'];
    phpFilesInsertRaw('../escaped', 'Escaped', ['fr-CA' => 'Échappé']);
    addMessage('Home', ['fr-CA' => 'Accueil']);
    $outside = $this->langPath.'/escaped.php';
    File::put($outside, "<?php return ['Included' => 'Inclus'];");

    // The other categories are still exported
    expect(Translate::getInstance()->export->exportDatabaseTranslationsToPhp())->toBe(1)
        ->and(phpFilesRead('fr-CA', 'site'))->toBe(['Home' => 'Accueil'])
        // Not written outside the language folders
        ->and(file_get_contents($outside))->toBe("<?php return ['Included' => 'Inclus'];");

    Translate::getInstance()->import->importPhpTranslationsToDatabase();
    // Not included from outside the language folders
    expect(phpFilesMessageId('Included', '../escaped'))->toBeNull();
});

it('exports the chosen categories and languages from the utility', function () {
    addMessage('Home', ['fr' => 'Accueil', 'fr-CA' => 'Page d’accueil', 'en-US' => 'Home']);
    addMessage('Hello', ['fr' => 'Bonjour'], 'emails');
    $this->actingAs(userWith([Translate::PARSE_TEMPLATES_PERMISSION, Translate::PHP_TRANSLATION_FILES_PERMISSION, Translate::SAVE_TRANSLATIONS_PERMISSION]));

    $this->postJson(actionUrl('utilities/export'), ['categories' => ['site'], 'languages' => ['fr', 'fr-CA']])
        ->assertOk()
        ->assertJson(['message' => '2 translation(s) exported to PHP files.']);

    expect(phpFilesRead('fr', 'site'))->toBe(['Home' => 'Accueil'])
        ->and(phpFilesRead('fr-CA', 'site'))->toBe(['Home' => 'Page d’accueil'])
        ->and(langFile('en-US', 'site'))->not->toBeFile()
        ->and(langFile('fr', 'emails'))->not->toBeFile();
});

it('empties only the files of the chosen categories', function () {
    phpFilesWrite('fr', 'site', ['Old' => 'Ancien']);
    phpFilesWrite('fr', 'emails', ['Old' => 'Ancien']);
    $this->actingAs(userWith([Translate::PARSE_TEMPLATES_PERMISSION, Translate::PHP_TRANSLATION_FILES_PERMISSION, Translate::SAVE_TRANSLATIONS_PERMISSION]));

    $this->postJson(actionUrl('utilities/export'), ['categories' => ['site']])->assertOk();

    expect(include langFile('fr', 'site'))->toBe([])
        ->and(include langFile('fr', 'emails'))->toBe(['Old' => 'Ancien']);
});

it('refuses the categories the user can’t access in the utility', function () {
    $this->actingAs(userWith([
        Translate::PARSE_TEMPLATES_PERMISSION, Translate::PHP_TRANSLATION_FILES_PERMISSION,
        Translate::SAVE_TRANSLATIONS_PERMISSION,
        ONLY_SOME_CATEGORIES,
        PermissionHelper::categoryPermission('site'),
    ]));

    $this->postJson(actionUrl('utilities/export'), ['categories' => ['emails']])->assertStatus(400);
    $this->postJson(actionUrl('utilities/export'), ['languages' => ['de']])->assertStatus(400);

    expect(File::allFiles($this->langPath))->toBe([]);
});

it('imports the chosen categories and languages from the utility', function () {
    phpFilesWrite('fr', 'site', ['Home' => 'Accueil']);
    phpFilesWrite('fr-CA', 'site', ['Home' => 'Page d’accueil']);
    phpFilesWrite('fr', 'emails', ['Hello' => 'Bonjour']);
    $this->actingAs(userWith([Translate::PARSE_TEMPLATES_PERMISSION, Translate::PHP_TRANSLATION_FILES_PERMISSION, Translate::SAVE_TRANSLATIONS_PERMISSION]));

    $this->postJson(actionUrl('utilities/import'), ['categories' => ['site'], 'languages' => ['fr']])
        ->assertOk()
        ->assertJson(['message' => '1 translation(s) imported to the database.']);

    expect(translation(phpFilesMessageId('Home'), 'fr'))->toBe('Accueil')
        ->and(translation(phpFilesMessageId('Home'), 'fr-CA'))->toBeNull()
        ->and(phpFilesMessageId('Hello', 'emails'))->toBeNull();
});

it('needs the PHP files permission to import them', function () {
    phpFilesWrite('fr', 'site', ['Home' => 'Accueil']);
    $this->actingAs(userWith([Translate::PARSE_TEMPLATES_PERMISSION, Translate::SAVE_TRANSLATIONS_PERMISSION]));

    $this->postJson(actionUrl('utilities/import'))->assertForbidden();

    expect(phpFilesMessageId('Home'))->toBeNull();
});

it('only imports the PHP files of the languages the user can save', function () {
    phpFilesWrite('fr', 'site', ['Home' => 'Accueil']);
    phpFilesWrite('fr-CA', 'site', ['Home' => 'Page d’accueil']);
    phpFilesWrite('en-US', 'site', ['Home' => 'Home page']);
    $this->actingAs(userWith([
        Translate::PARSE_TEMPLATES_PERMISSION, Translate::PHP_TRANSLATION_FILES_PERMISSION,
        Translate::SAVE_TRANSLATIONS_PERMISSION,
        ONLY_SOME_LANGUAGES,
        PermissionHelper::languagePermission('fr'),
    ]));

    // Chosen languages the user can't save: nothing is imported
    $this->postJson(actionUrl('utilities/import'), ['languages' => ['fr', 'fr-CA']])
        ->assertStatus(400)
        ->assertJson(['message' => 'You aren’t allowed to save the translations of some of these languages.']);
    expect(phpFilesMessageId('Home'))->toBeNull();

    // Without languages: the ones the user can save
    $this->postJson(actionUrl('utilities/import'))->assertOk();
    $id = phpFilesMessageId('Home');
    expect(translation($id, 'fr'))->toBe('Accueil')
        ->and(translation($id, 'fr-CA'))->toBeNull()
        ->and(translation($id, 'en-US'))->toBeNull();
});

it('uses the lang folder, not the @translations folder of a Craft 5 project', function () {
    // Not read by Craft 6's translator
    $craft5Folder = $this->langPath.'-craft5';
    Aliases::set('@translations', $craft5Folder);
    addMessage('Home', ['fr' => 'Accueil']);

    expect(Translate::getInstance()->export->exportDatabaseTranslationsToPhp(['site']))->toBe(1)
        ->and(phpFilesRead('fr', 'site'))->toBe(['Home' => 'Accueil'])
        ->and($craft5Folder)->not->toBeDirectory()
        ->and(TranslationFileHelper::ignoredTranslationsFolder())->toBe($craft5Folder);
});

it('warns about the @translations folder of a Craft 5 project on the utilities page', function (?string $alias, ?string $warning) {
    if ($alias !== null) {
        Aliases::set('@translations', $alias === 'lang' ? lang_path() : base_path($alias));
    }
    $this->actingAs(userWith([Translate::PARSE_TEMPLATES_PERMISSION, Translate::PHP_TRANSLATION_FILES_PERMISSION]));

    $this->get(Url::cpUrl('translations-admin/translations-utilities'))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('ignoredTranslationsFolder', $warning));
})->with([
    'no alias' => [null, null],
    'the lang folder' => ['lang', null],
    // Relative to the project
    'another folder' => ['translations', 'translations'],
]);

it('needs the PHP files permission to export them', function () {
    phpFilesWrite('fr', 'site', ['Dev only' => 'Traduction du développeur']);
    $this->actingAs(userWith([Translate::PARSE_TEMPLATES_PERMISSION, Translate::SAVE_TRANSLATIONS_PERMISSION]));

    // The export replaces the files the site falls back to
    $this->postJson(actionUrl('utilities/export'), ['categories' => ['site'], 'languages' => ['fr']])->assertForbidden();

    expect(phpFilesRead('fr', 'site'))->toBe(['Dev only' => 'Traduction du développeur']);
});

it('only exports the PHP files of the languages the user can save', function () {
    addMessage('Home', ['fr' => 'Accueil', 'en-US' => 'Home page']);
    phpFilesWrite('en-US', 'site', ['Dev only' => 'Developer translation']);
    $this->actingAs(userWith([
        Translate::PARSE_TEMPLATES_PERMISSION, Translate::PHP_TRANSLATION_FILES_PERMISSION,
        Translate::SAVE_TRANSLATIONS_PERMISSION,
        ONLY_SOME_LANGUAGES,
        PermissionHelper::languagePermission('fr'),
    ]));

    $this->postJson(actionUrl('utilities/export'), ['categories' => ['site'], 'languages' => ['en-US']])
        ->assertStatus(400)
        ->assertJson(['message' => 'You aren’t allowed to save the translations of some of these languages.']);
    expect(phpFilesRead('en-US', 'site'))->toBe(['Dev only' => 'Developer translation']);

    // By default, the languages the user can save
    $this->postJson(actionUrl('utilities/export'), ['categories' => ['site']])->assertOk();
    expect(phpFilesRead('fr', 'site'))->toBe(['Home' => 'Accueil'])
        ->and(phpFilesRead('en-US', 'site'))->toBe(['Dev only' => 'Developer translation']);
});
