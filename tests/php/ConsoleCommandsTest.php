<?php

use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Console\Application as CraftConsole;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use mutation\translate\console\commands\DeleteCommand;
use mutation\translate\console\commands\ExportCommand;
use mutation\translate\console\commands\ImportCommand;
use mutation\translate\console\commands\ParseTemplatesCommand;
use mutation\translate\models\SourceMessage;
use mutation\translate\Translate;

/**
 * The `translations-admin:*` commands, and the `translations-admin/utilities/*` ones of the previous versions
 */
beforeEach(function () {
    $this->langPath = sys_get_temp_dir().'/translations-admin-console-'.bin2hex(random_bytes(4));
    File::ensureDirectoryExists($this->langPath);
    $this->app->useLangPath($this->langPath);
});

afterEach(function () {
    File::deleteDirectory($this->langPath);
});

it('exports the translations to the PHP files, and imports them', function (string $export, string $import) {
    $id = addMessage('Hello', ['fr-CA' => 'Bonjour', 'en-US' => 'Hi']);

    $this->artisan($export)->expectsOutputToContain('2 translation(s) exported to PHP files.')->assertSuccessful();
    expect(include $this->langPath.'/fr-CA/site.php')->toBe(['Hello' => 'Bonjour']);

    Translate::getInstance()->messages->deleteAllMessages();

    $this->artisan($import)->expectsOutputToContain('2 translation(s) imported to the database.')->assertSuccessful();
    expect(translation(Translate::getInstance()->sourceMessage->getSourceMessageId('site', 'Hello'), 'fr-CA'))->toBe('Bonjour');
})->with([
    'the commands' => ['translations-admin:export', 'translations-admin:import'],
    // `php craft translations-admin/utilities/*` runs the `craft:` aliases (see the next test)
    'the commands of the previous versions' => ['craft:translations-admin/utilities/export', 'craft:translations-admin/utilities/import'],
]);

it('fails when the PHP files can’t be imported', function () {
    File::ensureDirectoryExists($this->langPath.'/fr');
    File::put($this->langPath.'/fr/site.php', '<?php return [ broken');

    $this->artisan('translations-admin:import')
        ->expectsOutputToContain('Translations couldn’t be imported to the database.')
        ->assertFailed();
});

it('only exports the PHP files where admin changes are allowed', function () {
    addMessage('Hello', ['fr' => 'Bonjour']);
    app(GeneralConfig::class)->allowAdminChanges = false;

    $this->artisan('translations-admin:export')
        ->expectsOutputToContain('admin changes aren’t allowed in this environment')
        ->assertFailed();
    expect(File::exists($this->langPath.'/fr/site.php'))->toBeFalse();
});

it('fails when the PHP files can’t be exported', function () {
    addMessage('Hello', ['fr' => 'Bonjour']);
    // A file where the language folder should be
    File::put($this->langPath.'/fr', 'not a folder');

    $this->artisan('translations-admin:export')
        ->expectsOutputToContain('Translations couldn’t be exported to PHP files.')
        ->assertFailed();
});

it('deletes all the translations', function (string $command) {
    addMessage('Hello', ['fr' => 'Bonjour']);
    addMessage('Goodbye', [], 'emails');

    $this->artisan($command)->expectsOutputToContain('All translations deleted.')->assertSuccessful();

    expect(DB::table(SourceMessage::TABLE)->count())->toBe(0);
})->with(['translations-admin:delete', 'craft:translations-admin/utilities/delete']);

it('asks before deleting all the translations in production, unless forced', function () {
    addMessage('Hello', ['fr' => 'Bonjour']);
    $this->app->detectEnvironment(fn () => 'production');

    // Not confirmed when it can't ask (e.g. in a deploy script). Not with `$this->artisan()`: the prompts of the tests
    // depend on the environment
    expect(Artisan::call('translations-admin:delete', ['--no-interaction' => true]))->toBe(1);
    expect(DB::table(SourceMessage::TABLE)->count())->toBe(1);

    $this->artisan('translations-admin:delete --force')->assertSuccessful();
    expect(DB::table(SourceMessage::TABLE)->count())->toBe(0);
});

