<?php

use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Dashboard\WidgetTypes;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\ProjectConfig\ProjectConfigHelper;
use CraftCms\Cms\Queue\Enums\JobStatus;
use CraftCms\Cms\Queue\JobProgress;
use CraftCms\Cms\Support\Facades\Ai;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\User\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use mutation\translate\helpers\PermissionHelper;
use mutation\translate\jobs\TranslateWithAiJob;
use mutation\translate\models\Settings;
use mutation\translate\Translate;
use mutation\translate\widgets\MissingTranslationsWidget;

require_once __DIR__.'/Support/messageHelpers.php';

/**
 * Permissions and parameters of the control panel pages and actions
 */
beforeEach(function () {
    // The PHP translation files of the utilities, and the templates they parse
    $this->langPath = sys_get_temp_dir().'/translations-admin-controllers-'.bin2hex(random_bytes(4));
    File::ensureDirectoryExists($this->langPath);
    $this->app->useLangPath($this->langPath);
});

afterEach(function () {
    File::deleteDirectory($this->langPath);
});

/**
 * The last flash message of a type (`success` or `error`) of the last request
 */
function controllersFlash(string $type): ?string
{
    // The action URLs are site requests: Laravel's plain keys. The control panel ones are in Craft's list.
    if (is_string($message = session($type))) {
        return $message;
    }
    $messages = array_filter((array) session('cp-messages', []), fn ($message) => ($message['type'] ?? null) === $type);

    return $messages === [] ? null : end($messages)['message'];
}

function controllersCpUrl(string $path = '', array $params = []): string
{
    return Url::cpUrl(rtrim("translations-admin/{$path}", '/'), $params);
}

/**
 * A fake AI for the plugin's task: available or not, it isn't called (the jobs are faked)
 */
function controllersFakeAi(bool $available = true, ?string $error = null): void
{
    Ai::swap(new class($available, $error)
    {
        public function __construct(private bool $available, private ?string $error) {}

        public function available(string $handle): bool
        {
            return $this->available;
        }

        public function task(mixed ...$arguments): static
        {
            return $this;
        }

        public function prompt(mixed $agent, string $prompt, mixed ...$arguments): array
        {
            // Or only for a text (e.g. one category)
            if ($this->error !== null && (! str_starts_with($this->error, 'Only ') || str_contains($prompt, substr($this->error, 5)))) {
                throw new RuntimeException($this->error);
            }
            $items = json_decode(substr($prompt, strpos($prompt, '[')), true);

            return ['translations' => array_map(fn ($item) => ['id' => $item['id'], 'translation' => "FR {$item['text']}"], $items)];
        }
    });
}

/**
 * Whether an AI provider is available, with Craft's AI otherwise (the control panel pages need it)
 */
function controllersMockAiAvailability(bool $available): void
{
    Ai::partialMock()->shouldReceive('available')->andReturn($available);
}

/**
 * The project config of the plugin's settings
 */
function controllersStoredSetting(string $name): mixed
{
    return app(ProjectConfig::class)->get("plugins.translations-admin.settings.{$name}");
}

// The access to the plugin

it('returns the translations of a category to the users with the plugin access', function () {
    addMessage('Hello', ['fr-CA' => 'Bonjour']);
    $this->actingAs(userWith());

    $data = $this->getJson(actionUrl('messages/get-translations').'?category=site')->assertOk()->json();

    expect(array_column($data['languages'], 'id'))->toBe(['en-US', 'fr', 'fr-CA'])
        // The language of the primary site, not a target of the AI by default
        ->and(array_column($data['languages'], 'primary', 'id'))->toBe(['en-US' => true, 'fr' => false, 'fr-CA' => false])
        ->and($data['sourceMessages'][0]['languages']['fr-CA'])->toBe('Bonjour');
});

it('refuses the translations to the users without the plugin access', function () {
    addMessage('Hello', ['fr-CA' => 'Bonjour']);
    $this->actingAs(User::factory()->withPermissions(['accessCp'])->create());

    $this->getJson(actionUrl('messages/get-translations').'?category=site')->assertForbidden();
});

it('refuses every action to the users without the plugin access', function () {
    $id = addMessage('Hello', ['fr' => 'Bonjour']);
    // Every permission of the plugin, but not its access
    $this->actingAs(User::factory()->withPermissions([
        'accessCp',
        Translate::SAVE_TRANSLATIONS_PERMISSION,
        Translate::TRANSLATE_WITH_AI_PERMISSION,
        Translate::SAVE_HTML_TRANSLATIONS_PERMISSION,
        Translate::ADD_TRANSLATIONS_PERMISSION,
        Translate::DELETE_TRANSLATIONS_PERMISSION,
        Translate::EXPORT_TRANSLATIONS_PERMISSION,
        Translate::IMPORT_TRANSLATIONS_PERMISSION,
        Translate::PARSE_TEMPLATES_PERMISSION, Translate::PHP_TRANSLATION_FILES_PERMISSION,
    ])->create());

    foreach ([
        ['get', 'messages/get-translations', ['category' => 'site']],
        ['get', 'messages/get-fallbacks', ['category' => 'site']],
        ['get', 'messages/ai-jobs', ['uids' => 'x']],
        ['post', 'messages/add', ['category' => 'site', 'message' => 'Added']],
        ['post', 'messages/add-multiple', ['category' => 'site', 'sourceMessages' => [['message' => 'Pasted']]]],
        ['post', 'messages/delete', ['sourceMessageId' => [$id]]],
        ['post', 'messages/save', ['translations' => ['fr' => [$id => 'Salut']]]],
        ['post', 'messages/translate-with-ai', ['category' => 'site', 'sourceMessageId' => [$id], 'targetLanguages' => ['fr']]],
        ['post', 'export/export', ['category' => 'site']],
        ['post', 'import/import', ['category' => 'site']],
        ['post', 'utilities/missing', []],
        ['post', 'utilities/import', []],
        ['post', 'utilities/export', []],
        ['post', 'utilities/translate-empty', ['targetLanguages' => ['fr']]],
    ] as [$method, $action, $params]) {
        $response = $method === 'get'
            ? $this->getJson(actionUrl($action).'?'.http_build_query($params))
            : $this->postJson(actionUrl($action), $params);
        expect($response->status())->toBe(403, "{$action} doesn’t require the plugin access");
    }

    expect(msgCountSourceMessages())->toBe(1)
        ->and(translation($id, 'fr'))->toBe('Bonjour');
});

it('refuses the actions to the guests', function () {
    $id = addMessage('Hello', ['fr' => 'Bonjour']);

    $this->postJson(actionUrl('messages/save'), ['translations' => ['fr' => [$id => 'Salut']]])->assertUnauthorized();
    $this->postJson(actionUrl('messages/delete'), ['sourceMessageId' => [$id]])->assertUnauthorized();
    $this->getJson(actionUrl('messages/get-translations').'?category=site')->assertUnauthorized();

    expect(translation($id, 'fr'))->toBe('Bonjour');
});

// The permissions of each action

it('needs the Add messages permission to add a message', function () {
    $this->actingAs(userWith([Translate::SAVE_TRANSLATIONS_PERMISSION]));

    $this->postJson(actionUrl('messages/add'), ['category' => 'site', 'message' => 'Not allowed'])->assertForbidden();

    expect(msgCountSourceMessages())->toBe(0);
});

it('pastes the messages with their translations with the Add messages permission only, like Craft’s permissions', function () {
    $this->actingAs(userWith([Translate::ADD_TRANSLATIONS_PERMISSION]));

    $data = $this->postJson(actionUrl('messages/add-multiple'), ['category' => 'site', 'sourceMessages' => [['message' => 'Pasted', 'languages' => ['fr' => 'Collé']]]])
        ->assertOk()->json();

    expect(translation($data['sourceMessages'][0]['id'], 'fr'))->toBe('Collé');
});

it('needs the Add messages permission to paste', function () {
    $this->actingAs(userWith([Translate::SAVE_TRANSLATIONS_PERMISSION]));

    $this->postJson(actionUrl('messages/add-multiple'), ['category' => 'site', 'sourceMessages' => [['message' => 'Pasted', 'languages' => ['fr' => 'Collé']]]])
        ->assertForbidden();

    expect(msgCountSourceMessages())->toBe(0);
});

it('needs the Delete messages permission to delete', function () {
    $id = addMessage('Hello');
    $this->actingAs(userWith([Translate::ADD_TRANSLATIONS_PERMISSION, Translate::SAVE_TRANSLATIONS_PERMISSION]));

    $this->postJson(actionUrl('messages/delete'), ['sourceMessageId' => [$id]])->assertForbidden();

    expect(msgCountSourceMessages())->toBe(1);
});

it('needs the Export translations permission to export', function () {
    addMessage('Hello', ['fr' => 'Bonjour']);
    $this->actingAs(userWith([Translate::SAVE_TRANSLATIONS_PERMISSION, Translate::IMPORT_TRANSLATIONS_PERMISSION]));

    $this->post(actionUrl('export/export'), ['category' => 'site'])->assertForbidden();
});

