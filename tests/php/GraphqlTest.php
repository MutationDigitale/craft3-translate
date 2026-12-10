<?php

use CraftCms\Cms\Gql\Data\GqlSchema;
use CraftCms\Cms\Gql\Gql;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use mutation\translate\gql\StaticMessagesQuery;
use mutation\translate\helpers\PermissionHelper;
use mutation\translate\Translate;

beforeEach(function () {
    addMessage('Home', ['fr' => 'Accueil']);
    addMessage('Hello', ['fr' => 'Bonjour'], 'emails');
});

/**
 * The categories of the `staticMessages` query with the schema of a user, or null when it can't query them
 *
 * @return string[]|null
 */
function queriedCategories(array $permissions): ?array
{
    $user = User::find()->id(userWith($permissions)->id)->one();
    $gql = app(Gql::class);
    $schema = $gql->getSchemaForUser($user);
    $gql->setActiveSchema($schema);

    $result = $gql->executeQuery($schema, '{ staticMessages(language: ["fr"], category: ["site", "emails"]) { category } }');

    return isset($result['data']['staticMessages']) ? array_values(array_unique(array_column($result['data']['staticMessages'], 'category'))) : null;
}

it('returns the categories of a user schema', function () {
    expect(queriedCategories([]))->toEqualCanonicalizing(['site', 'emails']);
});

it('only returns the categories the user can access', function () {
    expect(queriedCategories([ONLY_SOME_CATEGORIES, PermissionHelper::categoryPermission('site')]))->toBe(['site']);
});

/**
 * Runs a GraphQL query with a schema of these components (not a user's)
 *
 * @param  string[]  $scope
 */
function gqlQueryWithScope(array $scope, string $query): array
{
    $gql = app(Gql::class);
    $schema = new GqlSchema(['name' => 'Test', 'uid' => (string) Str::uuid(), 'scope' => $scope]);
    $gql->setActiveSchema($schema);

    return $gql->executeQuery($schema, $query);
}

it('registers the “Query for static messages” schema component', function () {
    $components = app(Gql::class)->getAllSchemaComponents()['queries'][Translate::getInstance()->name];

    expect($components)->toHaveKey(StaticMessagesQuery::SCHEMA_COMPONENT.':read')
        ->and($components[StaticMessagesQuery::SCHEMA_COMPONENT.':read']['label'])->toBe('Query for static messages');
});

it('only has the staticMessages query in the schemas with the “Query for static messages” component', function () {
    $without = gqlQueryWithScope([], '{ withoutComponent: staticMessages { key } }');
    $with = gqlQueryWithScope([StaticMessagesQuery::SCHEMA_COMPONENT.':read'], '{ withComponent: staticMessages(language: ["fr"], category: ["site", "emails"]) { key message category } }');

    expect($without['data'] ?? [])->not->toHaveKey('withoutComponent')
        // Not a user's schema: every category
        ->and($with['data']['withComponent'])->toEqualCanonicalizing([
            ['key' => 'Home', 'message' => 'Accueil', 'category' => 'site'],
            ['key' => 'Hello', 'message' => 'Bonjour', 'category' => 'emails'],
        ]);
});

it('queries the current language and the site category by default', function () {
    addMessage('Contact', ['en-US' => 'Contact us', 'fr' => 'Nous joindre']);
    app()->setLocale('fr');

    $result = gqlQueryWithScope([StaticMessagesQuery::SCHEMA_COMPONENT.':read'], '{ defaultArguments: staticMessages { key message language category } }');

    expect(collect($result['data']['defaultArguments'])->pluck('category')->unique()->all())->toBe(['site'])
        ->and(collect($result['data']['defaultArguments'])->pluck('language')->unique()->all())->toBe(['fr'])
        ->and(collect($result['data']['defaultArguments'])->firstWhere('key', 'Contact')['message'])->toBe('Nous joindre');
});

it('doesn’t give the staticMessages query to the users without access to the plugin', function () {
    $user = User::find()->id(UserModel::factory()->withPermissions(['accessCp'])->create()->id)->one();
    $gql = app(Gql::class);
    $schema = $gql->getSchemaForUser($user);

    expect($schema->has(StaticMessagesQuery::SCHEMA_COMPONENT.':read'))->toBeFalse();
});

it('doesn’t give the staticMessages query to the users who can’t access the control panel', function () {
    $user = User::find()->id(UserModel::factory()->withPermissions([Translate::ACCESS_PLUGIN_PERMISSION])->create()->id)->one();

    expect(app(Gql::class)->getSchemaForUser($user)->has(StaticMessagesQuery::SCHEMA_COMPONENT.':read'))->toBeFalse();
});

it('ignores the categories and languages that aren’t translated', function () {
    $result = gqlQueryWithScope(
        [StaticMessagesQuery::SCHEMA_COMPONENT.':read'],
        '{ unknown: staticMessages(language: ["fr", "xx"], category: ["site", "unknown"]) { key } onlyUnknown: staticMessages(language: ["xx"], category: ["site"]) { key } }',
    );

    expect(array_column($result['data']['unknown'], 'key'))->toBe(['Home'])
        ->and($result['data']['onlyUnknown'])->toBe([]);
});

it('ignores the case of the categories and languages', function () {
    $result = gqlQueryWithScope([StaticMessagesQuery::SCHEMA_COMPONENT.':read'], '{ staticMessages(language: "FR", category: "SITE") { key } }');

    expect(array_column($result['data']['staticMessages'], 'key'))->toBe(['Home']);
});