it('runs the commands of the previous versions with `php craft`', function (string $name, string $class) {
    $console = new CraftConsole($this->app, $this->app['events'], 'test');
    $console->resolveCommands([ImportCommand::class, ExportCommand::class, DeleteCommand::class, ParseTemplatesCommand::class]);

    expect($console->find($name))->toBeInstanceOf($class);
})->with([
    ['translations-admin/utilities/import', ImportCommand::class],
    ['translations-admin/utilities/export', ExportCommand::class],
    ['translations-admin/utilities/delete', DeleteCommand::class],
    ['translations-admin/utilities/parse', ParseTemplatesCommand::class],
    ['translations-admin:import', ImportCommand::class],
]);

it('only exports and imports the chosen categories and languages', function (string $export, string $import) {
    $langPath = sys_get_temp_dir().'/translations-admin-tests-'.bin2hex(random_bytes(4));
    File::ensureDirectoryExists($langPath);
    $this->app->useLangPath($langPath);
    try {
        $home = addMessage('Home', ['fr' => 'Accueil', 'fr-CA' => 'Page d’accueil']);
        addMessage('Hello', ['fr' => 'Bonjour'], 'emails');

        $this->artisan("{$export} --category=site --language=fr")
            ->expectsOutputToContain('1 translation(s) exported to PHP files.')
            ->assertSuccessful();
        expect(include "{$langPath}/fr/site.php")->toBe(['Home' => 'Accueil'])
            ->and("{$langPath}/fr-CA/site.php")->not->toBeFile()
            ->and("{$langPath}/fr/emails.php")->not->toBeFile();

        // Every category and language by default
        $this->artisan($export)->expectsOutputToContain('3 translation(s) exported to PHP files.')->assertSuccessful();

        Translate::getInstance()->messages->deleteAllMessages();
        // Separated by commas, like the commands of the previous versions
        $this->artisan("{$import} --category=site --language=fr-CA,fr")
            ->expectsOutputToContain('2 translation(s) imported to the database.')
            ->assertSuccessful();
        $id = Translate::getInstance()->sourceMessage->getSourceMessageId('site', 'Home');
        expect(translation($id, 'fr'))->toBe('Accueil')
            ->and(translation($id, 'fr-CA'))->toBe('Page d’accueil')
            ->and(Translate::getInstance()->sourceMessage->getSourceMessageId('emails', 'Hello'))->toBeNull();
    } finally {
        File::deleteDirectory($langPath);
    }
})->with([
    'new names' => ['translations-admin:export', 'translations-admin:import'],
    'names of the previous versions' => ['craft:translations-admin/utilities/export', 'craft:translations-admin/utilities/import'],
]);

it('refuses an unknown category or a language without a site, and doesn’t export or import anything', function (string $command, string $options, string $error) {
    $langPath = sys_get_temp_dir().'/translations-admin-tests-'.bin2hex(random_bytes(4));
    File::ensureDirectoryExists($langPath);
    $this->app->useLangPath($langPath);
    File::ensureDirectoryExists("{$langPath}/fr");
    file_put_contents("{$langPath}/fr/site.php", "<?php\n\nreturn ['Home' => 'Accueil'];\n");
    try {
        $this->artisan("{$command} {$options}")->expectsOutputToContain($error)->assertFailed();

        expect(DB::table(SourceMessage::TABLE)->count())->toBe(0)
            ->and(include "{$langPath}/fr/site.php")->toBe(['Home' => 'Accueil'])
            ->and(File::directories($langPath))->toBe(["{$langPath}/fr"]);
    } finally {
        File::deleteDirectory($langPath);
    }
})->with([
    'export, category' => ['translations-admin:export', '--category=site --category=unknown', 'Unknown categories: unknown.'],
    'export, language' => ['translations-admin:export', '--language=fr --language=de', 'Languages without a site: de.'],
    'import, category' => ['translations-admin:import', '--category=unknown', 'Unknown categories: unknown.'],
    'import, language' => ['translations-admin:import', '--language=de', 'Languages without a site: de.'],
]);