it('needs the Import translations permission to import', function () {
    $this->actingAs(userWith([Translate::EXPORT_TRANSLATIONS_PERMISSION, Translate::SAVE_TRANSLATIONS_PERMISSION]));

    $this->post(actionUrl('import/import'), [
        'category' => 'site',
        'file' => UploadedFile::fake()->createWithContent('translations.csv', "Key,fr\nHello,Bonjour\n"),
    ])->assertForbidden();

    expect(msgCountSourceMessages())->toBe(0);
});

it('needs the permission of each utility', function () {
    $this->actingAs(userWith([Translate::SAVE_TRANSLATIONS_PERMISSION, Translate::DELETE_TRANSLATIONS_PERMISSION]));

    foreach (['utilities/missing', 'utilities/import', 'utilities/export', 'utilities/translate-empty'] as $action) {
        expect($this->postJson(actionUrl($action), ['targetLanguages' => ['fr']])->status())->toBe(403, $action);
    }
    $this->get(controllersCpUrl('translations-utilities'))->assertForbidden();
});

it('only gives its own utility with each utility permission', function (string $permission, string $allowed, string $forbidden) {
    $this->actingAs(userWith([$permission]));

    expect($this->postJson(actionUrl($forbidden))->status())->toBe(403)
        ->and($this->postJson(actionUrl($allowed))->status())->toBe(200);
    $this->get(controllersCpUrl('translations-utilities'))->assertOk();
})->with([
    'Parse templates' => [Translate::PARSE_TEMPLATES_PERMISSION, 'utilities/missing', 'utilities/import'],
    'PHP translation files' => [Translate::PHP_TRANSLATION_FILES_PERMISSION, 'utilities/import', 'utilities/missing'],
]);

it('imports the PHP files with their permission only, like Craft’s permissions', function () {
    $id = addMessage('Hello');
    File::ensureDirectoryExists($this->langPath.'/fr');
    File::put($this->langPath.'/fr/site.php', "<?php\n\nreturn ['Hello' => 'Bonjour'];\n");
    $this->actingAs(userWith([Translate::PHP_TRANSLATION_FILES_PERMISSION]));

    $this->postJson(actionUrl('utilities/import'))->assertOk();

    expect(translation($id, 'fr'))->toBe('Bonjour');
});

it('needs the Translate with AI permission to translate with AI', function () {
    Queue::fake();
    controllersFakeAi();
    $id = addMessage('Hello');
    $this->actingAs(userWith([Translate::SAVE_TRANSLATIONS_PERMISSION, Translate::PARSE_TEMPLATES_PERMISSION, Translate::PHP_TRANSLATION_FILES_PERMISSION]));

    $this->postJson(actionUrl('messages/translate-with-ai'), ['category' => 'site', 'sourceMessageId' => [$id], 'targetLanguages' => ['fr']])
        ->assertForbidden();
    $this->postJson(actionUrl('utilities/translate-empty'), ['targetLanguages' => ['fr']])->assertForbidden();

    Queue::assertNothingPushed();
});

it('translates with AI with its permission only, like Craft’s permissions', function () {
    Queue::fake();
    controllersFakeAi();
    $id = addMessage('Hello');
    $this->actingAs(userWith([Translate::TRANSLATE_WITH_AI_PERMISSION]));

    $this->postJson(actionUrl('messages/translate-with-ai'), ['category' => 'site', 'sourceMessageId' => [$id], 'targetLanguages' => ['fr']])
        ->assertOk()->assertJson(['success' => true]);
});

it('shows the utilities page with the Translate with AI permission only', function () {
    $this->actingAs(userWith([Translate::TRANSLATE_WITH_AI_PERMISSION]));

    $this->get(controllersCpUrl('translations-utilities'))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('canParse', false)->where('canUsePhpFiles', false)->where('ai.allowed', true));
});

it('needs the Translate with AI permission for the progress of the translations', function () {
    $this->actingAs(userWith([Translate::SAVE_TRANSLATIONS_PERMISSION]));

    $this->getJson(actionUrl('messages/ai-jobs').'?uids=x')->assertForbidden();
});

it('shows the subnav items of the permissions', function (array $permissions, bool $admin, array $items) {
    $user = $admin ? User::factory()->admin()->create() : userWith($permissions);
    $this->actingAs($user);

    $hrefs = array_map(fn ($item) => $item->href, Translate::getInstance()->getCpNavItem()->subnav);

    expect($hrefs)->toBe($items);
})->with([
    'only the access' => [[], false, ['translations-admin']],
    'export' => [[Translate::EXPORT_TRANSLATIONS_PERMISSION], false, ['translations-admin', 'translations-admin/export-messages']],
    'import and utilities' => [
        [Translate::SAVE_TRANSLATIONS_PERMISSION, Translate::IMPORT_TRANSLATIONS_PERMISSION, Translate::PARSE_TEMPLATES_PERMISSION, Translate::PHP_TRANSLATION_FILES_PERMISSION],
        false,
        ['translations-admin', 'translations-admin/import-messages', 'translations-admin/translations-utilities'],
    ],
    'an admin' => [[], true, [
        'translations-admin',
        'translations-admin/export-messages',
        'translations-admin/import-messages',
        'translations-admin/translations-utilities',
        'translations-admin/plugin-settings',
    ]],
]);

// Categories

it('refuses the categories that aren’t in the settings', function () {
    $this->actingAs(userWith([
        Translate::ADD_TRANSLATIONS_PERMISSION,
        Translate::SAVE_TRANSLATIONS_PERMISSION,
        Translate::EXPORT_TRANSLATIONS_PERMISSION,
        Translate::IMPORT_TRANSLATIONS_PERMISSION,
    ]));

    $this->getJson(actionUrl('messages/get-translations').'?category=notconfigured')->assertStatus(400);
    $this->getJson(actionUrl('messages/get-fallbacks').'?category=notconfigured')->assertStatus(400);
    $this->postJson(actionUrl('messages/add'), ['category' => 'notconfigured', 'message' => 'x'])->assertStatus(400);
    $this->postJson(actionUrl('messages/add-multiple'), ['category' => 'notconfigured', 'sourceMessages' => [['message' => 'x']]])->assertStatus(400);
    $this->post(actionUrl('export/export'), ['category' => 'notconfigured'])->assertStatus(400);
    $this->post(actionUrl('import/import'), [
        'category' => 'notconfigured',
        'file' => UploadedFile::fake()->createWithContent('translations.csv', "Key,fr\nx,y\n"),
    ])->assertStatus(400);

    expect(msgCountSourceMessages())->toBe(0);
});

it('shows the messages page of a category of the settings, and not of another one', function () {
    $this->actingAs(userWith());

    $this->get(controllersCpUrl('emails'))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('translations-admin/Messages', false)
            ->where('category', 'emails')
            ->where('categories', ['site', 'emails']));
    // The first category without one
    $this->get(controllersCpUrl())->assertInertia(fn (AssertableInertia $page) => $page->where('category', 'site'));

    $this->get(controllersCpUrl('notconfigured'))->assertNotFound();
});

it('shows the messages page of a category with a slash or non-ASCII letters', function (string $category, string $path) {
    // Like the previous versions, or the config file: Craft 6 doesn't translate them, but their messages can be seen
    Translate::getInstance()->getSettings()->categories = ['site', 'forms/contact', 'Catégorie'];
    $this->actingAs(userWith());

    $this->get(controllersCpUrl($path))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('category', $category));
})->with([
    'a slash' => ['forms/contact', 'forms/contact'],
    'non-ASCII letters' => ['Catégorie', rawurlencode('Catégorie')],
]);

// The messages page

it('gives the permissions of the user to the messages page', function () {
    controllersMockAiAvailability(false);
    $this->actingAs(userWith([Translate::SAVE_TRANSLATIONS_PERMISSION, Translate::TRANSLATE_WITH_AI_PERMISSION, Translate::EXPORT_TRANSLATIONS_PERMISSION]));

    $this->get(controllersCpUrl('site'))->assertInertia(fn (AssertableInertia $page) => $page->where('permissions', [
        'save' => true,
        'add' => false,
        'delete' => false,
        'export' => true,
        // No AI provider
        'translateWithAi' => false,
    ]));
});

it('allows translating with AI on the messages page when an AI provider is available', function () {
    controllersMockAiAvailability(true);
    $this->actingAs(userWith([Translate::SAVE_TRANSLATIONS_PERMISSION, Translate::TRANSLATE_WITH_AI_PERMISSION]));

    $this->get(controllersCpUrl('site'))->assertInertia(fn (AssertableInertia $page) => $page->where('permissions.translateWithAi', true));
});

it('filters the messages page by the empty translations of a site language', function (string $query, ?string $empty) {
    $this->actingAs(userWith());

    parse_str("empty=$query", $params);
    $this->get(controllersCpUrl('site', $params))->assertInertia(fn (AssertableInertia $page) => $page->where('empty', $empty));
})->with([
    'a language' => ['fr-CA', 'fr-CA'],
    'not a site language' => ['de', null],
    'an array' => ['[]=fr', null],
]);

// Adding and pasting messages

