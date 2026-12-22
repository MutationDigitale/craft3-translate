<?php

use CraftCms\Cms\Mcp\Attributes\RequiresPermission;
use CraftCms\Cms\Mcp\CapabilityRegistry;
use CraftCms\Cms\Mcp\McpActor;
use CraftCms\Cms\User\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Mcp\Exception\ToolCallException;
use mutation\translate\helpers\PermissionHelper;
use mutation\translate\mcp\TranslationsCapabilities;
use mutation\translate\models\Message;
use mutation\translate\Translate;

/**
 * The translations tools of Craft's AI assistant and MCP server, called as a user.
 */

/**
 * The tools, as a user
 */
function mcpToolsAs(User $user): TranslationsCapabilities
{
    test()->actingAs($user);
    // The user of an MCP request
    $request = Request::create('/mcp');
    $request->setUserResolver(fn () => $user);

    return app()->make(TranslationsCapabilities::class, ['actor' => new McpActor($request)]);
}

function mcpToolsSaver(array $permissions = []): User
{
    return userWith([Translate::SAVE_TRANSLATIONS_PERMISSION, ...$permissions]);
}

it('registers the tools', function () {
    $tools = app(CapabilityRegistry::class)->definitions()->getTools();

    expect(array_keys($tools))->toContain('translations_overview', 'translations_search', 'translations_save');
});

it('lists the categories with their number of messages and empty translations, and the languages', function () {
    addMessage('Home', ['fr' => 'Accueil']);
    addMessage('Contact', ['fr' => ' ', 'fr-CA' => 'Nous joindre']);
    addMessage('Hello', [], 'emails');

    $overview = mcpToolsAs(mcpToolsSaver([ONLY_SOME_LANGUAGES, PermissionHelper::languagePermission('fr')]))->overview();

    expect($overview['categories'])->toBe([
        ['category' => 'site', 'messages' => 2, 'empty' => ['en-US' => 2, 'fr' => 1, 'fr-CA' => 1]],
        ['category' => 'emails', 'messages' => 1, 'empty' => ['en-US' => 1, 'fr' => 1, 'fr-CA' => 1]],
    ])
        ->and(array_column($overview['languages'], 'canSave', 'id'))->toBe(['en-US' => false, 'fr' => true, 'fr-CA' => false]);
});

it('only lists the categories the user can access, and the languages they can’t save without the permission', function () {
    $user = userWith([ONLY_SOME_CATEGORIES, PermissionHelper::categoryPermission('emails')]);

    $overview = mcpToolsAs($user)->overview();

    expect(array_column($overview['categories'], 'category'))->toBe(['emails'])
        ->and(array_unique(array_column($overview['languages'], 'canSave')))->toBe([false]);
});

it('searches the messages by text in the message or its translations, or the empty ones in a language', function () {
    $home = addMessage('Home', ['fr' => 'Accueil']);
    $contact = addMessage('Contact', ['fr' => 'Nous JOINDRE', 'fr-CA' => '']);
    addMessage('About', ['fr' => 'À propos', 'fr-CA' => 'À propos']);
    $tools = mcpToolsAs(userWith());

    $byText = $tools->search('site', 'joindre');
    $empty = $tools->search('site', emptyIn: 'fr-CA');
    $paged = $tools->search('site', limit: 1, offset: 1);

    expect($byText)->toBe([
        'total' => 1,
        'offset' => 0,
        'messages' => [['id' => $contact, 'message' => 'Contact', 'translations' => ['en-US' => null, 'fr' => 'Nous JOINDRE', 'fr-CA' => null]]],
    ])
        ->and(array_column($empty['messages'], 'id'))->toEqualCanonicalizing([$home, $contact])
        ->and($paged['total'])->toBe(3)
        ->and($paged['messages'])->toHaveCount(1);
});

it('refuses the categories the user can’t access and the unknown languages', function (string $category, ?string $emptyIn) {
    $user = userWith([ONLY_SOME_CATEGORIES, PermissionHelper::categoryPermission('site')]);

    mcpToolsAs($user)->search($category, emptyIn: $emptyIn);
})->throws(ToolCallException::class)->with([
    'inaccessible category' => ['emails', null],
    'unknown category' => ['other', null],
    'unknown language' => ['site', 'de'],
]);

it('only fills the empty translations, unless they’re replaced', function () {
    $empty = addMessage('Home', ['fr' => '']);
    $filled = addMessage('Contact', ['fr' => 'Nous joindre']);
    $tools = mcpToolsAs(mcpToolsSaver());

    $result = $tools->save('site', 'fr', [
        ['id' => $empty, 'translation' => 'Accueil'],
        ['message' => 'Contact', 'translation' => 'Contactez-nous'],
        ['message' => 'Unknown', 'translation' => 'Inconnu'],
        ['id' => $empty, 'translation' => 'Maison'],
    ]);

    expect($result['saved'])->toBe(1)
        ->and(array_column($result['skipped'], 'reason'))->toBe([
            'Already translated (set overwrite to replace it).',
            'Not a message of the [site] category.',
            'The message is given more than once: only its first translation is saved.',
        ])
        ->and(translation($empty, 'fr'))->toBe('Accueil')
        ->and(translation($filled, 'fr'))->toBe('Nous joindre');

    $replaced = $tools->save('site', 'fr', [['id' => $filled, 'translation' => 'Contactez-nous']], overwrite: true);

    expect($replaced['saved'])->toBe(1)
        ->and(translation($filled, 'fr'))->toBe('Contactez-nous');
});

