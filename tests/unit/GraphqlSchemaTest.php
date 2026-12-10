<?php

namespace mutation\translate\tests\unit;

use Craft;
use craft\elements\User;
use craft\models\GqlSchema;
use mutation\translate\helpers\PermissionHelper;

/**
 * The `staticMessages` query is only for the GraphQL schemas with its option.
 */
class GraphqlSchemaTest extends TestCase
{
    private const QUERY = '{ staticMessages(language: ["fr-CA"], category: ["site", "other", "unknown"]) { key message category } }';

    protected function _before(): void
    {
        parent::_before();
        $this->plugin()->messages->addMessage('Hello', 'site', ['fr-CA' => 'Bonjour']);
        $this->plugin()->messages->addMessage('Other', 'other', ['fr-CA' => 'Autre']);
    }

    public function testTheSchemasWithoutTheOptionCantQueryTheTranslations(): void
    {
        $schema = new GqlSchema(['name' => 'Public', 'scope' => ['sites.*:read']]);
        $result = $this->query($schema, '{ staticMessages { key } }');

        $this->assertArrayNotHasKey('staticMessages', $result['data'] ?? []);
        $this->assertFalse(Craft::$app->getGql()->getSchemaDef($schema, true)->getQueryType()->hasField('staticMessages'));
    }

    public function testTheSchemasWithTheOptionQueryTheTranslationsOfTheSettings(): void
    {
        $result = $this->query(new GqlSchema(['name' => 'Translations', 'scope' => ['translationsAdmin.staticMessages:read']]));

        $this->assertSame([
            ['key' => 'Hello', 'message' => 'Bonjour', 'category' => 'site'],
            ['key' => 'Other', 'message' => 'Autre', 'category' => 'other'],
        ], $this->sorted($result['data']['staticMessages']));
    }

    public function testTheArgumentsIgnoreCase(): void
    {
        $result = $this->query($this->staticMessagesSchema(), '{ staticMessages(language: "FR-ca", category: "SITE") { key message } }');

        $this->assertSame([['key' => 'Hello', 'message' => 'Bonjour']], $result['data']['staticMessages']);
    }

    public function testTheSchemaOfAUserOnlyHasTheirCategories(): void
    {
        if (!method_exists(Craft::$app->getGql(), 'getSchemaForUser')) {
            $this->markTestSkipped('The schemas of users are in Craft 5.12 and later');
        }
        $user = $this->user('gql-user', ['accesscp', 'accessplugin-translations-admin', PermissionHelper::categoryPermission('site')]);

        $schema = Craft::$app->getGql()->getSchemaForUser($user);
        $this->assertContains('translationsAdmin.staticMessages:read', $schema->scope);
        $result = $this->query($schema);
        $this->assertSame([['key' => 'Hello', 'message' => 'Bonjour', 'category' => 'site']], $result['data']['staticMessages']);

        // Not without the plugin
        $other = $this->user('gql-other', ['accesscp']);
        $this->assertNotContains('translationsAdmin.staticMessages:read', Craft::$app->getGql()->getSchemaForUser($other)->scope);
    }

    private function user(string $username, array $permissions): User
    {
        $user = new User(['username' => $username, 'email' => "{$username}@example.com"]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($user, false));
        // The permissions of the current settings
        Craft::$app->set('userPermissions', \craft\services\UserPermissions::class);
        Craft::$app->getUserPermissions()->saveUserPermissions($user->id, $permissions);

        return $user;
    }

    private function query(GqlSchema $schema, string $query = self::QUERY): array
    {
        $gql = Craft::$app->getGql();
        $gql->flushCaches();
        $gql->invalidateCaches();

        return $gql->executeQuery($schema, $query);
    }

    private function sorted(array $rows): array
    {
        usort($rows, fn($a, $b) => strcmp($a['key'], $b['key']));

        return $rows;
    }
}