it('adds a message', function () {
    $this->actingAs(userWith([Translate::ADD_TRANSLATIONS_PERMISSION]));

    $data = $this->postJson(actionUrl('messages/add'), ['category' => 'site', 'message' => 'Added'])->assertOk()->json();

    expect($data['success'])->toBeTrue()
        ->and($data['sourceMessage']['message'])->toBe('Added')
        ->and($data['sourceMessage']['languages'])->toBe(['en-US' => '', 'fr' => '', 'fr-CA' => ''])
        ->and(Translate::getInstance()->sourceMessage->getSourceMessageId('site', 'Added'))->toBe($data['sourceMessage']['id']);

    $this->postJson(actionUrl('messages/add'), ['category' => 'site', 'message' => 'Added'])
        ->assertExactJson(['success' => false, 'error' => 'This message already exists in the category.']);
    expect(msgCountSourceMessages())->toBe(1);
});

it('pastes messages with their translations', function () {
    $this->actingAs(userWith([Translate::ADD_TRANSLATIONS_PERMISSION, Translate::SAVE_TRANSLATIONS_PERMISSION]));

    $data = $this->postJson(actionUrl('messages/add-multiple'), ['category' => 'emails', 'sourceMessages' => [
        ['message' => 'Pasted', 'languages' => ['fr' => 'Collé']],
        ['languages' => ['fr' => 'No message']],
        ['message' => 'Zero', 'languages' => ['fr' => '0']],
    ]])->json();

    expect($data['success'])->toBeTrue()
        ->and($data['sourceMessages'])->toHaveCount(2)
        ->and($data['sourceMessages'][0]['languages'])->toBe(['en-US' => '', 'fr' => 'Collé', 'fr-CA' => ''])
        // "0" is a translation, not an empty value
        ->and(translation(Translate::getInstance()->sourceMessage->getSourceMessageId('emails', 'Zero'), 'fr'))->toBe('0');
});

it('refuses invalid messages', function () {
    $this->actingAs(userWith([Translate::ADD_TRANSLATIONS_PERMISSION, Translate::SAVE_TRANSLATIONS_PERMISSION]));

    $this->postJson(actionUrl('messages/add'), ['category' => 'site', 'message' => ['x']])->assertStatus(400);
    $this->postJson(actionUrl('messages/add'), ['category' => 'site', 'message' => '  '])->assertStatus(400);
    $this->postJson(actionUrl('messages/add-multiple'), ['category' => 'site', 'sourceMessages' => 'x'])->assertStatus(400);
    expect(msgCountSourceMessages())->toBe(0);

    // The invalid items of a paste are skipped
    $data = $this->postJson(actionUrl('messages/add-multiple'), ['category' => 'site', 'sourceMessages' => [
        'x',
        ['message' => ['x']],
        ['message' => 'Valid', 'languages' => ['fr' => ['x'], 'en-US' => '  ']],
    ]])->json();

    $id = Translate::getInstance()->sourceMessage->getSourceMessageId('site', 'Valid');
    expect($data['sourceMessages'])->toHaveCount(1)
        ->and(translation($id, 'fr'))->toBeNull()
        // A blank translation is saved as empty
        ->and(translation($id, 'en-US'))->toBeNull();
});

it('doesn’t paste the messages already in the category', function () {
    $existing = addMessage('Existing', ['fr' => 'Existant'], 'emails');
    $this->actingAs(userWith([Translate::ADD_TRANSLATIONS_PERMISSION, Translate::SAVE_TRANSLATIONS_PERMISSION]));

    $this->postJson(actionUrl('messages/add-multiple'), ['category' => 'emails', 'sourceMessages' => [
        ['message' => 'Existing', 'languages' => ['fr' => 'Remplacé ?']],
    ]])->assertExactJson(['success' => false, 'sourceMessages' => [], 'skippedLanguages' => []]);
    // The existing translations are kept
    expect(translation($existing, 'fr'))->toBe('Existant');

    // The control panel tells how many were skipped
    $data = $this->postJson(actionUrl('messages/add-multiple'), ['category' => 'emails', 'sourceMessages' => [
        ['message' => 'Existing', 'languages' => []],
        ['message' => 'New', 'languages' => ['fr' => 'Nouveau']],
    ]])->json();
    expect($data['success'])->toBeTrue()
        ->and(array_column($data['sourceMessages'], 'message'))->toBe(['New']);
});

it('only pastes the translations of the languages the user can save', function () {
    $this->actingAs(userWith([
        Translate::ADD_TRANSLATIONS_PERMISSION,
        Translate::SAVE_TRANSLATIONS_PERMISSION,
        ONLY_SOME_LANGUAGES,
        PermissionHelper::languagePermission('fr'),
    ]));

    $data = $this->postJson(actionUrl('messages/add-multiple'), ['category' => 'site', 'sourceMessages' => [
        // Not refused for the HTML of a language that isn't pasted (the user can't save HTML)
        ['message' => 'Home', 'languages' => ['fr' => 'Accueil', 'fr-CA' => 'Accueil (Canada)', 'en-US' => 'Home<br>page']],
        // An empty translation isn't reported
        ['message' => 'Contact', 'languages' => ['fr' => 'Contact', 'fr-CA' => '', 'en-US' => 'Contact']],
    ]])->json();

    $id = $data['sourceMessages'][0]['id'];
    expect($data['success'])->toBeTrue()
        // Reported to the user
        ->and($data['skippedLanguages'])->toEqualCanonicalizing(['fr-CA', 'en-US'])
        ->and(translation($id, 'fr'))->toBe('Accueil')
        ->and(translation($id, 'fr-CA'))->toBeNull()
        ->and(translation($id, 'en-US'))->toBeNull();
});

it('needs the Save HTML permission to paste HTML', function (array $permissions, array $response, int $pasted) {
    $this->actingAs(userWith([Translate::ADD_TRANSLATIONS_PERMISSION, ...$permissions]));

    $this->postJson(actionUrl('messages/add-multiple'), ['category' => 'site', 'sourceMessages' => [
        ['message' => 'Contact', 'languages' => ['fr' => 'Nous joindre']],
        ['message' => 'Home', 'languages' => ['fr' => '<img src=x onerror=alert(1)>']],
    ]])->assertJson($response);

    expect(msgCountSourceMessages())->toBe($pasted);
})->with([
    // Nothing is pasted, not even the other messages
    'without it' => [[], ['success' => false, 'error' => 'Translations not pasted: you aren’t allowed to save HTML in the translations (“<img src=x onerror=alert(1)>”).'], 0],
    'with it' => [[Translate::SAVE_HTML_TRANSLATIONS_PERMISSION], ['success' => true], 2],
]);

it('keeps the spaces and line breaks of the pasted messages', function () {
    $this->actingAs(userWith([Translate::ADD_TRANSLATIONS_PERMISSION]));

    $this->postJson(actionUrl('messages/add-multiple'), ['category' => 'site', 'sourceMessages' => [
        ['message' => 'Hello ', 'languages' => ['fr' => "Bonjour \n"]],
    ]])->assertJson(['success' => true]);

    expect(msgStoredTranslation('Hello ', 'fr'))->toBe("Bonjour \n");
});

it('only adds and pastes in the categories the user can access', function () {
    $this->actingAs(userWith([
        Translate::ADD_TRANSLATIONS_PERMISSION,
        Translate::SAVE_TRANSLATIONS_PERMISSION,
        ONLY_SOME_CATEGORIES,
        PermissionHelper::categoryPermission('site'),
    ]));

    $this->postJson(actionUrl('messages/add'), ['category' => 'emails', 'message' => 'Hello'])->assertStatus(400);
    $this->postJson(actionUrl('messages/add-multiple'), ['category' => 'emails', 'sourceMessages' => [['message' => 'Hello']]])->assertStatus(400);
    expect(msgCountSourceMessages())->toBe(0);

    $this->postJson(actionUrl('messages/add'), ['category' => 'site', 'message' => 'Hello'])->assertJson(['success' => true]);
});

// Deleting messages

it('only deletes the messages of the categories of the settings', function () {
    $allowed = addMessage('Allowed');
    $legacy = addMessage('Legacy category', ['fr' => 'Ancienne catégorie'], 'legacy');
    $this->actingAs(userWith([Translate::DELETE_TRANSLATIONS_PERMISSION]));

    $this->postJson(actionUrl('messages/delete'), ['sourceMessageId' => [$allowed, $legacy]])->assertExactJson(['success' => false, 'deleted' => [$allowed], 'error' => null]);

    expect(Translate::getInstance()->sourceMessage->getSourceMessageId('site', 'Allowed'))->toBeNull()
        ->and(Translate::getInstance()->sourceMessage->getSourceMessageId('legacy', 'Legacy category'))->toBe($legacy);

    // Like the save action, a message deleted in the meantime (e.g. by another user) isn't a failure
    $this->postJson(actionUrl('messages/delete'), ['sourceMessageId' => [$allowed, 999999, 'abc']])->assertExactJson(['success' => true, 'deleted' => [], 'error' => null]);
});

it('only deletes the messages of the categories the user can access', function () {
    $site = addMessage('Home');
    $email = addMessage('Hello', [], 'emails');
    $this->actingAs(userWith([
        Translate::DELETE_TRANSLATIONS_PERMISSION,
        ONLY_SOME_CATEGORIES,
        PermissionHelper::categoryPermission('site'),
    ]));

    $this->postJson(actionUrl('messages/delete'), ['sourceMessageId' => [$site, $email]])->assertExactJson(['success' => false, 'deleted' => [$site], 'error' => null]);

    expect(Translate::getInstance()->sourceMessage->getSourceMessageId('site', 'Home'))->toBeNull()
        ->and(Translate::getInstance()->sourceMessage->getSourceMessageId('emails', 'Hello'))->toBe($email);
});