it('doesn’t replace a translation saved by someone else after the tool read it', function () {
    $id = addMessage('Home');
    $tools = mcpToolsAs(mcpToolsSaver());
    // Saved right before the save of the tool (e.g. in the control panel)
    $savedMeanwhile = false;
    DB::connection()->beforeExecuting(function (string $query) use ($id, &$savedMeanwhile) {
        if (! $savedMeanwhile && str_contains(strtolower($query), 'for update')) {
            $savedMeanwhile = true;
            DB::table(Message::TABLE)->where('id', $id)->where('language', 'fr')->update(['translation' => 'Accueil (humain)']);
        }
    });

    $result = $tools->save('site', 'fr', [['id' => $id, 'translation' => 'Accueil'], ['message' => 'Home', 'translation' => '']]);

    expect($savedMeanwhile)->toBeTrue()
        ->and($result['saved'])->toBe(0)
        ->and(array_column($result['skipped'], 'reason'))->toContain('Already translated (set overwrite to replace it).')
        ->and(translation($id, 'fr'))->toBe('Accueil (humain)');
});

it('doesn’t save a message of another category', function () {
    $email = addMessage('Hello', [], 'emails');

    $result = mcpToolsAs(mcpToolsSaver())->save('site', 'fr', [['id' => $email, 'translation' => 'Bonjour']]);

    expect($result['saved'])->toBe(0)
        ->and(translation($email, 'fr'))->toBeNull();
});

it('only saves the languages the user can save', function () {
    $id = addMessage('Home');
    $tools = mcpToolsAs(mcpToolsSaver([ONLY_SOME_LANGUAGES, PermissionHelper::languagePermission('fr')]));

    expect($tools->save('site', 'fr', [['id' => $id, 'translation' => 'Accueil']])['saved'])->toBe(1)
        ->and(fn () => $tools->save('site', 'fr-CA', [['id' => $id, 'translation' => 'Accueil']]))->toThrow(ToolCallException::class)
        ->and(translation($id, 'fr-CA'))->toBeNull();
});

it('only saves the categories the user can access', function () {
    $id = addMessage('Hello', [], 'emails');
    $tools = mcpToolsAs(mcpToolsSaver([ONLY_SOME_CATEGORIES, PermissionHelper::categoryPermission('site')]));

    expect(fn () => $tools->save('emails', 'fr', [['id' => $id, 'translation' => 'Bonjour']]))->toThrow(ToolCallException::class)
        ->and(translation($id, 'fr'))->toBeNull();
});

it('needs the HTML permission to save new HTML', function () {
    $new = addMessage('<b>Home</b>');
    $same = addMessage('<i>Contact</i>', ['fr' => '<i>Nous joindre</i>']);
    $tools = mcpToolsAs(mcpToolsSaver());

    $result = $tools->save('site', 'fr', [
        ['id' => $new, 'translation' => '<b>Accueil</b>'],
        // The HTML that's already saved can be sent again
        ['id' => $same, 'translation' => '<i>Nous joindre</i>'],
    ], overwrite: true);

    expect($result['saved'])->toBe(1)
        ->and($result['skipped'][0]['reason'])->toBe('You aren’t allowed to save HTML in the translations.')
        ->and(translation($new, 'fr'))->toBeNull();
});

it('saves HTML with the HTML permission', function () {
    $id = addMessage('<b>Home</b>');

    $result = mcpToolsAs(mcpToolsSaver([Translate::SAVE_HTML_TRANSLATIONS_PERMISSION]))->save('site', 'fr', [['id' => $id, 'translation' => '<b>Accueil</b>']]);

    expect($result['saved'])->toBe(1)
        ->and(translation($id, 'fr'))->toBe('<b>Accueil</b>');
});

it('requires the plugin access for every tool, and “Save translations” to save', function () {
    $permissions = fn (string $method) => array_map(
        fn (ReflectionAttribute $attribute) => $attribute->newInstance()->permission,
        new ReflectionMethod(TranslationsCapabilities::class, $method)->getAttributes(RequiresPermission::class),
    );

    expect($permissions('overview'))->toBe(['accessCp', Translate::ACCESS_PLUGIN_PERMISSION])
        ->and($permissions('search'))->toBe(['accessCp', Translate::ACCESS_PLUGIN_PERMISSION])
        ->and($permissions('save'))->toBe(['accessCp', Translate::ACCESS_PLUGIN_PERMISSION, Translate::SAVE_TRANSLATIONS_PERMISSION]);
});
