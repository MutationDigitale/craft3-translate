<?php

use CraftCms\Cms\Console\Application as CraftConsole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use mutation\translate\console\commands\DeleteCommand;
use mutation\translate\console\commands\ExportCommand;
use mutation\translate\console\commands\ImportCommand;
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

it('runs the commands of the previous versions with `php craft`', function (string $name, string $class) {
    $console = new CraftConsole($this->app, $this->app['events'], 'test');
    $console->resolveCommands([ImportCommand::class, ExportCommand::class, DeleteCommand::class]);

    expect($console->find($name))->toBeInstanceOf($class);
})->with([
    ['translations-admin/utilities/import', ImportCommand::class],
    ['translations-admin/utilities/export', ExportCommand::class],
    ['translations-admin/utilities/delete', DeleteCommand::class],
    ['translations-admin:import', ImportCommand::class],
]);
