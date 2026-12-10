<?php

namespace mutation\translate\tests\unit;

use Craft;
use craft\db\Command;
use craft\elements\User;
use craft\mcp\attributes\RequiresPermission;
use craft\mcp\McpActor;
use craft\services\Mcp;
use Mcp\Exception\ToolCallException;
use mutation\translate\base\Controller;
use mutation\translate\helpers\LocaleHelper;
use mutation\translate\helpers\PermissionHelper;
use mutation\translate\mcp\TranslationsCapabilities;
use mutation\translate\Translate;
use ReflectionAttribute;
use ReflectionMethod;

/**
 * The translations tools of Craft's MCP server (Craft 5.12 and later), called as a user.
 */
class McpToolsTest extends TestCase
{
    protected function _before(): void
    {
        parent::_before();

        // Only registered with Craft's MCP server, which the plugin's minimum Craft version (5.6) doesn't have
        if (!class_exists(Mcp::class)) {
            $this->markTestSkipped('Craft’s MCP server needs Craft 5.12 or later.');
        }
    }

    public function testTheToolsAreRegisteredOnCraftsMcpServer(): void
    {
        $registry = Craft::$app->get('mcp')->getCapabilityRegistry();

        $this->assertContains(TranslationsCapabilities::class, $registry->types());
        $tools = array_map(fn($tool) => $tool->tool->name, $registry->definitions()->getTools());
        $this->assertEqualsCanonicalizing(['translations_overview', 'translations_search', 'translations_save'], array_values($tools));
    }

    public function testOverviewListsTheCategoriesWithTheirMessagesAndEmptyTranslations(): void
    {
        $this->plugin()->messages->addMessage('Home', 'site', ['fr-CA' => 'Accueil']);
        $this->plugin()->messages->addMessage('Contact', 'site', ['fr-CA' => ' ', 'en-US' => "\n"]);
        $this->plugin()->messages->addMessage('Hello', 'other');

        $overview = $this->tools($this->user([Translate::SAVE_TRANSLATIONS_PERMISSION], ['site', 'other'], ['fr-CA']))->overview();

        $this->assertSame([
            ['category' => 'site', 'messages' => 2, 'empty' => ['en-US' => 2, 'fr-CA' => 1]],
            ['category' => 'other', 'messages' => 1, 'empty' => ['en-US' => 1, 'fr-CA' => 1]],
        ], $overview['categories']);
        $this->assertSame(['en-US' => false, 'fr-CA' => true], array_column($overview['languages'], 'canSave', 'id'));
    }

    public function testOverviewOnlyListsTheCategoriesTheUserCanAccess(): void
    {
        $overview = $this->tools($this->user([], ['other']))->overview();

        $this->assertSame(['other'], array_column($overview['categories'], 'category'));
        $this->assertSame([false], array_values(array_unique(array_column($overview['languages'], 'canSave'))), 'Without "Save translations"');
    }

    public function testSearchByTextOrEmptyTranslations(): void
    {
        $this->plugin()->messages->addMessage('Home', 'site', ['fr-CA' => '']);
        $this->plugin()->messages->addMessage('Contact', 'site', ['fr-CA' => 'Nous JOINDRE']);
        $this->plugin()->messages->addMessage('About', 'site', ['fr-CA' => 'À propos']);
        $home = $this->sourceMessageIds('Home')[0];
        $contact = $this->sourceMessageIds('Contact')[0];
        $tools = $this->tools($this->user());

        $this->assertSame([
            'total' => 1,
            'offset' => 0,
            'messages' => [['id' => $contact, 'message' => 'Contact', 'translations' => ['en-US' => null, 'fr-CA' => 'Nous JOINDRE']]],
        ], $tools->search('site', 'joindre'));
        $this->assertSame([$home], array_column($tools->search('site', null, 'fr-CA')['messages'], 'id'));
        $paged = $tools->search('site', null, null, 1, 1);
        $this->assertSame(3, $paged['total']);
        $this->assertCount(1, $paged['messages']);
    }

