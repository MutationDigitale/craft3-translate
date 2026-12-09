<?php

use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\Support\Facades\I18N as I18NFacade;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Facades\Template;
use CraftCms\Cms\Translation\I18N;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use mutation\translate\helpers\DbHelper;
use mutation\translate\models\Message;
use mutation\translate\models\SourceMessage;
use mutation\translate\services\DbMessageReader;
use mutation\translate\Translate;
use Yiisoft\Translator\Translator;

use function CraftCms\Cms\t;

/**
 * Creates the translator of Craft again (e.g. after changing the lang path, the fallback locale or the categories): the
 * message sources are added when it's resolved
 */
function messageSourceRebuildTranslator(): void
{
    app()->forgetInstance(Translator::class);
    app()->forgetInstance(I18N::class);
    Facade::clearResolvedInstances();
    app(DbMessageReader::class)->reset();
}

/**
 * Translates a message like a template does, with the `t` filter
 */
function messageSourceTranslateInTemplate(string $message, string $language, string $category = 'site'): string
{
    return Template::renderTwigString('{{ message|t(category, {}, language) }}', compact('message', 'language', 'category'));
}

/**
 * The IDs of the source messages with this exact message
 *
 * @return int[]
 */
function messageSourceIds(string $message, string $category = 'site'): array
{
    return DB::table(SourceMessage::TABLE)->where('category', $category)->get(['id', 'message'])
        ->filter(fn ($row) => $row->message === $message)->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
}

/**
 * Adds the missing translations of every request (not only the site ones)
 */
function messageSourceAddMissing(): void
{
    $settings = Translate::getInstance()->getSettings();
    $settings->addMissingTranslations = true;
    $settings->addMissingSiteRequestOnly = false;
}

/**
 * Translates messages like Craft and PHP code do (e.g. the names of the sites and fields)
 */
function messageSourceTranslateOutsideTemplates(): void
{
    Sites::getPrimarySite()->getUiLabel();
    new PlainText(['name' => 'Field name'])->getUiLabel();
    t('From PHP', category: 'site');
}

describe('translations', function () {
    it('translates with the database translations of the plugin’s categories', function () {
        addMessage('Hello', ['fr-CA' => 'Bonjour']);
        addMessage('Thanks', ['fr' => 'Merci'], 'emails');

        expect(t('Hello', category: 'site', locale: 'fr-CA'))->toBe('Bonjour')
            ->and(I18NFacade::translate('Thanks', [], 'emails', 'fr'))->toBe('Merci')
            ->and(messageSourceTranslateInTemplate('Hello', 'fr-CA'))->toBe('Bonjour')
            // Untranslated: the message itself
            ->and(t('Hello', category: 'site', locale: 'en-US'))->toBe('Hello');
    });

    it('formats the translations with ICU', function () {
        addMessage('{count} items for {name}', ['fr' => '{count, plural, one{# article} other{# articles}} pour {name}']);

        expect(t('{count} items for {name}', ['count' => 1, 'name' => 'Ana'], 'site', 'fr'))->toBe('1 article pour Ana')
            ->and(t('{count} items for {name}', ['count' => 3, 'name' => 'Ana'], 'site', 'fr'))->toBe('3 articles pour Ana');
    });

    it('needs a doubled apostrophe before a placeholder', function () {
        addMessage('Welcome to {site}', ['fr' => 'Bienvenue à l’accueil de l\'\'{site}', 'fr-CA' => 'Bienvenue à l\'{site}']);

        expect(t('Welcome to {site}', ['site' => 'Acme'], 'site', 'fr'))->toBe('Bienvenue à l’accueil de l\'Acme')
            // A single apostrophe quotes the placeholder, like the other translations of Craft 6
            ->and(t('Welcome to {site}', ['site' => 'Acme'], 'site', 'fr-CA'))->toBe('Bienvenue à l{site}');
    });

    it('returns an invalid ICU translation as it is instead of failing', function () {
        addMessage('Hello {name}', ['fr' => 'Bonjour {name']);
        Log::spy();

        expect(t('Hello {name}', ['name' => 'Ana'], 'site', 'fr'))->toBe('Bonjour {name');
        Log::shouldHaveReceived('warning')->withArgs(fn ($message) => str_contains($message, 'Bonjour {name'));
    });

    it('doesn’t translate the categories with other characters, and logs a warning', function () {
        config()->set('craft.translations-admin.categories', ['site', 'forms/contact']);
        Translate::getInstance()->getSettings()->categories = ['site', 'forms/contact'];
        addMessage('Send', ['fr' => 'Envoyer'], 'forms/contact');
        addMessage('Home', ['fr' => 'Accueil']);
        Log::spy();

        messageSourceRebuildTranslator();

        expect(t('Send', category: 'forms/contact', locale: 'fr'))->toBe('Send')
            ->and(t('Home', category: 'site', locale: 'fr'))->toBe('Accueil');
        Log::shouldHaveReceived('warning')->withArgs(fn ($message) => str_contains($message, '"forms/contact"'))->once();
    });
});