it('doesn’t delete the messages translated in languages the user can’t change', function () {
    $french = addMessage('French', ['fr' => 'Français']);
    $canadian = addMessage('Canadian', ['fr' => 'Français', 'fr-CA' => 'Canadien']);
    $blank = addMessage('Blank', ['fr-CA' => '  ']);
    $this->actingAs(userWith([Translate::DELETE_TRANSLATIONS_PERMISSION, ONLY_SOME_LANGUAGES, PermissionHelper::languagePermission('fr')]));

    $data = $this->postJson(actionUrl('messages/delete'), ['sourceMessageId' => [$french, $canadian, $blank]])->json();

    expect($data['success'])->toBeFalse()
        ->and($data['deleted'])->toEqualCanonicalizing([$french, $blank])
        ->and($data['error'])->toContain('translations in languages you aren’t allowed to change')
        ->and(Translate::getInstance()->sourceMessage->getSourceMessageId('site', 'Canadian'))->toBe($canadian)
        ->and(Translate::getInstance()->sourceMessage->getSourceMessageId('site', 'French'))->toBeNull();
});

it('refuses a deletion without messages', function () {
    addMessage('Home');
    $this->actingAs(userWith([Translate::DELETE_TRANSLATIONS_PERMISSION]));

    $this->postJson(actionUrl('messages/delete'), [])->assertStatus(400);

    expect(msgCountSourceMessages())->toBe(1);
});

// Export and import

it('exports the translations of a category as CSV', function () {
    addMessage('Hello', ['fr-CA' => 'Bonjour']);
    $this->actingAs(userWith([Translate::EXPORT_TRANSLATIONS_PERMISSION]));

    $response = $this->post(actionUrl('export/export'), ['category' => 'site'])->assertOk();

    expect($response->streamedContent())->toStartWith("\xEF\xBB\xBFKey,\"English (United States)\",français,\"français (Canada)\"\n")
        ->toContain('Hello,,,Bonjour')
        ->and($response->headers->get('content-disposition'))->toContain('translations-site.csv');
});

it('exports only the selected messages', function () {
    addMessage('Hello', ['fr' => 'Bonjour']);
    $selected = addMessage('Goodbye', ['fr' => 'Au revoir']);
    $this->actingAs(userWith([Translate::EXPORT_TRANSLATIONS_PERMISSION]));

    $csv = $this->post(actionUrl('export/export'), ['category' => 'site', 'sourceMessageId' => [$selected]])->streamedContent();

    expect($csv)->toContain('Goodbye,,"Au revoir",')
        ->not->toContain('Hello');
});

it('names the export of a category with a slash without it', function () {
    Translate::getInstance()->getSettings()->categories = ['site', 'forms/contact'];
    $this->actingAs(userWith([Translate::EXPORT_TRANSLATIONS_PERMISSION]));

    $response = $this->post(actionUrl('export/export'), ['category' => 'forms/contact'])->assertOk();

    expect($response->headers->get('content-disposition'))->toContain('filename=translations-forms-contact.csv');
});

