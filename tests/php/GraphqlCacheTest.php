<?php

use CraftCms\Cms\Element\ElementCaches;
use CraftCms\Cms\Gql\Data\GqlSchema;
use CraftCms\Cms\Gql\Gql;
use CraftCms\Cms\Support\Facades\Template;
use CraftCms\Cms\Support\Str;
use CraftCms\DependencyAwareCache\Dependency\TagDependency;
use Illuminate\Support\Facades\DB;
use mutation\translate\gql\StaticMessagesQuery;
use mutation\translate\models\Message;
use mutation\translate\models\Settings;
use mutation\translate\Translate;

/**
 * The cached GraphQL results cleared when the translations change (the `gqlCacheInvalidation` setting).
 */

/**
 * A schema with the "Query for static messages" component, active
 */
function gqlCacheSchema(): GqlSchema
{
    $schema = new GqlSchema(['name' => 'Static messages', 'uid' => (string) Str::uuid(), 'scope' => [StaticMessagesQuery::SCHEMA_COMPONENT.':read']]);
    app(Gql::class)->setActiveSchema($schema);

    return $schema;
}

/**
 * Caches a result with a `staticMessages` query, tagged like Craft does with the tags collected during the query, and a
 * result without one
 */
function gqlCacheResults(): void
{
    $gql = app(Gql::class);
    $gql->setCachedResult('translations', ['data' => 'translations'], new TagDependency([StaticMessagesQuery::CACHE_TAG]));
    $gql->setCachedResult('entries', ['data' => 'entries']);

    // The cache works
    expect($gql->getCachedResult('translations'))->not->toBeNull()
        ->and($gql->getCachedResult('entries'))->not->toBeNull();
}

function gqlCacheSettings(): Settings
{
    return Translate::getInstance()->getSettings();
}

it('tags the results of the staticMessages queries', function () {
    gqlCacheSchema();
    $caches = app(ElementCaches::class);

    $caches->startCollectingCacheInfo();
    StaticMessagesQuery::resolve(null, []);
    [$dependency] = $caches->stopCollectingCacheInfo();

    expect($dependency)->toBeInstanceOf(TagDependency::class)
        ->and($dependency->tags)->toContain(StaticMessagesQuery::CACHE_TAG);
});

it('clears every result by default', function () {
    expect(new Settings()->gqlCacheInvalidation)->toBe(Settings::GQL_CACHE_INVALIDATION_ALL);

    gqlCacheResults();
    Translate::getInstance()->messages->addMessage('Cache all', 'site');

    expect(app(Gql::class)->getCachedResult('translations'))->toBeNull()
        // Like the previous versions
        ->and(app(Gql::class)->getCachedResult('entries'))->toBeNull();
});

it('can only clear the results of the staticMessages queries', function () {
    gqlCacheSettings()->gqlCacheInvalidation = Settings::GQL_CACHE_INVALIDATION_STATIC_MESSAGES;
    $messages = Translate::getInstance()->messages;
    $id = fn () => Translate::getInstance()->sourceMessage->getSourceMessageId('site', 'Cache tag');

    // Every change of the translations clears them
    $changes = [
        'add' => fn () => $messages->addMessage('Cache tag', 'site'),
        'save' => fn () => $messages->saveTranslations(['fr-CA' => [$id() => 'Étiquette']]),
        'import' => fn () => $messages->importMessages('site', [['message' => 'Cache tag', 'languages' => ['fr-CA' => 'Importé']]]),
        'delete' => fn () => $messages->deleteMessages([$id()]),
    ];
    foreach ($changes as $change => $callback) {
        gqlCacheResults();
        $callback();

        expect(app(Gql::class)->getCachedResult('translations'))->toBeNull($change)
            // The other results stay cached
            ->and(app(Gql::class)->getCachedResult('entries'))->toBe(['data' => 'entries'], $change);
    }
});

it('only clears the results of the staticMessages queries when missing translations are added', function () {
    $settings = gqlCacheSettings();
    expect($settings->gqlCacheInvalidation)->toBe(Settings::GQL_CACHE_INVALIDATION_ALL);
    $settings->addMissingTranslations = true;
    $settings->addMissingSiteRequestOnly = false;
    $settings->categories = ['site'];
    $settings->templatePaths = [__DIR__.'/fixtures/parse'];

    // Added without a translation: it translates to the message like before, only the `staticMessages` results change
    $changes = [
        'visit' => fn () => Template::renderTwigString("{{ 'Cache missing'|t('site', {}, 'fr-CA') }}"),
        'parse templates' => fn () => Translate::getInstance()->template->parseTemplates(),
    ];
    foreach ($changes as $change => $callback) {
        gqlCacheResults();
        $callback();

        expect(app(Gql::class)->getCachedResult('translations'))->toBeNull($change)
            ->and(app(Gql::class)->getCachedResult('entries'))->toBe(['data' => 'entries'], $change);
    }
    expect(Translate::getInstance()->sourceMessage->getSourceMessageId('site', 'Cache missing'))->not->toBeNull();
});

it('doesn’t clear the results when the missing translation is already in the database', function () {
    $settings = gqlCacheSettings();
    $settings->addMissingTranslations = true;
    $settings->addMissingSiteRequestOnly = false;
    // Not the names Craft translates while rendering (e.g. the site name)
    $settings->addMissingFromTemplatesOnly = true;
    addMessage('Cache known', ['fr' => 'Connu']);

    gqlCacheResults();
    Template::renderTwigString("{{ 'Cache known'|t('site', {}, 'fr-CA') }}");

    expect(app(Gql::class)->getCachedResult('translations'))->toBe(['data' => 'translations']);
});

it('caches the queries with Craft, and clears them when the translations are saved', function () {
    gqlCacheSettings()->gqlCacheInvalidation = Settings::GQL_CACHE_INVALIDATION_STATIC_MESSAGES;
    $id = addMessage('Cached', ['fr-CA' => 'Un']);
    $gql = app(Gql::class);
    $schema = gqlCacheSchema();
    $query = fn () => $gql->executeQuery($schema, '{ cachedMessages: staticMessages(language: ["fr-CA"], category: ["site"]) { key message } }')['data']['cachedMessages'][0]['message'] ?? null;

    expect($query())->toBe('Un');

    // Changed without the plugin: the cached result is still returned
    DB::table(Message::TABLE)->where(['id' => $id, 'language' => 'fr-CA'])->update(['translation' => 'Deux']);
    expect($query())->toBe('Un');

    // Saved with the plugin: the tagged result is cleared
    Translate::getInstance()->messages->saveTranslations(['fr-CA' => [$id => 'Trois']]);
    expect($query())->toBe('Trois');
});

it('only accepts the known values of the setting', function () {
    $settings = new Settings(['gqlCacheInvalidation' => 'none']);

    expect($settings->validate(['gqlCacheInvalidation']))->toBeFalse();

    $settings->gqlCacheInvalidation = Settings::GQL_CACHE_INVALIDATION_STATIC_MESSAGES;
    expect($settings->validate(['gqlCacheInvalidation']))->toBeTrue();
});