    public function testSearchRefusesTheCategoriesTheUserCantAccessAndTheUnknownLanguages(): void
    {
        $tools = $this->tools($this->user([], ['site']));

        foreach ([['other', null], ['unknown', null], ['site', 'de']] as [$category, $emptyIn]) {
            try {
                $tools->search($category, null, $emptyIn);
                $this->fail("Searched $category / $emptyIn");
            } catch (ToolCallException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testSaveOnlyFillsTheEmptyTranslationsUnlessTheyreReplaced(): void
    {
        $this->plugin()->messages->addMessage('Home', 'site', ['fr-CA' => '']);
        $this->plugin()->messages->addMessage('Contact', 'site', ['fr-CA' => 'Nous joindre']);
        $home = $this->sourceMessageIds('Home')[0];
        $contact = $this->sourceMessageIds('Contact')[0];
        $tools = $this->tools($this->user([Translate::SAVE_TRANSLATIONS_PERMISSION]));

        $result = $tools->save('site', 'fr-CA', [
            ['id' => $home, 'translation' => 'Accueil'],
            ['message' => 'Contact', 'translation' => 'Contactez-nous'],
            ['message' => 'Unknown', 'translation' => 'Inconnu'],
            ['id' => $home, 'translation' => 'Maison'],
        ]);

        $this->assertSame(1, $result['saved']);
        $this->assertSame([
            'Already translated (set overwrite to replace it).',
            'Not a message of the [site] category.',
            'The message is given more than once: only its first translation is saved.',
        ], array_column($result['skipped'], 'reason'));
        $this->assertSame('Accueil', $this->storedTranslation('Home', 'fr-CA'));
        $this->assertSame('Nous joindre', $this->storedTranslation('Contact', 'fr-CA'));

        $replaced = $tools->save('site', 'fr-CA', [['id' => $contact, 'translation' => 'Contactez-nous']], true);

        $this->assertSame(1, $replaced['saved']);
        $this->assertSame('Contactez-nous', $this->storedTranslation('Contact', 'fr-CA'));
    }

    public function testSaveDoesntReplaceATranslationSavedMeanwhile(): void
    {
        $this->plugin()->messages->addMessage('Home', 'site');
        $id = $this->sourceMessageIds('Home')[0];
        $tools = $this->tools($this->user([Translate::SAVE_TRANSLATIONS_PERMISSION]));
        // Saved right before the save of the tool (e.g. in the control panel)
        $savedMeanwhile = false;
        McpTestCommand::$beforeQuery = function(string $sql) use ($id, &$savedMeanwhile) {
            if (!$savedMeanwhile && str_contains(strtolower($sql), 'for update')) {
                $savedMeanwhile = true;
                $this->insertFromOtherRequestTranslation($id, 'fr-CA', 'Accueil (humain)');
            }
        };
        $db = Craft::$app->getDb();
        $commandClass = $db->commandClass;
        $db->commandClass = McpTestCommand::class;
        try {
            $result = $tools->save('site', 'fr-CA', [['id' => $id, 'translation' => 'Accueil'], ['message' => 'Home', 'translation' => '']]);
        } finally {
            $db->commandClass = $commandClass;
            McpTestCommand::$beforeQuery = null;
        }

        $this->assertTrue($savedMeanwhile);
        $this->assertSame(0, $result['saved']);
        $this->assertContains('Already translated (set overwrite to replace it).', array_column($result['skipped'], 'reason'));
        $this->assertSame('Accueil (humain)', $this->storedTranslation('Home', 'fr-CA'));
    }

    public function testSaveDoesntSaveAMessageOfAnotherCategory(): void
    {
        $this->plugin()->messages->addMessage('Hello', 'other');

        $result = $this->tools($this->user([Translate::SAVE_TRANSLATIONS_PERMISSION]))->save('site', 'fr-CA', [['id' => $this->sourceMessageIds('Hello', 'other')[0], 'translation' => 'Bonjour']]);

        $this->assertSame(0, $result['saved']);
        $this->assertNull($this->storedTranslation('Hello', 'fr-CA', 'other'));
    }

    public function testSaveOnlySavesTheLanguagesAndCategoriesOfTheUser(): void
    {
        $this->plugin()->messages->addMessage('Home', 'site');
        $this->plugin()->messages->addMessage('Hello', 'other');
        $tools = $this->tools($this->user([Translate::SAVE_TRANSLATIONS_PERMISSION], ['site'], ['fr-CA']));

        $this->assertSame(1, $tools->save('site', 'fr-CA', [['message' => 'Home', 'translation' => 'Accueil']])['saved']);
        foreach ([['site', 'en-US', 'Home'], ['other', 'fr-CA', 'Hello']] as [$category, $language, $message]) {
            try {
                $tools->save($category, $language, [['message' => $message, 'translation' => 'Refused']]);
                $this->fail("Saved $category / $language");
            } catch (ToolCallException) {
                $this->assertNotSame('Refused', $this->storedTranslation($message, $language, $category));
            }
        }
    }

    public function testSaveNeedsTheHtmlPermissionForNewHtml(): void
    {
        $this->plugin()->messages->addMessage('<b>Home</b>', 'site');
        $this->plugin()->messages->addMessage('<i>Contact</i>', 'site', ['fr-CA' => '<i>Nous joindre</i>']);
        $tools = $this->tools($this->user([Translate::SAVE_TRANSLATIONS_PERMISSION]));

        $result = $tools->save('site', 'fr-CA', [
            ['message' => '<b>Home</b>', 'translation' => '<b>Accueil</b>'],
            // The HTML that's already saved can be sent again
            ['message' => '<i>Contact</i>', 'translation' => '<i>Nous joindre</i>'],
        ], true);

        $this->assertSame(1, $result['saved']);
        $this->assertSame('You aren’t allowed to save HTML in the translations.', $result['skipped'][0]['reason']);
        $this->assertNull($this->storedTranslation('<b>Home</b>', 'fr-CA'));

        $withHtml = $this->tools($this->user([Translate::SAVE_TRANSLATIONS_PERMISSION, Translate::SAVE_HTML_TRANSLATIONS_PERMISSION]));
        $this->assertSame(1, $withHtml->save('site', 'fr-CA', [['message' => '<b>Home</b>', 'translation' => '<b>Accueil</b>']])['saved']);
        $this->assertSame('<b>Accueil</b>', $this->storedTranslation('<b>Home</b>', 'fr-CA'));
    }

    public function testSaveSkipsTheTranslationsTooLongForTheDatabase(): void
    {
        if (!$this->isMysql()) {
            $this->markTestSkipped('PostgreSQL texts have no limit.');
        }
        $this->plugin()->messages->addMessage('Home', 'site');

        $result = $this->tools($this->user([Translate::SAVE_TRANSLATIONS_PERMISSION]))->save('site', 'fr-CA', [['message' => 'Home', 'translation' => str_repeat('a', 65536)]], true);

        $this->assertSame(0, $result['saved']);
        $this->assertSame('Too long for the database.', $result['skipped'][0]['reason']);
    }

    public function testTheToolsRequireThePluginAccessAndSaveTranslationsToSave(): void
    {
        $permissions = fn(string $method) => array_map(
            fn(ReflectionAttribute $attribute) => $attribute->newInstance()->permission,
            (new ReflectionMethod(TranslationsCapabilities::class, $method))->getAttributes(RequiresPermission::class),
        );

        $this->assertSame(['accessCp', Controller::ACCESS_PLUGIN_PERMISSION], $permissions('overview'));
        $this->assertSame(['accessCp', Controller::ACCESS_PLUGIN_PERMISSION], $permissions('search'));
        $this->assertSame(['accessCp', Controller::ACCESS_PLUGIN_PERMISSION, Translate::SAVE_TRANSLATIONS_PERMISSION], $permissions('save'));
    }

    /**
     * The tools, as a user
     */
    private function tools(User $user): TranslationsCapabilities
    {
        Craft::$app->getUser()->setIdentity($user);

        return new TranslationsCapabilities(new McpActor());
    }

    /**
     * A user with the plugin access, permissions, and the categories and languages (all of them by default)
     *
     * @param string[]|null $categories
     * @param string[]|null $languages
     */
    private function user(array $permissions = [], ?array $categories = null, ?array $languages = null): User
    {
        $permissions = ['accessCp', Controller::ACCESS_PLUGIN_PERMISSION, ...$permissions];
        foreach ($categories ?? $this->plugin()->settings->getCategories() as $category) {
            $permissions[] = PermissionHelper::categoryPermission($category);
        }
        foreach ($languages ?? LocaleHelper::getSiteLocaleIds() as $language) {
            $permissions[] = PermissionHelper::languagePermission($language);
        }
        $permissions = array_values(array_unique(array_map('strtolower', $permissions)));
        sort($permissions);
        // The permissions of the current settings: Craft keeps the registered ones
        Craft::$app->set('userPermissions', \craft\services\UserPermissions::class);

        $username = 'mcp-' . md5(implode(',', $permissions));
        $user = User::find()->username($username)->status(null)->one();
        if (!$user) {
            $user = new User(['username' => $username, 'email' => "{$username}@example.com"]);
            $this->assertTrue(Craft::$app->getElements()->saveElement($user, false));
            Craft::$app->getUserPermissions()->saveUserPermissions($user->id, $permissions);
        }

        return $user;
    }

    /**
     * Saves a translation from another database connection, like another request.
     */
    private function insertFromOtherRequestTranslation(int $id, string $language, string $translation): void
    {
        $db = Craft::$app->getDb();
        $otherRequest = new \yii\db\Connection([
            'dsn' => $db->dsn,
            'username' => $db->username,
            'password' => $db->password,
            'tablePrefix' => $db->tablePrefix,
            'charset' => $db->charset,
        ]);
        try {
            $updated = $otherRequest->createCommand()
                ->update('{{%message}}', ['translation' => $translation], ['id' => $id, 'language' => $language])
                ->execute();
            if ($updated > 0) {
                return;
            }
            $otherRequest->createCommand()->insert('{{%message}}', [
                'id' => $id,
                'language' => $language,
                'translation' => $translation,
                'dateCreated' => '2020-01-01 00:00:00',
                'dateUpdated' => '2020-01-01 00:00:00',
                'uid' => \craft\helpers\StringHelper::UUID(),
            ])->execute();
        } finally {
            $otherRequest->close();
        }
    }
}

/**
 * Runs a callback before its queries, to change the database meanwhile.
 */
class McpTestCommand extends Command
{
    /** @var callable|null */
    public static $beforeQuery = null;

    protected function queryInternal($method, $fetchMode = null)
    {
        if (self::$beforeQuery !== null) {
            (self::$beforeQuery)($this->getRawSql());
        }

        return parent::queryInternal($method, $fetchMode);
    }
}