it('only exports the categories the user can access', function () {
    addMessage('Hello', ['fr' => 'Bonjour'], 'emails');
    $this->actingAs(userWith([
        Translate::EXPORT_TRANSLATIONS_PERMISSION,
        ONLY_SOME_CATEGORIES,
        PermissionHelper::categoryPermission('site'),
    ]));

    $this->post(actionUrl('export/export'), ['category' => 'emails'])->assertStatus(400);
    $this->post(actionUrl('export/export'), ['category' => 'site'])->assertOk();
    $this->get(controllersCpUrl('export-messages'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('categories', [['value' => 'site', 'label' => 'site']]));
});

it('says when no file is imported', function (array $files) {
    $this->actingAs(userWith([Translate::SAVE_TRANSLATIONS_PERMISSION, Translate::IMPORT_TRANSLATIONS_PERMISSION]));

    $this->post(actionUrl('import/import'), ['category' => 'site', ...$files])->assertRedirect()->assertSessionHasErrors('file');

    expect(controllersFlash('error'))->toBe('No csv file uploaded.')
        ->and(msgCountSourceMessages())->toBe(0);
})->with([
    'no file' => [[]],
    'several files' => fn () => [['file' => [UploadedFile::fake()->createWithContent('a.csv', "Key\n"), UploadedFile::fake()->createWithContent('b.csv', "Key\n")]]],
]);

it('imports a CSV file, and keeps the category selected', function () {
    $this->actingAs(userWith([Translate::SAVE_TRANSLATIONS_PERMISSION, Translate::IMPORT_TRANSLATIONS_PERMISSION]));
    // The copies of the uploaded files are deleted
    $tempDirs = fn () => preg_grep('/translations-admin-[0-9a-f]{16}$/', glob(sys_get_temp_dir().'/translations-admin-*') ?: []);
    $tempDirsBefore = $tempDirs();

    $response = $this->post(actionUrl('import/import'), [
        'category' => 'emails',
        'file' => UploadedFile::fake()->createWithContent('translations.csv', "Key,en-US,fr-CA\nHello,Hello EN,Bonjour\n"),
    ]);

    $id = Translate::getInstance()->sourceMessage->getSourceMessageId('emails', 'Hello');
    expect(controllersFlash('success'))->toBe('2 translations added. 0 translations updated. 1 key created.')
        ->and(translation($id, 'fr-CA'))->toBe('Bonjour')
        ->and($response->headers->get('location'))->toContain('translations-admin/import-messages')
        ->toContain('category=emails')
        ->and($tempDirs())->toBe($tempDirsBefore);
});

it('only imports CSV files', function () {
    $this->actingAs(userWith([Translate::SAVE_TRANSLATIONS_PERMISSION, Translate::IMPORT_TRANSLATIONS_PERMISSION]));

    $this->post(actionUrl('import/import'), [
        'category' => 'emails',
        'file' => UploadedFile::fake()->createWithContent('translations.txt', "Key,en-US\nHello,Hi\n"),
    ])->assertSessionHasErrors('file');
    expect(controllersFlash('error'))->toStartWith('The file isn’t a CSV file.')
        ->and(msgCountSourceMessages())->toBe(0);

    // The extension is case-insensitive
    $this->post(actionUrl('import/import'), [
        'category' => 'emails',
        'file' => UploadedFile::fake()->createWithContent('translations.CSV', "Key,en-US\nHello,Hi\n"),
    ]);
    expect(translation(Translate::getInstance()->sourceMessage->getSourceMessageId('emails', 'Hello'), 'en-US'))->toBe('Hi');
});

it('doesn’t import a file without a header row', function () {
    $this->actingAs(userWith([Translate::SAVE_TRANSLATIONS_PERMISSION, Translate::IMPORT_TRANSLATIONS_PERMISSION]));

    $this->post(actionUrl('import/import'), [
        'category' => 'emails',
        'file' => UploadedFile::fake()->createWithContent('translations.csv', "Hello,Hi,Salut\n"),
    ])->assertSessionHasErrors('file');

    expect(controllersFlash('error'))->toStartWith('No column of the file is a language of the sites. The first row must be the headers')
        ->and(msgCountSourceMessages())->toBe(0);
});

// Utilities

it('adds the messages of the templates', function () {
    File::ensureDirectoryExists($this->langPath.'/templates');
    File::put($this->langPath.'/templates/index.twig', "{{ 'Parse default'|t('site') }} {{ 'Parse email'|t('emails') }} {{ 'Other'|t('other') }}");
    Translate::getInstance()->getSettings()->templatePaths = [$this->langPath.'/templates'];
    $this->actingAs(userWith([Translate::PARSE_TEMPLATES_PERMISSION, Translate::PHP_TRANSLATION_FILES_PERMISSION]));

    $this->post(actionUrl('utilities/missing'))->assertRedirect();
    expect(controllersFlash('success'))->toBe('2 translation(s) imported.')
        ->and(Translate::getInstance()->sourceMessage->getSourceMessageId('emails', 'Parse email'))->not->toBeNull();

    // Also with a JSON request, like Craft's actions
    $this->postJson(actionUrl('utilities/missing'))->assertOk()->assertJson(['message' => '0 translation(s) imported.']);
});

it('exports the translations to the PHP files, and imports them', function () {
    $id = addMessage('Parse default', ['fr' => 'Par défaut', 'en-US' => 'By default']);
    $this->actingAs(userWith([Translate::PARSE_TEMPLATES_PERMISSION, Translate::PHP_TRANSLATION_FILES_PERMISSION, Translate::SAVE_TRANSLATIONS_PERMISSION]));

    $this->post(actionUrl('utilities/export'));
    expect(controllersFlash('success'))->toBe('2 translation(s) exported to PHP files.')
        ->and(include $this->langPath.'/fr/site.php')->toBe(['Parse default' => 'Par défaut']);

    Translate::getInstance()->messages->saveTranslations(['fr' => [$id => null], 'en-US' => [$id => null]]);
    $this->post(actionUrl('utilities/import'));
    expect(controllersFlash('success'))->toBe('2 translation(s) imported to the database.')
        ->and(translation($id, 'fr'))->toBe('Par défaut')
        // Not from the `fr` file: French has a site, French (Canada) falls back to it
        ->and(translation($id, 'fr-CA'))->toBeNull();
});

it('says when the PHP files can’t be exported', function () {
    addMessage('Hello', ['fr' => 'Bonjour']);
    // A file where the language folder should be
    File::put($this->langPath.'/fr', 'not a folder');
    $this->actingAs(userWith([Translate::PARSE_TEMPLATES_PERMISSION, Translate::PHP_TRANSLATION_FILES_PERMISSION, Translate::SAVE_TRANSLATIONS_PERMISSION]));

    $this->post(actionUrl('utilities/export'));

    expect(controllersFlash('error'))->toBe('Translations couldn’t be exported to PHP files.');
});

it('only exports the PHP files where admin changes are allowed, still importing them', function () {
    addMessage('Hello', ['fr' => 'Bonjour']);
    File::ensureDirectoryExists($this->langPath.'/en-US');
    File::put($this->langPath.'/en-US/site.php', "<?php\n\nreturn ['Hello' => 'Hi'];\n");
    app(GeneralConfig::class)->allowAdminChanges = false;
    $this->actingAs(userWith([Translate::PHP_TRANSLATION_FILES_PERMISSION, Translate::SAVE_TRANSLATIONS_PERMISSION]));

    $this->get(controllersCpUrl('translations-utilities'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('phpExportError', 'The PHP translation files can’t be exported here: admin changes aren’t allowed in this environment. Export them in development, then deploy them.'));

    $this->post(actionUrl('utilities/export'));
    expect(controllersFlash('error'))->toBe('The PHP translation files can’t be exported here: admin changes aren’t allowed in this environment. Export them in development, then deploy them.')
        ->and(File::exists($this->langPath.'/fr/site.php'))->toBeFalse();

    $this->post(actionUrl('utilities/import'));
    expect(controllersFlash('success'))->toBe('1 translation(s) imported to the database.');
});

it('refuses invalid categories and languages in the PHP files utility', function (array $params) {
    $this->actingAs(userWith([Translate::PARSE_TEMPLATES_PERMISSION, Translate::PHP_TRANSLATION_FILES_PERMISSION, Translate::SAVE_TRANSLATIONS_PERMISSION]));

    $this->postJson(actionUrl('utilities/export'), $params)->assertStatus(400);
    $this->postJson(actionUrl('utilities/import'), $params)->assertStatus(400);
})->with([
    'an unknown category' => [['categories' => ['notconfigured']]],
    'an unknown language' => [['languages' => ['de']]],
    'no language' => [['languages' => []]],
]);

it('only exports the PHP files of the categories the user can access', function () {
    addMessage('Home', ['fr' => 'Accueil']);
    addMessage('Hello', ['fr' => 'Bonjour'], 'emails');
    $this->actingAs(userWith([
        Translate::PARSE_TEMPLATES_PERMISSION, Translate::PHP_TRANSLATION_FILES_PERMISSION,
        Translate::SAVE_TRANSLATIONS_PERMISSION,
        ONLY_SOME_CATEGORIES,
        PermissionHelper::categoryPermission('site'),
    ]));

    $this->postJson(actionUrl('utilities/export'), ['categories' => ['emails']])->assertStatus(400);
    $this->postJson(actionUrl('utilities/export'))->assertJson(['message' => '1 translation(s) exported to PHP files.']);

    expect($this->langPath.'/fr/site.php')->toBeFile()
        ->and($this->langPath.'/fr/emails.php')->not->toBeFile();
});

it('only shows the categories the user can access in the utilities', function () {
    $this->actingAs(userWith([
        Translate::PHP_TRANSLATION_FILES_PERMISSION,
        ONLY_SOME_CATEGORIES,
        PermissionHelper::categoryPermission('emails'),
        ONLY_SOME_LANGUAGES,
        PermissionHelper::languagePermission('fr'),
    ]));

    $this->get(controllersCpUrl('translations-utilities'))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('categories', [['value' => 'emails', 'label' => 'emails']])
            // Only the utilities of the user's permissions
            ->where('canParse', false)
            ->where('canUsePhpFiles', true)
            ->where('phpExportError', null)
            ->where('ai.allowed', false)
            ->where('languages.0.editable', false)
            ->where('languages.1.value', 'fr')
            ->where('languages.1.editable', true));
});

// The category permissions, on the messages page

it('only shows the categories the user can access on the messages page', function () {
    $this->actingAs(userWith([ONLY_SOME_CATEGORIES, PermissionHelper::categoryPermission('emails')]));

    // The first category the user can access
    $this->get(controllersCpUrl())->assertInertia(fn (AssertableInertia $page) => $page->where('category', 'emails')->where('categories', ['emails']));
    $this->get(controllersCpUrl('site'))->assertNotFound();
    $this->getJson(actionUrl('messages/get-translations').'?category=site')->assertStatus(400);
});

it('refuses the messages page without a category the user can access', function () {
    $this->actingAs(userWith([ONLY_SOME_CATEGORIES]));

    $this->get(controllersCpUrl())->assertForbidden();
});

it('needs the permission of each control panel page', function (string $path, string $permission) {
    $permissions = [
        'accessCp',
        PermissionHelper::categoryPermission('site'),
        Translate::ACCESS_PLUGIN_PERMISSION,
        Translate::EXPORT_TRANSLATIONS_PERMISSION,
        Translate::IMPORT_TRANSLATIONS_PERMISSION,
    ];

    // Every permission, but the one of the page
    $this->actingAs(User::factory()->withPermissions(array_values(array_diff($permissions, [$permission])))->create());

    $this->get(controllersCpUrl($path))->assertForbidden();
})->with([
    'messages' => ['site', Translate::ACCESS_PLUGIN_PERMISSION],
    'export' => ['export-messages', Translate::EXPORT_TRANSLATIONS_PERMISSION],
    'import' => ['import-messages', Translate::IMPORT_TRANSLATIONS_PERMISSION],
]);

it('tells the messages page what the empty translations fall back to', function (string $action) {
    $id = addMessage('Home', ['fr' => 'Accueil']);
    $this->actingAs(userWith());

    $this->getJson(actionUrl($action).'?category=site')
        ->assertJsonPath('fallbacks', [$id => ['fr-CA' => ['text' => 'Accueil', 'from' => 'fr']]]);
})->with([
    'with the translations' => ['messages/get-translations'],
    'after a save' => ['messages/get-fallbacks'],
]);

it('tells the messages page which languages the user can save', function () {
    $this->actingAs(userWith([Translate::SAVE_TRANSLATIONS_PERMISSION, ONLY_SOME_LANGUAGES, PermissionHelper::languagePermission('fr-CA')]));

    $languages = $this->getJson(actionUrl('messages/get-translations').'?category=site')->json('languages');

    expect(array_column($languages, 'editable', 'id'))->toBe(['en-US' => false, 'fr' => false, 'fr-CA' => true]);
});

// The dashboard widget

it('adds the widget to the dashboard for the users with the plugin access', function () {
    $this->actingAs(userWith());

    expect(app(WidgetTypes::class)->types()->all())->toContain(MissingTranslationsWidget::class)
        ->and(MissingTranslationsWidget::isSelectable())->toBeTrue();
});

it('shows the number of empty translations in the widget, linked to the messages page', function () {
    addMessage('Home', ['fr' => 'Accueil']);
    addMessage('Contact');
    addMessage('Hello', ['fr' => 'Bonjour', 'fr-CA' => 'Bonjour', 'en-US' => 'Hello'], 'emails');
    $this->actingAs(userWith());

    $html = (new MissingTranslationsWidget)->props()['html'];

    expect($html)->toContain('<th scope="row">site</th>')
        ->toContain('<th scope="row">emails</th>')
        ->toContain(e(controllersCpUrl('site', ['empty' => 'fr-CA'])))
        ->toContain('aria-label="1 empty translation in French (site)"')
        ->toContain('aria-label="2 empty translations in English (United States) (site)"')
        ->not->toContain(e(controllersCpUrl('emails')));
});

it('only shows the categories the user can access in the widget', function () {
    addMessage('Home');
    addMessage('Hello', [], 'emails');
    $this->actingAs(userWith([ONLY_SOME_CATEGORIES, PermissionHelper::categoryPermission('emails')]));

    $html = (new MissingTranslationsWidget)->props()['html'];

    expect($html)->toContain('<th scope="row">emails</th>')
        ->not->toContain('<th scope="row">site</th>');
});

it('says in the widget when every message is translated', function () {
    addMessage('Home', ['fr' => 'Accueil', 'fr-CA' => 'Accueil', 'en-US' => 'Home']);
    $this->actingAs(userWith());

    expect((new MissingTranslationsWidget)->props()['html'])->toBe('<p>All the messages are translated.</p>');
});

it('doesn’t show the translations in the widget without the plugin access', function () {
    addMessage('Home');
    $this->actingAs(User::factory()->withPermissions(['accessCp'])->create());

    expect((new MissingTranslationsWidget)->props()['html'])->toBe('<p>You aren’t allowed to access the translations.</p>')
        ->and(MissingTranslationsWidget::isSelectable())->toBeFalse();
});

it('says in the widget when the user can’t access any category', function () {
    addMessage('Home');
    $this->actingAs(userWith([ONLY_SOME_CATEGORIES]));

    expect((new MissingTranslationsWidget)->props()['html'])->toBe('<p>You aren’t allowed to access any translations category.</p>');
});

// Translate with AI

it('queues the translation of the selected messages with AI', function () {
    Queue::fake();
    controllersFakeAi();
    $home = addMessage('Home');
    $contact = addMessage('Contact', ['fr' => 'Nous joindre']);
    $other = addMessage('Other');
    $this->actingAs(userWith([Translate::SAVE_TRANSLATIONS_PERMISSION, Translate::TRANSLATE_WITH_AI_PERMISSION]));

    $this->postJson(actionUrl('messages/translate-with-ai'), [
        'category' => 'site',
        'sourceMessageId' => [$home, $contact],
        'sourceLanguage' => '',
        'targetLanguages' => ['fr', 'fr-CA'],
    ])->assertOk()->assertJson(['success' => true, 'message' => '3 translations are queued for AI.']);

    Queue::assertPushed(TranslateWithAiJob::class, fn (TranslateWithAiJob $job) => $job->category === 'site'
        && $job->sourceMessageIds === [$home, $contact]
        && $job->sourceLanguage === ''
        && $job->targetLanguages === ['fr', 'fr-CA']
        && $job->overwrite === false
        && $job->allowHtml === false);
    expect(translation($other, 'fr'))->toBeNull();
});

it('counts the translations replaced with AI', function () {
    Queue::fake();
    controllersFakeAi();
    $home = addMessage('Home', ['fr' => 'Accueil']);
    $this->actingAs(userWith([Translate::SAVE_TRANSLATIONS_PERMISSION, Translate::TRANSLATE_WITH_AI_PERMISSION, Translate::SAVE_HTML_TRANSLATIONS_PERMISSION]));

    $this->postJson(actionUrl('messages/translate-with-ai'), ['category' => 'site', 'sourceMessageId' => [$home], 'targetLanguages' => ['fr'], 'overwrite' => true])
        ->assertJson(['success' => true, 'message' => '1 translation is queued for AI.']);

    Queue::assertPushed(TranslateWithAiJob::class, fn (TranslateWithAiJob $job) => $job->overwrite && $job->allowHtml);
});

it('doesn’t queue a translation with AI without anything to translate', function () {
    Queue::fake();
    controllersFakeAi();
    $home = addMessage('Home', ['fr' => 'Accueil']);
    $this->actingAs(userWith([Translate::SAVE_TRANSLATIONS_PERMISSION, Translate::TRANSLATE_WITH_AI_PERMISSION]));

    $this->postJson(actionUrl('messages/translate-with-ai'), ['category' => 'site', 'sourceMessageId' => [$home], 'targetLanguages' => ['fr']])
        ->assertJson(['success' => false])
        ->assertJsonPath('error', fn (string $error) => str_starts_with($error, 'Nothing to translate: the selected messages have no text in the message (its key), or are already translated'));
    // From a language without translations, with a hint
    $this->postJson(actionUrl('messages/translate-with-ai'), ['category' => 'site', 'sourceMessageId' => [$home], 'sourceLanguage' => 'en-US', 'targetLanguages' => ['fr-CA']])
        ->assertJson(['success' => false])
        ->assertJsonPath('error', fn (string $error) => str_contains($error, 'English (United States)') && str_contains($error, 'To translate from the messages themselves'));

    Queue::assertNothingPushed();
});

it('says when no AI provider is available', function () {
    Queue::fake();
    controllersFakeAi(available: false);
    $home = addMessage('Home');
    $this->actingAs(userWith([Translate::SAVE_TRANSLATIONS_PERMISSION, Translate::TRANSLATE_WITH_AI_PERMISSION, Translate::PARSE_TEMPLATES_PERMISSION, Translate::PHP_TRANSLATION_FILES_PERMISSION]));

    $error = 'No AI provider is available for translating: choose one in Settings → AI.';
    $this->postJson(actionUrl('messages/translate-with-ai'), ['category' => 'site', 'sourceMessageId' => [$home], 'targetLanguages' => ['fr']])
        ->assertExactJson(['success' => false, 'error' => $error]);
    $this->postJson(actionUrl('utilities/translate-empty'), ['targetLanguages' => ['fr']])
        ->assertExactJson(['success' => false, 'error' => $error]);

    Queue::assertNothingPushed();
});

it('refuses invalid parameters of a translation with AI', function (array $params, int $status) {
    Queue::fake();
    controllersFakeAi();
    $home = addMessage('Home');
    $this->actingAs(userWith([Translate::SAVE_TRANSLATIONS_PERMISSION, Translate::TRANSLATE_WITH_AI_PERMISSION]));

    $this->postJson(actionUrl('messages/translate-with-ai'), [
        'category' => 'site',
        'sourceMessageId' => [$home],
        'targetLanguages' => ['fr'],
        ...$params,
    ])->assertStatus($status);

    Queue::assertNothingPushed();
})->with([
    'an unknown category' => [['category' => 'notconfigured'], 400],
    'an unknown source language' => [['sourceLanguage' => 'de'], 400],
    'no target language' => [['targetLanguages' => []], 400],
    'the source language as the only target' => [['sourceLanguage' => 'fr', 'targetLanguages' => ['fr']], 400],
    'only unknown target languages' => [['targetLanguages' => ['de']], 400],
    'target languages that aren’t a list' => [['targetLanguages' => 'fr'], 400],
    'no messages' => [['sourceMessageId' => []], 400],
]);

it('only translates with AI to the languages the user can save', function () {
    Queue::fake();
    controllersFakeAi();
    $home = addMessage('Home');
    $this->actingAs(userWith([
        Translate::SAVE_TRANSLATIONS_PERMISSION,
        Translate::TRANSLATE_WITH_AI_PERMISSION,
        Translate::PARSE_TEMPLATES_PERMISSION, Translate::PHP_TRANSLATION_FILES_PERMISSION,
        ONLY_SOME_LANGUAGES,
        PermissionHelper::languagePermission('fr'),
    ]));

    $this->postJson(actionUrl('messages/translate-with-ai'), ['category' => 'site', 'sourceMessageId' => [$home], 'targetLanguages' => ['fr', 'fr-CA']])
        ->assertForbidden();
    $this->postJson(actionUrl('utilities/translate-empty'), ['targetLanguages' => ['fr-CA']])->assertForbidden();
    Queue::assertNothingPushed();

    $this->postJson(actionUrl('messages/translate-with-ai'), ['category' => 'site', 'sourceMessageId' => [$home], 'targetLanguages' => ['fr']])
        ->assertJson(['success' => true]);
});

it('only translates with AI the categories the user can access', function () {
    Queue::fake();
    controllersFakeAi();
    $hello = addMessage('Hello', [], 'emails');
    addMessage('Home');
    $this->actingAs(userWith([
        Translate::SAVE_TRANSLATIONS_PERMISSION,
        Translate::TRANSLATE_WITH_AI_PERMISSION,
        Translate::PARSE_TEMPLATES_PERMISSION, Translate::PHP_TRANSLATION_FILES_PERMISSION,
        ONLY_SOME_CATEGORIES,
        PermissionHelper::categoryPermission('site'),
    ]));

    $this->postJson(actionUrl('messages/translate-with-ai'), ['category' => 'emails', 'sourceMessageId' => [$hello], 'targetLanguages' => ['fr']])
        ->assertStatus(400);
    $this->postJson(actionUrl('utilities/translate-empty'), ['categories' => ['emails'], 'targetLanguages' => ['fr']])->assertStatus(400);

    // All the categories: only the ones the user can access
    $this->postJson(actionUrl('utilities/translate-empty'), ['targetLanguages' => ['fr']])
        ->assertJson(['success' => true, 'message' => '1 translation is queued for AI.']);
    Queue::assertPushed(TranslateWithAiJob::class, 1);
    Queue::assertPushed(TranslateWithAiJob::class, fn (TranslateWithAiJob $job) => $job->category === 'site');
});

it('queues the translation of the empty messages of every category with AI', function () {
    Queue::fake();
    controllersFakeAi();
    addMessage('Home');
    addMessage('Contact', ['fr' => 'Nous joindre']);
    addMessage('Hello', [], 'emails');
    $this->actingAs(userWith([Translate::SAVE_TRANSLATIONS_PERMISSION, Translate::TRANSLATE_WITH_AI_PERMISSION, Translate::PARSE_TEMPLATES_PERMISSION, Translate::PHP_TRANSLATION_FILES_PERMISSION]));

    // Every category by default
    $this->postJson(actionUrl('utilities/translate-empty'), ['targetLanguages' => ['fr', 'fr-CA']])
        ->assertJson(['success' => true, 'message' => '5 translations are queued for AI.']);

    // A job per category
    Queue::assertPushed(TranslateWithAiJob::class, 2);
    Queue::assertPushed(TranslateWithAiJob::class, fn (TranslateWithAiJob $job) => $job->category === 'emails'
        && $job->sourceMessageIds === null
        && $job->overwrite === false);
});

it('queues the translation of the empty messages of the chosen categories with AI', function () {
    Queue::fake();
    controllersFakeAi();
    addMessage('Home');
    addMessage('Hello', [], 'emails');
    $this->actingAs(userWith([Translate::SAVE_TRANSLATIONS_PERMISSION, Translate::TRANSLATE_WITH_AI_PERMISSION, Translate::PARSE_TEMPLATES_PERMISSION, Translate::PHP_TRANSLATION_FILES_PERMISSION]));

    $this->postJson(actionUrl('utilities/translate-empty'), ['categories' => ['emails'], 'targetLanguages' => ['fr']])
        ->assertJson(['success' => true, 'message' => '1 translation is queued for AI.']);

    Queue::assertPushed(TranslateWithAiJob::class, 1);
    Queue::assertPushed(TranslateWithAiJob::class, fn (TranslateWithAiJob $job) => $job->category === 'emails');
});

it('doesn’t queue the translation of the empty messages when there are none', function () {
    Queue::fake();
    controllersFakeAi();
    addMessage('Home', ['fr' => 'Accueil']);
    $this->actingAs(userWith([Translate::SAVE_TRANSLATIONS_PERMISSION, Translate::TRANSLATE_WITH_AI_PERMISSION, Translate::PARSE_TEMPLATES_PERMISSION, Translate::PHP_TRANSLATION_FILES_PERMISSION]));

    $this->postJson(actionUrl('utilities/translate-empty'), ['targetLanguages' => ['fr']])
        ->assertJson(['success' => false])
        ->assertJsonPath('error', fn (string $error) => str_starts_with($error, 'Nothing to translate: no empty translation in the chosen languages'));

    Queue::assertNothingPushed();
});

it('reports the progress of a translation with AI queued by the user', function () {
    // A queue tracked by Craft, whose jobs wait for a worker
    config()->set('queue.default', 'database');
    controllersFakeAi();
    $home = addMessage('Home');
    $user = userWith([Translate::SAVE_TRANSLATIONS_PERMISSION, Translate::TRANSLATE_WITH_AI_PERMISSION]);
    $this->actingAs($user);

    $jobId = $this->postJson(actionUrl('messages/translate-with-ai'), ['category' => 'site', 'sourceMessageId' => [$home], 'targetLanguages' => ['fr']])
        ->assertJson(['success' => true])
        ->json('jobId');

    expect($jobId)->toBeString()
        ->and(cache()->get("translations-admin:ai-job-owner:{$jobId}"))->toBe($user->id)
        ->and(translation($home, 'fr'))->toBeNull();
    $this->getJson(actionUrl('messages/ai-jobs')."?uids={$jobId}")
        ->assertExactJson(['jobs' => [$jobId => ['status' => 'pending', 'progress' => 0, 'label' => null, 'error' => null]]]);
});

it('says why a translation with AI failed in the queue', function () {
    config()->set('queue.default', 'database');
    controllersFakeAi(error: 'Invalid API key');
    $home = addMessage('Home');
    $this->actingAs(userWith([Translate::TRANSLATE_WITH_AI_PERMISSION]));
    $jobId = $this->postJson(actionUrl('messages/translate-with-ai'), ['category' => 'site', 'sourceMessageId' => [$home], 'targetLanguages' => ['fr']])
        ->json('jobId');

    $this->artisan('queue:work --once');

    $this->getJson(actionUrl('messages/ai-jobs')."?uids={$jobId}")
        ->assertJsonPath("jobs.{$jobId}.status", 'failed')
        ->assertJsonPath("jobs.{$jobId}.error", 'Invalid API key');
});

it('says why the translation with AI failed with a queue that runs it right away', function () {
    // The sync queue of the tests runs the job in the request
    controllersFakeAi(error: 'Invalid API key');
    $home = addMessage('Home');
    $this->actingAs(userWith([Translate::TRANSLATE_WITH_AI_PERMISSION]));

    $this->postJson(actionUrl('messages/translate-with-ai'), ['category' => 'site', 'sourceMessageId' => [$home], 'targetLanguages' => ['fr']])
        ->assertExactJson(['success' => false, 'error' => 'The translation with AI failed: Invalid API key']);
    $this->postJson(actionUrl('utilities/translate-empty'), ['targetLanguages' => ['fr']])
        ->assertExactJson(['success' => false, 'error' => 'The translation with AI failed: Invalid API key']);
});

it('translates the other categories with AI when one fails with a queue that runs it right away', function () {
    controllersFakeAi(error: 'Only Broken');
    addMessage('Broken', [], 'emails');
    $home = addMessage('Home');
    $this->actingAs(userWith([Translate::SAVE_TRANSLATIONS_PERMISSION, Translate::TRANSLATE_WITH_AI_PERMISSION]));

    $this->postJson(actionUrl('utilities/translate-empty'), ['categories' => ['emails', 'site'], 'targetLanguages' => ['fr']])
        ->assertJson(['success' => true, 'error' => 'The translation with AI failed in emails: Only Broken']);
    expect(translation($home, 'fr'))->toBe('FR Home');
});

it('translates with AI right away with a queue that isn’t tracked', function () {
    // The sync queue of the tests runs the job in the request
    controllersFakeAi();
    $home = addMessage('Home');
    $this->actingAs(userWith([Translate::SAVE_TRANSLATIONS_PERMISSION, Translate::TRANSLATE_WITH_AI_PERMISSION]));

    $this->postJson(actionUrl('messages/translate-with-ai'), ['category' => 'site', 'sourceMessageId' => [$home], 'targetLanguages' => ['fr']])
        ->assertJson(['success' => true, 'jobId' => null]);

    expect(translation($home, 'fr'))->toBe('FR Home');
});

it('reports the progress of the translations with AI the user queued', function () {
    $user = userWith([Translate::SAVE_TRANSLATIONS_PERMISSION, Translate::TRANSLATE_WITH_AI_PERMISSION]);
    $this->actingAs($user);
    app(JobProgress::class)->queued('first-job', 'Translating');
    cache()->put('translations-admin:ai-job-owner:first-job', $user->id);
    // The job translating the remaining messages, queued by the first one
    app(JobProgress::class)->queued('next-job', 'Translating');
    app(JobProgress::class)->setProgress('next-job', 'Translating', 40, '20 of 50 translations');
    app(JobProgress::class)->updateStatus('next-job', JobStatus::Reserved);
    cache()->put('translations-admin:ai-job-next:first-job', 'next-job');
    app(JobProgress::class)->queued('pending-job', 'Translating');
    // As the Redis cache store gives it back
    cache()->put('translations-admin:ai-job-owner:pending-job', (string) $user->id);

    $this->getJson(actionUrl('messages/ai-jobs').'?uids=first-job,pending-job,unknown-job')->assertExactJson(['jobs' => [
        'first-job' => ['status' => 'running', 'progress' => 40, 'label' => '20 of 50 translations', 'error' => null],
        'pending-job' => ['status' => 'pending', 'progress' => 0, 'label' => null, 'error' => null],
        // Done and removed, or unknown: nothing to wait for
        'unknown-job' => ['status' => 'done', 'progress' => 100, 'label' => null, 'error' => null],
    ]]);
});

it('doesn’t report the progress of the jobs queued by someone else', function () {
    $other = userWith([Translate::SAVE_TRANSLATIONS_PERMISSION, Translate::TRANSLATE_WITH_AI_PERMISSION]);
    $this->actingAs(userWith([Translate::SAVE_TRANSLATIONS_PERMISSION, Translate::TRANSLATE_WITH_AI_PERMISSION]));
    app(JobProgress::class)->queued('their-job', 'Translating');
    cache()->put('translations-admin:ai-job-owner:their-job', $other->id);
    // Nor of the other jobs (e.g. of another plugin)
    app(JobProgress::class)->queued('other-job', 'Something else');

    $this->getJson(actionUrl('messages/ai-jobs').'?uids=their-job,other-job')->assertExactJson(['jobs' => [
        'their-job' => ['status' => 'done', 'progress' => 100, 'label' => null, 'error' => null],
        'other-job' => ['status' => 'done', 'progress' => 100, 'label' => null, 'error' => null],
    ]]);
});

it('ignores the invalid job IDs', function () {
    $this->actingAs(userWith([Translate::SAVE_TRANSLATIONS_PERMISSION, Translate::TRANSLATE_WITH_AI_PERMISSION]));

    $this->getJson(actionUrl('messages/ai-jobs').'?uids=a%20b,'.str_repeat('x', 65))->assertExactJson(['jobs' => []]);
    $this->getJson(actionUrl('messages/ai-jobs').'?uids[]=x')->assertExactJson(['jobs' => []]);
});

// Settings: only for the admins, when admin changes are allowed

it('only shows the settings page to the admins', function () {
    $this->actingAs(userWith([
        Translate::SAVE_TRANSLATIONS_PERMISSION,
        Translate::ADD_TRANSLATIONS_PERMISSION,
        Translate::DELETE_TRANSLATIONS_PERMISSION,
        Translate::EXPORT_TRANSLATIONS_PERMISSION,
        Translate::IMPORT_TRANSLATIONS_PERMISSION,
        Translate::PARSE_TEMPLATES_PERMISSION, Translate::PHP_TRANSLATION_FILES_PERMISSION,
    ]));

    $this->get(controllersCpUrl('plugin-settings'))->assertForbidden();
    $this->post(actionUrl('settings/save'), ['settings' => ['pluginName' => 'Renamed']])->assertForbidden();
    $this->postJson(actionUrl('settings/render-ui'), ['values' => ['pluginName' => 'x'], 'scope' => ['settings']])->assertForbidden();

    expect(Translate::getInstance()->getSettings()->pluginName)->toBe('Translations');
});

it('doesn’t have the Change translations settings permission anymore', function () {
    $permissions = (fn () => $this->getPermissions())->call(Translate::getInstance());
    $names = [];
    $collect = function (iterable $permissions) use (&$collect, &$names) {
        foreach ($permissions as $permission) {
            $names[] = $permission->key;
            $collect($permission->nested);
        }
    };
    $collect($permissions);

    expect($names)->toContain(Translate::SAVE_TRANSLATIONS_PERMISSION, Translate::TRANSLATE_WITH_AI_PERMISSION)
        ->not->toContain('changeTranslationsSettings');
});

it('shows the settings page to the admins', function () {
    $this->actingAs(User::factory()->admin()->create());

    $this->get(controllersCpUrl('plugin-settings'))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('ui.refreshable', true)->has('refreshUrl'));
});