describe('fallbacks of an empty translation', function () {
    beforeEach(function () {
        $this->langPath = sys_get_temp_dir().'/translations-admin-tests-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($this->langPath);
        $this->app->useLangPath($this->langPath);
        messageSourceRebuildTranslator();
    });

    afterEach(function () {
        File::deleteDirectory($this->langPath);
    });

    it('falls back to the PHP translation files of the site category', function () {
        File::ensureDirectoryExists($this->langPath.'/fr-CA');
        File::put($this->langPath.'/fr-CA/site.php', "<?php\n\nreturn ['Home' => 'Accueil (fichier)', 'Contact' => 'Contact (fichier)'];\n");
        addMessage('Home', ['fr-CA' => '']);
        addMessage('Contact', ['fr-CA' => 'Nous joindre']);

        expect(t('Home', category: 'site', locale: 'fr-CA'))->toBe('Accueil (fichier)')
            // The database wins over the files
            ->and(t('Contact', category: 'site', locale: 'fr-CA'))->toBe('Nous joindre');
    });

    it('falls back to the parent language', function () {
        addMessage('Home', ['fr' => 'Accueil', 'fr-CA' => ' ']);

        expect(t('Home', category: 'site', locale: 'fr-CA'))->toBe('Accueil');
    });

    it('formats a fallback in the language it falls back to', function () {
        addMessage('{count} items', ['fr' => '{count, plural, one{# article} other{# articles}}', 'fr-CA' => '']);

        expect(t('{count} items', ['count' => 2], 'site', 'fr-CA'))->toBe('2 articles');
    });

    it('falls back to the base language of the app’s fallback locale', function () {
        // `fr-CA` falls back to `fr`, not to `fr-CA` itself
        config()->set('app.fallback_locale', 'fr-CA');
        messageSourceRebuildTranslator();
        addMessage('Home', ['en-US' => '', 'fr' => 'Accueil', 'fr-CA' => 'Accueil (Canada)']);
        addMessage('Contact', ['en-US' => '']);

        expect(t('Home', category: 'site', locale: 'en-US'))->toBe('Accueil')
            // Without a translation anywhere: the message
            ->and(t('Contact', category: 'site', locale: 'en-US'))->toBe('Contact');
    });

    it('shows the message when the fallback locale is the base of the site language', function () {
        // Like `en-CA` and `fr-CA` sites: `en-US` falls back to `en`, the base of the default fallback locale (`en`)
        addMessage('Home', ['en-US' => '', 'fr' => 'Accueil']);

        expect(t('Home', category: 'site', locale: 'en-US'))->toBe('Home');
    });
});

