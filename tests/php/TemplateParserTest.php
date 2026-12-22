<?php

use CraftCms\Aliases\Aliases;
use CraftCms\Cms\Support\Facades\Deprecator;
use Illuminate\Support\Facades\DB;
use mutation\translate\helpers\PermissionHelper;
use mutation\translate\models\SourceMessage;
use mutation\translate\Translate;

/**
 * Parses the fixture templates (tests/php/fixtures) to add the missing messages, in the `site` and `other` categories.
 */
beforeEach(function () {
    Translate::getInstance()->getSettings()->categories = ['site', 'other'];
});

/**
 * Parses the templates with these template paths (the `templatePaths` setting), and returns the number of messages added
 *
 * @param  string[]  $paths  Folders of tests/php/fixtures, or other paths
 */
function templateParserParse(array $paths, ?array $categories = null): int
{
    Translate::getInstance()->getSettings()->templatePaths = array_map(fn ($path) => str_starts_with($path, '@') || str_starts_with($path, '/') || $path === '' ? $path : __DIR__."/fixtures/{$path}", $paths);

    return Translate::getInstance()->template->parseTemplates($categories);
}

/**
 * The messages of a category, sorted
 *
 * @return string[]
 */
function templateParserMessages(string $category): array
{
    return DB::table(SourceMessage::TABLE)->where('category', $category)->orderBy('message')->pluck('message')->all();
}

it('parses the templates', function () {
    $count = templateParserParse(['parse']);

    expect(templateParserMessages('site'))->toBe([
        'Parse category and params',
        'Parse default',
        'Parse html template',
        'Parse in a loop',
        'Parse params',
        'Parse translate filter',
        'Parse xml template',
    ])
        ->and(templateParserMessages('other'))->toBe(['Parse named', 'Parse positional'])
        // Only the new messages are counted
        ->and($count)->toBe(9)
        // Messages in variables can only be known when rendering; the broken template and the image are skipped
        ->and(DB::table(SourceMessage::TABLE)->whereIn('message', ['Parse set variable', 'Parse leaked variable', 'Parse broken', 'Parse binary'])->count())->toBe(0)
        // Unconfigured categories are ignored
        ->and(DB::table(SourceMessage::TABLE)->whereNotIn('category', ['site', 'other'])->count())->toBe(0)
        // Parsing again adds nothing
        ->and(Translate::getInstance()->template->parseTemplates())->toBe(0);
});

it('keeps the existing messages', function () {
    $id = addMessage('Parse default', ['fr-CA' => 'Déjà traduit']);

    expect(templateParserParse(['parse']))->toBe(8)
        ->and(translation($id, 'fr-CA'))->toBe('Déjà traduit');
});

it('skips the excluded messages', function () {
    // Like the missing translations added when the pages are visited, a part of the message is enough
    Translate::getInstance()->getSettings()->excludedMessages = [['message' => 'Parse pos'], ['message' => 'default']];

    expect(templateParserParse(['parse']))->toBe(7)
        ->and(templateParserMessages('other'))->toBe(['Parse named'])
        ->and(templateParserMessages('site'))->not->toContain('Parse default');
});

it('parses the template paths, with aliases, and skips the ones that aren’t folders', function () {
    Aliases::set('@translationsFixtures', __DIR__.'/fixtures');

    // The paths that aren't directories (e.g. an alias that isn't defined) are skipped, the other ones are still parsed
    templateParserParse(['@translationsFixtures/arguments', '', '@translationsUndefined/templates', __DIR__.'/fixtures/missing', 'embeds']);

    expect(templateParserMessages('site'))->toContain('Parse named params', 'Parse embed block');
});

it('parses the deprecated template paths of config/translations.php', function () {
    config()->set('translations.templatePaths', [__DIR__.'/fixtures/arguments']);
    Deprecator::spy();

    templateParserParse([]);

    expect(templateParserMessages('site'))->toContain('Parse named params');
    Deprecator::shouldHaveReceived('log')->withArgs(fn ($key) => $key === 'translations-admin.templatePaths');
});

it('reads the named arguments of the filter', function () {
    templateParserParse(['arguments']);

    expect(templateParserMessages('site'))->toBe(['Parse named language', 'Parse named params'])
        ->and(templateParserMessages('other'))->toBe(['Parse named arguments']);
});

it('parses the embedded templates', function () {
    // Twig keeps the templates of the embed tags apart from the other nodes of the template
    templateParserParse(['embeds']);

    expect(templateParserMessages('site'))->toBe(['Parse embed block'])
        ->and(templateParserMessages('other'))->toBe(['Parse nested embed']);
});