it('saves the settings', function () {
    // Without the categories of the config file, which override them
    config()->set('craft.translations-admin', []);
    $this->actingAs(User::factory()->admin()->create());

    // Every setting of the page, with another value than its default one
    $this->post(actionUrl('settings/save'), ['settings' => [
        'pluginName' => 'Renamed',
        'categories' => [['category' => 'other']],
        'addMissingTranslations' => false,
        'addMissingSiteRequestOnly' => false,
        'addMissingFromTemplatesOnly' => true,
        'excludedMessages' => [['message' => 'Excluded']],
        'gqlCacheInvalidation' => Settings::GQL_CACHE_INVALIDATION_STATIC_MESSAGES,
    ]])->assertRedirect(controllersCpUrl('plugin-settings'));

    expect(controllersFlash('success'))->toBe('Plugin settings saved.')
        ->and(controllersStoredSetting('pluginName'))->toBe('Renamed')
        ->and(array_values(ProjectConfigHelper::unpackAssociativeArrays(controllersStoredSetting('categories'))))->toBe([['category' => 'other']])
        ->and(controllersStoredSetting('addMissingTranslations'))->toBeFalse()
        ->and(controllersStoredSetting('addMissingSiteRequestOnly'))->toBeFalse()
        ->and(controllersStoredSetting('addMissingFromTemplatesOnly'))->toBeTrue()
        ->and(array_values(ProjectConfigHelper::unpackAssociativeArrays(controllersStoredSetting('excludedMessages'))))->toBe([['message' => 'Excluded']])
        ->and(controllersStoredSetting('gqlCacheInvalidation'))->toBe(Settings::GQL_CACHE_INVALIDATION_STATIC_MESSAGES);
});