describe('missing translations', function () {
    it('adds the missing translations', function () {
        messageSourceAddMissing();
        // The empty row must not exclude every message
        Translate::getInstance()->getSettings()->excludedMessages = [['message' => 'Submission triggered'], ['message' => '']];

        messageSourceTranslateInTemplate('Missing key', 'fr-CA');
        messageSourceTranslateInTemplate('Missing key', 'en-US');
        $ids = messageSourceIds('Missing key');
        expect($ids)->toHaveCount(1)
            ->and(translation($ids[0], 'fr-CA'))->toBeNull();

        messageSourceTranslateInTemplate('Form Submission triggered for x', 'fr-CA');
        expect(messageSourceIds('Form Submission triggered for x'))->toBe([]);

        messageSourceTranslateInTemplate('Not a translations category', 'fr-CA', 'app');
        expect(DB::table(SourceMessage::TABLE)->where('category', 'app')->count())->toBe(0);
    });

    it('adds the missing translations of the other categories of the plugin', function () {
        messageSourceAddMissing();

        messageSourceTranslateInTemplate('Missing email', 'fr', 'emails');

        expect(messageSourceIds('Missing email', 'emails'))->toHaveCount(1);
    });

    it('doesn’t add the missing translations when disabled', function () {
        messageSourceAddMissing();
        Translate::getInstance()->getSettings()->addMissingTranslations = false;

        messageSourceTranslateInTemplate('Disabled', 'fr-CA');

        expect(messageSourceIds('Disabled'))->toBe([]);
    });

    it('adds "0" as a message', function () {
        messageSourceAddMissing();

        // With the translator: Craft's I18N returns an empty string for "0" without looking it up
        app(Translator::class)->translate('0', [], 'site', 'fr-CA');

        expect(messageSourceIds('0'))->toHaveCount(1);
    });

    it('logs an excluded message once, at the debug level: Craft looks for it in each source and language', function () {
        messageSourceAddMissing();
        Translate::getInstance()->getSettings()->excludedMessages = ['Submission triggered for'];
        Log::spy();

        messageSourceTranslateInTemplate('Submission triggered for 42', 'fr-CA');
        messageSourceTranslateInTemplate('Submission triggered for 42', 'fr');

        Log::shouldHaveReceived('debug')->withArgs(fn (string $message) => str_starts_with($message, 'Excluded translation message'))->once();

        // Forgotten for the next operation of a long-running process (e.g. a queue worker)
        event(new JobProcessing('sync', new SyncJob(app(), '{}', 'sync', 'default')));
        messageSourceTranslateInTemplate('Submission triggered for 42', 'fr-CA');
        Log::shouldHaveReceived('debug')->withArgs(fn (string $message) => str_starts_with($message, 'Excluded translation message'))->twice();
    });

    it('skips the excluded messages of the config file', function () {
        messageSourceAddMissing();
        // The format of the config file example in the README, unlike the rows of the settings page
        Translate::getInstance()->getSettings()->excludedMessages = ['Submission triggered for', 'Submission marked as spam'];

        messageSourceTranslateInTemplate('Submission marked as spam: 42', 'fr-CA');
        messageSourceTranslateInTemplate('Not excluded', 'fr-CA');

        expect(messageSourceIds('Submission marked as spam: 42'))->toBe([])
            ->and(messageSourceIds('Not excluded'))->toHaveCount(1);
    });

    it('only adds the missing translations of the site requests when enabled', function () {
        $settings = Translate::getInstance()->getSettings();
        $settings->addMissingTranslations = true;
        $settings->addMissingSiteRequestOnly = true;
        // Like a web request: the tests run in the console
        (fn () => $this->isRunningInConsole = false)->call(app());

        request()->attributes->set('isCpRequest', true);
        messageSourceTranslateInTemplate('From the control panel', 'fr-CA');
        expect(messageSourceIds('From the control panel'))->toBe([]);

        request()->attributes->set('isCpRequest', false);
        messageSourceTranslateInTemplate('From the site', 'fr-CA');
        expect(messageSourceIds('From the site'))->toHaveCount(1);
    });

    it('doesn’t add the missing translations of the console when only the site requests add them', function () {
        $settings = Translate::getInstance()->getSettings();
        $settings->addMissingTranslations = true;
        $settings->addMissingSiteRequestOnly = true;

        messageSourceTranslateInTemplate('From the console', 'fr-CA');

        expect(messageSourceIds('From the console'))->toBe([]);
    });

    /**
     * https://github.com/MutationDigitale/craft3-translate/issues/75: Craft translates the names of the sites, sections,
     * fields, etc. in the `site` category, they must not be added as messages
     */
    it('only adds the messages of the templates when enabled', function () {
        messageSourceAddMissing();
        $settings = Translate::getInstance()->getSettings();
        expect($settings->addMissingFromTemplatesOnly)->toBeFalse();
        $settings->addMissingFromTemplatesOnly = true;

        messageSourceTranslateOutsideTemplates();
        expect(DB::table(SourceMessage::TABLE)->count())->toBe(0);

        Template::renderTwigString("{{ 'With the t filter'|t }} {{ 'With the translate filter'|translate('site') }} {{ variable|t }}", ['variable' => 'From a variable']);
        Blade::render("{{ \\CraftCms\\Cms\\t('From Blade', category: 'site') }} {{ \\CraftCms\\Cms\\t('From Blade emails', [], 'emails') }}");

        foreach (['With the t filter', 'With the translate filter', 'From a variable', 'From Blade'] as $message) {
            expect(messageSourceIds($message))->toHaveCount(1);
        }
        expect(messageSourceIds('From Blade emails', 'emails'))->toHaveCount(1)
            ->and(DB::table(SourceMessage::TABLE)->count())->toBe(5);
    });

    it('adds the messages outside the templates by default', function () {
        messageSourceAddMissing();

        messageSourceTranslateOutsideTemplates();

        foreach ([Sites::getPrimarySite()->getName(), 'Field name', 'From PHP'] as $message) {
            expect(messageSourceIds($message))->toHaveCount(1);
        }
    });
});