it('skips the messages whose category can’t be known', function () {
    templateParserParse(['categories']);

    // Variables are only known when rendering
    expect(templateParserMessages('site'))->toBe(['Parse null category', 'Parse params only'])
        ->and(templateParserMessages('other'))->toBe([]);
});

it('parses the t() calls of the Blade templates with a text message and category', function () {
    templateParserParse(['blade']);

    expect(templateParserMessages('site'))->toBe([
        'Blade double "quoted"',
        'Blade it\'s escaped',
        'Blade named category',
        'Blade named id',
    ])
        ->and(templateParserMessages('other'))->toBe(['Blade qualified', 'Blade unescaped'])
        // Without a category, `t()` uses `app`
        ->and(DB::table(SourceMessage::TABLE)->where('message', 'Blade without category')->exists())->toBeFalse();
});

it('only parses the given categories', function () {
    templateParserParse(['parse'], ['other', 'notconfigured']);

    expect(templateParserMessages('site'))->toBe([])
        ->and(templateParserMessages('other'))->toBe(['Parse named', 'Parse positional'])
        ->and(DB::table(SourceMessage::TABLE)->where('category', 'notconfigured')->exists())->toBeFalse();
});

it('only adds the messages of the categories the user can access with the utility', function () {
    Translate::getInstance()->getSettings()->templatePaths = [__DIR__.'/fixtures/parse'];
    $user = userWith([Translate::PARSE_TEMPLATES_PERMISSION, Translate::PHP_TRANSLATION_FILES_PERMISSION, ONLY_SOME_CATEGORIES, PermissionHelper::categoryPermission('other')]);

    $this->actingAs($user)->postJson(actionUrl('utilities/missing'))
        ->assertOk()
        ->assertJson(['message' => '2 translation(s) imported.']);

    expect(templateParserMessages('site'))->toBe([])
        ->and(templateParserMessages('other'))->toBe(['Parse named', 'Parse positional']);
});

it('needs the utilities permission to parse the templates', function () {
    Translate::getInstance()->getSettings()->templatePaths = [__DIR__.'/fixtures/parse'];

    $this->actingAs(userWith())->postJson(actionUrl('utilities/missing'))->assertForbidden();

    expect(DB::table(SourceMessage::TABLE)->count())->toBe(0);
});

it('only parses the chosen categories with the utility', function () {
    Translate::getInstance()->getSettings()->templatePaths = [__DIR__.'/fixtures/parse'];

    $this->actingAs(userWith([Translate::PARSE_TEMPLATES_PERMISSION, Translate::PHP_TRANSLATION_FILES_PERMISSION]))
        ->postJson(actionUrl('utilities/missing'), ['categories' => ['other']])
        ->assertOk()
        ->assertJson(['message' => '2 translation(s) imported.']);

    expect(templateParserMessages('site'))->toBe([])
        ->and(templateParserMessages('other'))->toBe(['Parse named', 'Parse positional']);
});

it('refuses to parse a category the user can’t access, or an invalid one', function (mixed $categories) {
    Translate::getInstance()->getSettings()->templatePaths = [__DIR__.'/fixtures/parse'];
    $user = userWith([Translate::PARSE_TEMPLATES_PERMISSION, Translate::PHP_TRANSLATION_FILES_PERMISSION, ONLY_SOME_CATEGORIES, PermissionHelper::categoryPermission('other')]);

    $this->actingAs($user)->postJson(actionUrl('utilities/missing'), ['categories' => $categories])->assertBadRequest();

    expect(DB::table(SourceMessage::TABLE)->count())->toBe(0);
})->with([
    'inaccessible' => [['site']],
    'unknown' => [['unknown']],
    'empty' => [[]],
    'not a list' => ['other'],
]);

it('parses the templates with the console command, for every category or the chosen ones', function () {
    Translate::getInstance()->getSettings()->templatePaths = [__DIR__.'/fixtures/parse'];

    $this->artisan('translations-admin:parse --category=other')
        ->expectsOutputToContain('2 translation(s) imported.')
        ->assertSuccessful();
    expect(templateParserMessages('site'))->toBe([]);

    $this->artisan('translations-admin:parse')->assertSuccessful();
    expect(templateParserMessages('site'))->not->toBe([])
        ->and(templateParserMessages('other'))->toBe(['Parse named', 'Parse positional']);
});

it('refuses an unknown category in the console command', function () {
    Translate::getInstance()->getSettings()->templatePaths = [__DIR__.'/fixtures/parse'];

    $this->artisan('translations-admin:parse --category=other --category=unknown')
        ->expectsOutputToContain('Unknown categories: unknown.')
        ->assertFailed();
    expect(DB::table(SourceMessage::TABLE)->count())->toBe(0);
});