it('only saves the settings of the settings page of this plugin', function () {
    $this->actingAs(User::factory()->admin()->create());

    $this->post(actionUrl('settings/save'), [
        'pluginHandle' => 'another-plugin',
        // Set in the config file
        'settings' => ['pluginName' => 'Renamed', 'templatePaths' => ['/etc']],
    ]);

    expect(controllersStoredSetting('pluginName'))->toBe('Renamed')
        ->and(controllersStoredSetting('templatePaths'))->toBeNull()
        ->and(Translate::getInstance()->getSettings()->templatePaths)->toBe([])
        ->and(app(ProjectConfig::class)->get('plugins.another-plugin'))->toBeNull();
});

it('refuses settings that aren’t an array', function () {
    $this->actingAs(User::factory()->admin()->create());

    $this->post(actionUrl('settings/save'), ['settings' => 'x'])->assertStatus(400);
});

it('requires the plugin name', function () {
    $this->actingAs(User::factory()->admin()->create());
    $stored = controllersStoredSetting('pluginName');

    $this->post(actionUrl('settings/save'), ['settings' => ['pluginName' => ' ']])
        ->assertRedirect()
        ->assertSessionHasErrors(['settings.pluginName' => 'The Plugin Name field is required.']);
    // Nothing is saved
    expect(controllersStoredSetting('pluginName'))->toBe($stored);

    // A JSON request gets the errors
    $this->postJson(actionUrl('settings/save'), ['settings' => ['pluginName' => ' ']])
        ->assertStatus(422)
        ->assertJsonPath('errors', ['settings.pluginName' => ['The Plugin Name field is required.']]);
});