/**
 * Runs the closures listening to an event, which are the plugin's (Craft listens with classes)
 */
function messageSourceRunPluginListeners(string $event): void
{
    $listeners = array_filter(app('events')->getRawListeners()[$event] ?? [], fn ($listener) => $listener instanceof Closure);
    expect($listeners)->toHaveCount(1);
    foreach ($listeners as $listener) {
        $listener();
    }
}

it('reads the translations again for each Octane request and queued job', function (Closure $nextRequest) {
    $id = addMessage('Home', ['fr' => 'Accueil']);
    expect(t('Home', category: 'site', locale: 'fr'))->toBe('Accueil');

    // Saved by another process (e.g. another Octane worker): this one still has the translations it loaded
    DB::table(Message::TABLE)->where('id', $id)->where('language', 'fr')->update(['translation' => 'Page d’accueil']);
    expect(t('Home', category: 'site', locale: 'fr'))->toBe('Accueil');

    $nextRequest();

    expect(t('Home', category: 'site', locale: 'fr'))->toBe('Page d’accueil');
})->with([
    'queued job' => [fn () => event(new JobProcessing('sync', new SyncJob(app(), '{}', 'sync', 'default')))],
    // Octane isn't installed: the plugin's listener of its events is called (Craft's own needs the event)
    'Octane request' => [fn () => messageSourceRunPluginListeners('Laravel\Octane\Events\RequestReceived')],
    'Octane task' => [fn () => messageSourceRunPluginListeners('Laravel\Octane\Events\TaskReceived')],
    'Octane tick' => [fn () => messageSourceRunPluginListeners('Laravel\Octane\Events\TickReceived')],
]);

it('translates with a translation saved in the same request', function () {
    $id = addMessage('Home', ['fr' => 'Accueil']);
    expect(t('Home', category: 'site', locale: 'fr'))->toBe('Accueil');

    Translate::getInstance()->messages->saveTranslations(['fr' => [$id => 'Page d’accueil']]);

    expect(t('Home', category: 'site', locale: 'fr'))->toBe('Page d’accueil');
});

it('shows the page when a missing message can’t be saved, without adding it', function (string $message) {
    messageSourceAddMissing();

    // E.g. a template translating a request param with an invalid character
    expect(t($message, category: 'site', locale: 'fr'))->toBe($message)
        ->and(DB::table(SourceMessage::TABLE)->count())->toBe(0);
})->with([
    'invalid UTF-8' => ["Tri : \xE9"],
    // E.g. `%00`: PostgreSQL would cut it
    'a NUL character' => ["Search\0term"],
    // Too long for MySQL and MariaDB: added on PostgreSQL
])->skip(fn () => false);

it('adds a missing message too long for MySQL and MariaDB only on PostgreSQL', function () {
    messageSourceAddMissing();
    $message = str_repeat('a', 70000);

    expect(t($message, category: 'site', locale: 'fr'))->toBe($message)
        ->and(DB::table(SourceMessage::TABLE)->count())->toBe(DbHelper::isMysql() ? 0 : 1);
});