it('shows the errors of the settings in the language of the request', function () {
    config()->set('craft.translations-admin', []);
    $this->actingAs(User::factory()->admin()->create());
    // The action URL of the French site
    $url = preg_replace('#^(https?://[^/]+)/#', '$1/fr/', actionUrl('settings/save'));

    $errors = $this->postJson($url, ['settings' => ['pluginName' => ' ', 'categories' => [['category' => 'forms/contact']]]])
        ->assertStatus(422)
        ->json('errors');

    expect($errors['settings.categories'][0])->toStartWith('Les catégories ne peuvent contenir que des lettres')
        ->and($errors['settings.pluginName'][0])->toContain('Nom du plugin')
        ->not->toContain('Plugin Name');
});

it('shows the settings page read-only, and doesn’t save them, without admin changes', function () {
    app(GeneralConfig::class)->allowAdminChanges = false;
    $this->actingAs(User::factory()->admin()->create());

    $this->get(controllersCpUrl('plugin-settings'))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('ui.refreshable', false)->missing('refreshUrl'));
    $this->post(actionUrl('settings/save'), ['settings' => ['pluginName' => 'Renamed']])->assertForbidden();
    $this->postJson(actionUrl('settings/render-ui'), ['values' => ['pluginName' => 'x'], 'scope' => ['settings']])->assertForbidden();

    expect(Translate::getInstance()->getSettings()->pluginName)->toBe('Translations');
});

// Categories in the settings (without the categories of the config file, which override them)

it('normalizes the categories of the settings', function () {
    config()->set('craft.translations-admin', []);
    $this->actingAs(User::factory()->admin()->create());

    // Blank and duplicate categories are ignored, and the spaces around them are removed
    $this->post(actionUrl('settings/save'), ['settings' => [
        'categories' => [['category' => 'site'], ['category' => '  '], ['category' => ' other '], ['category' => 'site ']],
    ]])->assertSessionHasNoErrors();

    // Stored as rows, like the previous versions
    expect(array_values(ProjectConfigHelper::unpackAssociativeArrays(controllersStoredSetting('categories'))))->toBe([['category' => 'site'], ['category' => 'other']])
        ->and(Translate::getInstance()->getSettings()->getCategories())->toBe(['site', 'other']);
});

it('requires a category', function () {
    config()->set('craft.translations-admin', []);
    $this->actingAs(User::factory()->admin()->create());

    $this->post(actionUrl('settings/save'), ['settings' => ['categories' => [['category' => '']]]])
        ->assertSessionHasErrors('settings.categories');
});

it('normalizes the categories that aren’t validated, like the ones of the config file', function () {
    Translate::getInstance()->getSettings()->categories = [['category' => ''], ['category' => 'other'], ['category' => ' other ']];

    expect(Translate::getInstance()->getSettings()->getCategories())->toBe(['other']);
});

it('only saves categories with letters, numbers, hyphens and underscores', function () {
    config()->set('craft.translations-admin', []);
    $this->actingAs(User::factory()->admin()->create());
    $stored = controllersStoredSetting('categories');

    $this->post(actionUrl('settings/save'), ['settings' => [
        'categories' => [['category' => 'site'], ['category' => 'forms/contact'], ['category' => 'a b'], ['category' => 'Valid_category-2']],
    ]])->assertSessionHasErrors([
        'settings.categories' => 'Categories can only contain letters, numbers, hyphens and underscores: forms/contact, a b.',
    ]);

    expect(controllersStoredSetting('categories'))->toBe($stored);
});

it('doesn’t save the categories with the name of a page of the plugin', function () {
    config()->set('craft.translations-admin', []);
    $this->actingAs(User::factory()->admin()->create());

    $this->post(actionUrl('settings/save'), ['settings' => [
        'categories' => [['category' => 'site'], ['category' => 'export-messages'], ['category' => 'Plugin-Settings']],
    ]])->assertSessionHasErrors(['settings.categories' => 'Categories can’t have the name of a page of the plugin: export-messages, Plugin-Settings.']);
});

it('doesn’t save categories that only differ by case', function () {
    config()->set('craft.translations-admin', []);
    $this->actingAs(User::factory()->admin()->create());

    $this->post(actionUrl('settings/save'), ['settings' => [
        'categories' => [['category' => 'site'], ['category' => 'Site'], ['category' => 'emails']],
    ]])->assertSessionHasErrors(['settings.categories' => 'Categories can’t only differ by case: Site.']);
});

it('saves the other settings when the config file sets the categories', function () {
    // The categories of the config file (e.g. `forms/contact`) aren't validated: they aren't saved
    config()->set('craft.translations-admin', ['categories' => ['site', 'forms/contact']]);
    Translate::getInstance()->getSettings()->categories = ['site', 'forms/contact'];
    $this->actingAs(User::factory()->admin()->create());

    $this->post(actionUrl('settings/save'), ['settings' => ['pluginName' => 'Renamed']])->assertSessionHasNoErrors();

    expect(controllersStoredSetting('pluginName'))->toBe('Renamed');
});
