<?php

namespace mutation\translate\tests\unit;

use Craft;
use craft\elements\User;
use craft\events\RegisterUrlRulesEvent;
use craft\helpers\FileHelper;
use craft\helpers\ProjectConfig as ProjectConfigHelper;
use craft\web\TemplateResponseBehavior;
use craft\web\UrlManager;
use craft\web\View;
use mutation\translate\base\Controller;
use mutation\translate\helpers\LocaleHelper;
use mutation\translate\helpers\PermissionHelper;
use mutation\translate\models\Settings;
use mutation\translate\tests\_support\ImportControllerWithFile;
use mutation\translate\Translate;
use yii\base\Event;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Request;
use yii\web\Response;

/**
 * Permissions and parameters of the control panel actions.
 */
class ControllersTest extends TestCase
{
    public function testGetTranslationsRequiresThePluginAccess(): void
    {
        $this->plugin()->messages->addMessage('Hello', 'site', ['fr-CA' => 'Bonjour']);

        $this->loginAs([Controller::ACCESS_PLUGIN_PERMISSION]);
        $data = $this->runAction('translations-admin/messages/get-translations', ['category' => 'site'], 'GET')->data;
        $this->assertSame(['en-US', 'fr-CA'], array_column($data['languages'], 'id'));
        $this->assertSame('Bonjour', $data['sourceMessages'][0]['languages']['fr-CA']);

        $this->loginAs([]);
        $this->expectException(ForbiddenHttpException::class);
        $this->runAction('translations-admin/messages/get-translations', ['category' => 'site'], 'GET');
    }

    public function testCategoriesAreValidated(): void
    {
        $this->loginAs([Controller::ACCESS_PLUGIN_PERMISSION, Translate::ADD_TRANSLATIONS_PERMISSION, Translate::EXPORT_TRANSLATIONS_PERMISSION, Translate::IMPORT_TRANSLATIONS_PERMISSION]);

        foreach ([
            ['translations-admin/messages/get-translations', ['category' => 'notconfigured'], 'GET'],
            ['translations-admin/messages/add', ['category' => 'notconfigured', 'message' => 'x'], 'POST'],
            ['translations-admin/messages/add-multiple', ['category' => 'notconfigured', 'sourceMessages' => [['message' => 'x']]], 'POST'],
            ['translations-admin/export/export', ['category' => 'notconfigured'], 'POST'],
            ['translations-admin/import/import', ['category' => 'notconfigured'], 'POST'],
        ] as [$route, $params, $method]) {
            try {
                $this->runAction($route, $params, $method);
                $this->fail("$route accepted an unknown category");
            } catch (BadRequestHttpException) {
            }
        }
        $this->assertSame(0, $this->countSourceMessages());
    }

    public function testAdd(): void
    {
        $this->loginAs([Controller::ACCESS_PLUGIN_PERMISSION, Translate::ADD_TRANSLATIONS_PERMISSION]);

        $data = $this->runAction('translations-admin/messages/add', ['category' => 'site', 'message' => 'Added'])->data;
        $this->assertTrue($data['success']);
        $this->assertSame(['en-US' => '', 'fr-CA' => ''], $data['sourceMessage']['languages']);

        $this->assertSame(
            ['success' => false, 'error' => 'This message already exists in the category.'],
            $this->runAction('translations-admin/messages/add', ['category' => 'site', 'message' => 'Added'])->data
        );

        $data = $this->runAction('translations-admin/messages/add-multiple', ['category' => 'other', 'sourceMessages' => [
            ['message' => 'Pasted', 'languages' => ['fr-CA' => 'Collé']],
            ['languages' => ['fr-CA' => 'No message']],
            ['message' => 'Zero', 'languages' => ['fr-CA' => '0']],
        ]])->data;
        $this->assertTrue($data['success']);
        $this->assertSame(['en-US' => '', 'fr-CA' => 'Collé'], $data['sourceMessages'][0]['languages']);
        $this->assertCount(2, $data['sourceMessages']);
        $this->assertSame('0', $this->storedTranslation('Zero', 'fr-CA', 'other'), '"0" is a translation, not an empty value');

        $this->loginAs([Controller::ACCESS_PLUGIN_PERMISSION]);
        $this->expectException(ForbiddenHttpException::class);
        $this->runAction('translations-admin/messages/add', ['category' => 'site', 'message' => 'Not allowed']);
    }

    public function testAddRejectsInvalidValues(): void
    {
        $this->loginAs([Controller::ACCESS_PLUGIN_PERMISSION, Translate::ADD_TRANSLATIONS_PERMISSION]);

        foreach ([
            ['translations-admin/messages/add', ['category' => 'site', 'message' => ['x']]],
            ['translations-admin/messages/add-multiple', ['category' => 'site', 'sourceMessages' => 'x']],
        ] as [$route, $params]) {
            try {
                $this->runAction($route, $params);
                $this->fail("$route accepted an invalid value");
            } catch (BadRequestHttpException) {
            }
        }

        $data = $this->runAction('translations-admin/messages/add-multiple', ['category' => 'site', 'sourceMessages' => [
            'x',
            ['message' => ['x']],
            ['message' => 'Valid', 'languages' => ['fr-CA' => ['x'], 'en-US' => '  ']],
        ]])->data;
        $this->assertCount(1, $data['sourceMessages']);
        $this->assertNull($this->storedTranslation('Valid', 'fr-CA'));
        $this->assertNull($this->storedTranslation('Valid', 'en-US'), 'Blank translations are stored as empty');
    }

    public function testSaveOnlyChangesMessagesOfTheConfiguredCategories(): void
    {
        $allowed = $this->plugin()->messages->addMessage('Allowed', 'site')->id;
        $legacy = $this->insertRaw('legacy', 'Legacy category', ['fr-CA' => 'Ancienne catégorie']);

        $this->loginAs([Controller::ACCESS_PLUGIN_PERMISSION, Translate::SAVE_TRANSLATIONS_PERMISSION]);
        $this->assertSame(['success' => true, 'messages' => [], 'conflicts' => [], 'deleted' => []], $this->runAction('translations-admin/messages/save', ['translations' => ['fr-CA' => [$allowed => 'Permis']]])->data);
        $this->assertSame('Permis', $this->storedTranslation('Allowed', 'fr-CA'));

        $data = $this->runAction('translations-admin/messages/save', ['translations' => ['fr-CA' => [$allowed => 'Encore', $legacy => 'Modifié']]])->data;
        $this->assertSame(['success' => false, 'messages' => [], 'conflicts' => [], 'deleted' => []], $data);
        $this->assertSame('Encore', $this->storedTranslation('Allowed', 'fr-CA'));
        $this->assertSame('Ancienne catégorie', $this->storedTranslation('Legacy category', 'fr-CA', 'legacy'));

        // A message deleted in the meantime (e.g. by another user) is ignored, so it doesn't make every following save fail.
        // It's returned, so the page tells its changes weren't saved
        $this->assertSame(
            ['success' => true, 'messages' => [], 'conflicts' => [], 'deleted' => [999999]],
            $this->runAction('translations-admin/messages/save', ['translations' => ['fr-CA' => [$allowed => 'Toujours', 999999 => 'Supprimé'], 'en-US' => [999999 => 'Deleted']]])->data
        );
        $this->assertSame('Toujours', $this->storedTranslation('Allowed', 'fr-CA'));

        $this->loginAs([Translate::SAVE_TRANSLATIONS_PERMISSION]);
        $this->expectException(ForbiddenHttpException::class);
        $this->runAction('translations-admin/messages/save', ['translations' => ['fr-CA' => [$allowed => 'Sans accès']]]);
    }

    public function testSaveReturnsTheTranslationsChangedBySomeoneElseAsConflicts(): void
    {
        $id = $this->plugin()->messages->addMessage('Home', 'site')->id;
        $this->plugin()->messages->saveTranslations(['fr-CA' => [$id => 'Accueil'], 'en-US' => [$id => 'Home']]);
        // Changed since the page was loaded
        $this->plugin()->messages->saveTranslations(['fr-CA' => [$id => 'Page d’accueil']]);
        $this->loginAs([Controller::ACCESS_PLUGIN_PERMISSION, Translate::SAVE_TRANSLATIONS_PERMISSION]);

        $data = $this->runAction('translations-admin/messages/save', [
            'translations' => ['fr-CA' => [$id => 'Maison'], 'en-US' => [$id => 'House']],
            'originals' => ['fr-CA' => [$id => 'Accueil'], 'en-US' => [$id => 'Home']],
        ])->data;
        $this->assertTrue($data['success']);
        $this->assertSame([['id' => $id, 'language' => 'fr-CA', 'translation' => 'Page d’accueil']], $data['conflicts']);
        $this->assertSame('Page d’accueil', $this->storedTranslation('Home', 'fr-CA'));
        $this->assertSame('House', $this->storedTranslation('Home', 'en-US'), 'The other translations are saved');

        $data = $this->runAction('translations-admin/messages/save', [
            'translations' => ['fr-CA' => [$id => 'Maison']],
            'originals' => ['fr-CA' => [$id => 'Accueil']],
            'overwrite' => true,
        ])->data;
        $this->assertSame([], $data['conflicts']);
        $this->assertSame('Maison', $this->storedTranslation('Home', 'fr-CA'));

        // Changed by someone else to the same translation, or without the originals (e.g. a module or an older page)
        $this->plugin()->messages->saveTranslations(['fr-CA' => [$id => 'Foyer']]);
        $this->assertSame([], $this->runAction('translations-admin/messages/save', [
            'translations' => ['fr-CA' => [$id => 'Foyer']],
            'originals' => ['fr-CA' => [$id => 'Maison']],
        ])->data['conflicts']);
        $this->assertSame([], $this->runAction('translations-admin/messages/save', ['translations' => ['fr-CA' => [$id => 'Logis']]])->data['conflicts']);
        $this->assertSame('Logis', $this->storedTranslation('Home', 'fr-CA'));
    }

    public function testSaveComparesTheTranslationsAsTheyAreSaved(): void
    {
        $id = $this->plugin()->messages->addMessage('Home', 'site')->id;
        $this->plugin()->messages->saveTranslations(['fr-CA' => [$id => "Ligne 1\r\nLigne 2"]]);
        $this->loginAs([Controller::ACCESS_PLUGIN_PERMISSION, Translate::SAVE_TRANSLATIONS_PERMISSION]);

        // A blank translation is saved as empty, and the fields give the line breaks as \n
        $this->runAction('translations-admin/messages/save', ['translations' => ['en-US' => [$id => '  ']], 'originals' => ['en-US' => [$id => '']]]);
        $data = $this->runAction('translations-admin/messages/save', [
            'translations' => ['fr-CA' => [$id => 'Accueil'], 'en-US' => [$id => 'Home']],
            'originals' => ['fr-CA' => [$id => "Ligne 1\nLigne 2"], 'en-US' => [$id => '  ']],
        ])->data;

        $this->assertSame([], $data['conflicts']);
        $this->assertSame('Accueil', $this->storedTranslation('Home', 'fr-CA'));
        $this->assertSame('Home', $this->storedTranslation('Home', 'en-US'));
    }

    public function testDeleteOnlyRemovesMessagesOfTheConfiguredCategories(): void
    {
        $allowed = $this->plugin()->messages->addMessage('Allowed', 'site')->id;
        $legacy = $this->insertRaw('legacy', 'Legacy category');

        $this->loginAs([Controller::ACCESS_PLUGIN_PERMISSION, Translate::DELETE_TRANSLATIONS_PERMISSION]);
        $this->assertSame(['success' => false, 'deleted' => [$allowed], 'error' => null], $this->runAction('translations-admin/messages/delete', ['sourceMessageId' => [$allowed, $legacy]])->data);
        $this->assertSame([], $this->sourceMessageIds('Allowed'));
        $this->assertSame([$legacy], $this->sourceMessageIds('Legacy category', 'legacy'));

        // Like the save action, a message deleted in the meantime (e.g. by another user) isn't a failure
        $this->assertSame(['success' => true, 'deleted' => [], 'error' => null], $this->runAction('translations-admin/messages/delete', ['sourceMessageId' => [$allowed, 999999, 'abc']])->data);

        $this->loginAs([Translate::DELETE_TRANSLATIONS_PERMISSION]);
        $this->expectException(ForbiddenHttpException::class);
        $this->runAction('translations-admin/messages/delete', ['sourceMessageId' => [$legacy]]);
    }

    public function testExport(): void
    {
        $this->plugin()->messages->addMessage('Hello', 'site', ['fr-CA' => 'Bonjour']);

        $this->loginAs([Controller::ACCESS_PLUGIN_PERMISSION, Translate::EXPORT_TRANSLATIONS_PERMISSION]);
        $response = $this->runAction('translations-admin/export/export', ['category' => 'site']);
        $this->assertStringStartsWith("\xEF\xBB\xBFKey,\"English (United States)\",\"français (Canada)\"\n", $response->content);
        $this->assertStringContainsString('Hello,,Bonjour', $response->content);
        $this->assertStringContainsString('translations-site.csv', $response->getHeaders()->get('content-disposition'));

        // Only the selected messages of the messages page, whose form sends the IDs as strings
        $selected = $this->plugin()->messages->addMessage('Selected', 'site')->id;
        $response = $this->runAction('translations-admin/export/export', ['category' => 'site', 'sourceMessageId' => [(string)$selected]]);
        $this->assertStringContainsString("\nSelected,,\n", $response->content);
        $this->assertStringNotContainsString('Hello', $response->content);

        // A category with a slash gives a file name without it
        $settings = $this->plugin()->settings;
        $categories = $settings->categories;
        $settings->categories = ['site', 'forms/contact'];
        try {
            // With the permission of the new category
            $this->loginAs([Controller::ACCESS_PLUGIN_PERMISSION, Translate::EXPORT_TRANSLATIONS_PERMISSION]);
            // The tests share the response: only set if there's none
            Craft::$app->getResponse()->getHeaders()->remove('content-disposition');
            $response = $this->runAction('translations-admin/export/export', ['category' => 'forms/contact']);
            $this->assertStringContainsString('filename="translations-forms-contact.csv"', $response->getHeaders()->get('content-disposition'));
        } finally {
            $settings->categories = $categories;
        }

        $this->loginAs([]);
        $this->expectException(ForbiddenHttpException::class);
        $this->runAction('translations-admin/export/export', ['category' => 'site']);
    }

    public function testImportWithoutAFile(): void
    {
        $this->loginAs([Controller::ACCESS_PLUGIN_PERMISSION, Translate::IMPORT_TRANSLATIONS_PERMISSION]);

        $this->assertNull($this->runAction('translations-admin/import/import', ['category' => 'site']));
        $this->assertSame('No csv file uploaded.', $this->flash('error'));
        $this->assertSame(0, $this->countSourceMessages());
    }

    public function testAddMultipleWhenTheMessagesAreAlreadyInTheCategory(): void
    {
        $this->plugin()->messages->addMessage('Existing', 'other', ['fr-CA' => 'Existant']);
        $this->loginAs([Controller::ACCESS_PLUGIN_PERMISSION, Translate::ADD_TRANSLATIONS_PERMISSION]);

        $data = $this->runAction('translations-admin/messages/add-multiple', ['category' => 'other', 'sourceMessages' => [
            ['message' => 'Existing', 'languages' => ['fr-CA' => 'Remplacé ?']],
        ]])->data;
        $this->assertSame(['success' => false, 'sourceMessages' => [], 'skippedLanguages' => []], $data);
        $this->assertSame('Existant', $this->storedTranslation('Existing', 'fr-CA', 'other'), 'The existing translations are kept');

        // The control panel tells how many were skipped
        $data = $this->runAction('translations-admin/messages/add-multiple', ['category' => 'other', 'sourceMessages' => [
            ['message' => 'Existing', 'languages' => []],
            ['message' => 'New', 'languages' => ['fr-CA' => 'Nouveau']],
        ]])->data;
        $this->assertTrue($data['success']);
        $this->assertSame(['New'], array_column($data['sourceMessages'], 'message'));
    }

    public function testImport(): void
    {
        $this->loginAs([Controller::ACCESS_PLUGIN_PERMISSION, Translate::IMPORT_TRANSLATIONS_PERMISSION]);
        $file = Craft::$app->getPath()->getTempPath() . '/import-test.csv';
        // The copies of the uploaded files are named after them
        $tempFiles = fn() => glob(Craft::$app->getPath()->getTempPath() . '/translations*');
        $import = function(string $content, string $fileName = 'translations.csv', array $query = []) use ($file) {
            file_put_contents($file, $content);
            $this->plugin()->controllerMap['import'] = ['class' => ImportControllerWithFile::class, 'filePath' => $file, 'fileName' => $fileName];
            return $this->runAction('translations-admin/import/import', ['category' => 'other'], query: $query);
        };
        $tempFilesBefore = $tempFiles();

        try {
            $response = $import("Key,en-US,fr-CA\nHello,Hello EN,Bonjour\n");
            $this->assertSame('2 translations added. 0 translations updated. 1 key created.', $this->flash('success'));
            $this->assertSame('Bonjour', $this->storedTranslation('Hello', 'fr-CA', 'other'));
            $location = $response->getHeaders()->get('location');
            $this->assertStringContainsString('translations-admin/import-messages', $location);
            $this->assertStringContainsString('category=other', $location, 'The category stays selected');

            // The page posts to its URL, with the category of the previous import: another one can be chosen
            $response = $import("Key,fr-CA\nChosen,Choisi\n", 'translations.csv', ['category' => 'site']);
            $this->assertSame('Choisi', $this->storedTranslation('Chosen', 'fr-CA', 'other'));
            $this->assertSame([], $this->sourceMessageIds('Chosen', 'site'));
            $this->assertStringContainsString('category=other', $response->getHeaders()->get('location'));

            // Only the .csv files are imported
            $this->assertNull($import("Key,en-US\nHello,Hi\n", 'translations.txt'), 'The import page is shown again, with the category');
            $this->assertStringStartsWith('The file isn’t a CSV file.', $this->flash('error'));
            $import("Key,en-US\nHello,Hi\n", 'translations.CSV');
            $this->assertSame('Hi', $this->storedTranslation('Hello', 'en-US', 'other'), 'The extension is case-insensitive');

            // A file without a header row isn't imported
            $this->assertNull($import("Hello,Hi,Salut\n", 'translations.csv'));
            $this->assertStringStartsWith('No column of the file is a language of the sites. The first row must be the headers', $this->flash('error'));
            $this->assertSame('Hi', $this->storedTranslation('Hello', 'en-US', 'other'));

            $this->assertSame('Bonjour', $this->storedTranslation('Hello', 'fr-CA', 'other'));
            $this->assertSame($tempFilesBefore, $tempFiles(), 'The uploaded files are deleted');
        } finally {
            unset($this->plugin()->controllerMap['import']);
            @unlink($file);
        }
    }

    public function testUtilities(): void
    {
        $this->loginAs([Controller::ACCESS_PLUGIN_PERMISSION, Translate::PARSE_TEMPLATES_PERMISSION, Translate::PHP_TRANSLATION_FILES_PERMISSION]);

        $this->runAction('translations-admin/utilities/missing');
        $this->assertSame('9 translation(s) imported.', $this->flash('success'));

        // Also usable with a JSON request, like the actions of Craft
        Craft::$app->getRequest()->setAcceptableContentTypes(['application/json' => []]);
        try {
            $this->assertSame(['message' => '0 translation(s) imported.'], $this->runAction('translations-admin/utilities/missing')->data);
        } finally {
            Craft::$app->getRequest()->setAcceptableContentTypes(null);
        }

        $this->plugin()->messages->saveTranslations(['fr-CA' => [$this->sourceMessageIds('Parse default')[0] => 'Par défaut']]);
        $this->runAction('translations-admin/utilities/export');
        $this->assertSame('18 translation(s) exported to PHP files.', $this->flash('success'));

        $this->plugin()->messages->deleteAllMessages();
        $this->runAction('translations-admin/utilities/import');
        $this->assertSame('1 translation(s) imported to the database.', $this->flash('success'));
        $this->assertSame('Par défaut', $this->storedTranslation('Parse default', 'fr-CA'));

        // A file where the language folder should be
        $this->removeTranslationFiles();
        FileHelper::writeToFile(Craft::$app->getPath()->getSiteTranslationsPath() . '/fr-CA', 'not a folder');
        try {
            $this->runAction('translations-admin/utilities/export');
            $this->assertSame('Translations couldn’t be exported to PHP files.', $this->flash('error'));
        } finally {
            unlink(Craft::$app->getPath()->getSiteTranslationsPath() . '/fr-CA');
        }
    }

    public function testNavigationDependsOnThePermissions(): void
    {
        $this->loginAs([Controller::ACCESS_PLUGIN_PERMISSION]);
        $this->assertSame(['translations'], array_keys($this->plugin()->getCpNavItem()['subnav']));

        $this->loginAs([Controller::ACCESS_PLUGIN_PERMISSION, Translate::EXPORT_TRANSLATIONS_PERMISSION]);
        $this->assertSame(['translations', 'export'], array_keys($this->plugin()->getCpNavItem()['subnav']));

        // Either utility permission shows the utilities
        $this->loginAs([Controller::ACCESS_PLUGIN_PERMISSION, Translate::IMPORT_TRANSLATIONS_PERMISSION, Translate::PARSE_TEMPLATES_PERMISSION]);
        $this->assertSame(['translations', 'import', 'utilities'], array_keys($this->plugin()->getCpNavItem()['subnav']));
        $this->loginAs([Controller::ACCESS_PLUGIN_PERMISSION, Translate::PHP_TRANSLATION_FILES_PERMISSION]);
        $this->assertSame(['translations', 'utilities'], array_keys($this->plugin()->getCpNavItem()['subnav']));

        // The settings are only for admins, like Craft's settings
        $this->loginAsAdmin();
        $this->assertSame(['translations', 'export', 'import', 'utilities', 'settings'], array_keys($this->plugin()->getCpNavItem()['subnav']));
    }

    public function testCategoryUrls(): void
    {
        $settings = $this->plugin()->getSettings();
        $categories = $settings->categories;
        $settings->categories = ['site', 'site.forms', 'c++', 'a b', 'Catégorie'];

        try {
            $event = new RegisterUrlRulesEvent();
            Event::trigger(UrlManager::class, UrlManager::EVENT_REGISTER_CP_URL_RULES, $event);
        } finally {
            $settings->categories = $categories;
        }
        $urlManager = new \yii\web\UrlManager(['enablePrettyUrl' => true, 'enableStrictParsing' => true, 'cache' => null, 'rules' => $event->rules]);
        $route = function(string $path) use ($urlManager) {
            $request = new Request();
            // The path is decoded, like the path of a request
            $request->setPathInfo($path);
            return $urlManager->parseRequest($request);
        };

        foreach (['site', 'site.forms', 'c++', 'a b', 'Catégorie'] as $category) {
            $this->assertSame(['translations-admin/messages/index', ['category' => $category]], $route("translations-admin/$category"), $category);
        }
        // The categories aren't regular expressions
        $this->assertFalse($route('translations-admin/site-forms'));
        $this->assertFalse($route('translations-admin/c'));
        $this->assertFalse($route('translations-admin/other'), 'Only the categories of the settings');
        $this->assertSame(['translations-admin/messages/index', []], $route('translations-admin'));
    }

    public function testSettingsPageShowsTheErrors(): void
    {
        $this->loginAsAdmin();
        $this->runAction('translations-admin/settings/save', [
            'settings' => ['pluginName' => ' ', 'categories' => [['category' => 'site']]],
        ]);

        // The page rendered after the save failed
        $template = $this->runAction('translations-admin/settings/index', [], 'GET')->getBehavior('template');
        $html = Craft::$app->getView()->renderPageTemplate($template->template, $template->variables, View::TEMPLATE_MODE_CP);

        $this->assertStringContainsString('Plugin Name cannot be blank.', $html);

        // A JSON request gets the errors, like the actions of Craft
        Craft::$app->getRequest()->setAcceptableContentTypes(['application/json' => []]);
        try {
            $response = $this->runAction('translations-admin/settings/save', [
                'settings' => ['pluginName' => ' ', 'categories' => [['category' => 'site']]],
            ]);
            $this->assertSame(400, $response->getStatusCode());
            $this->assertSame('settings', $response->data['modelName']);
            $this->assertSame(['Plugin Name cannot be blank.'], $response->data['errors']['pluginName']);
        } finally {
            Craft::$app->getRequest()->setAcceptableContentTypes(null);
            Craft::$app->getResponse()->setStatusCode(200);
        }
    }

    public function testSettingsErrorsInFrench(): void
    {
        $this->loginAsAdmin();
        $language = Craft::$app->language;
        Craft::$app->language = 'fr-CA';

        try {
            $this->runAction('translations-admin/settings/save', ['settings' => ['pluginName' => ' ', 'categories' => '']]);
            $errors = $this->plugin()->getSettings()->getFirstErrors();
        } finally {
            Craft::$app->language = $language;
        }

        // Craft's own translation (e.g. "Impossible d’enregistrer les paramètres du plugiciel." in fr-CA)
        $this->assertStringStartsWith('Impossible d', $this->flash('error'));
        $this->assertStringStartsWith('Nom du plugin ', $errors['pluginName']);
        $this->assertStringStartsWith('Catégories ', $errors['categories']);
        $this->assertStringNotContainsString('Plugin Name', implode(' ', $errors));
    }

    public function testSettingsCanOnlyChangeThisPlugin(): void
    {
        $this->loginAsAdmin();

        $this->runAction('translations-admin/settings/save', [
            'pluginHandle' => 'another-plugin',
            'settings' => ['pluginName' => 'Renamed', 'sourceLanguage' => 'en-US', 'categories' => [['category' => 'site']]],
        ]);

        $this->assertSame('Renamed', Craft::$app->getProjectConfig()->get('plugins.translations-admin.settings.pluginName'));
        $this->assertNull(Craft::$app->getProjectConfig()->get('plugins.another-plugin'));
    }

    public function testSourceLanguageCanBeThePrimarySiteLanguage(): void
    {
        $this->loginAsAdmin();

        $this->runAction('translations-admin/settings/save', [
            'settings' => ['pluginName' => 'Translations', 'sourceLanguage' => '', 'categories' => [['category' => 'site']]],
        ]);

        $this->assertSame('', Craft::$app->getProjectConfig()->get('plugins.translations-admin.settings.sourceLanguage'));
        $this->assertSame(Craft::$app->getSites()->getPrimarySite()->language, $this->plugin()->getSettings()->getSourceLanguage());

        // The settings page sends the primary site language option as a value, after another language was chosen
        $save = fn($language) => $this->runAction('translations-admin/settings/save', [
            'settings' => ['pluginName' => 'Translations', 'sourceLanguage' => $language, 'categories' => [['category' => 'site']]],
        ]);
        $save('fr-CA');
        $this->assertSame('fr-CA', Craft::$app->getProjectConfig()->get('plugins.translations-admin.settings.sourceLanguage'));
        $save(Settings::PRIMARY_SITE_LANGUAGE);
        $this->assertSame('', Craft::$app->getProjectConfig()->get('plugins.translations-admin.settings.sourceLanguage'));
        $this->assertSame(Craft::$app->getSites()->getPrimarySite()->language, $this->plugin()->getSettings()->getSourceLanguage());

        $this->expectException(BadRequestHttpException::class);
        $this->runAction('translations-admin/settings/save', ['settings' => 'x']);
    }

    public function testPluginNameIsRequired(): void
    {
        $this->loginAsAdmin();
        $storedName = Craft::$app->getProjectConfig()->get('plugins.translations-admin.settings.pluginName');

        $this->assertNull($this->runAction('translations-admin/settings/save', [
            'settings' => ['pluginName' => ' ', 'categories' => [['category' => 'site']]],
        ]));
        $this->assertTrue($this->plugin()->getSettings()->hasErrors('pluginName'));
        $this->assertSame($storedName, Craft::$app->getProjectConfig()->get('plugins.translations-admin.settings.pluginName'), 'Nothing is saved');
    }

    public function testSettingsAreReadOnlyWithoutAdminChanges(): void
    {
        $this->loginAsAdmin();
        Craft::$app->getConfig()->getGeneral()->allowAdminChanges = false;

        try {
            $this->expectException(ForbiddenHttpException::class);
            $this->runAction('translations-admin/settings/save', ['settings' => ['pluginName' => 'Renamed']]);
        } finally {
            Craft::$app->getConfig()->getGeneral()->allowAdminChanges = true;
        }
    }

    public function testTheSettingsAreOnlyForAdmins(): void
    {
        $this->loginAs([Controller::ACCESS_PLUGIN_PERMISSION, Translate::SAVE_TRANSLATIONS_PERMISSION]);
        try {
            $this->runAction('translations-admin/settings/save', ['settings' => ['pluginName' => 'Renamed']]);
            $this->fail('The settings are saved');
        } catch (ForbiddenHttpException) {
        }
        $this->assertSame('Translations', $this->plugin()->getSettings()->pluginName);

        $this->expectException(ForbiddenHttpException::class);
        $this->runAction('translations-admin/settings/index', [], 'GET');
    }

    public function testEveryActionRequiresThePluginAccess(): void
    {
        $this->plugin()->messages->addMessage('Hello', 'site', ['fr-CA' => 'Bonjour']);

        // Craft only checks the plugin access of the control panel pages, not of the `actions/...` requests
        foreach ([
            [Translate::EXPORT_TRANSLATIONS_PERMISSION, 'translations-admin/export/export', ['category' => 'site']],
            [Translate::IMPORT_TRANSLATIONS_PERMISSION, 'translations-admin/import/import', ['category' => 'site']],
            [Translate::PARSE_TEMPLATES_PERMISSION, 'translations-admin/utilities/missing', []],
            [Translate::PHP_TRANSLATION_FILES_PERMISSION, 'translations-admin/utilities/import', []],
        ] as [$permission, $route, $params]) {
            $this->loginAs([$permission]);
            try {
                $this->runAction($route, $params);
                $this->fail("$route doesn't require the plugin access");
            } catch (ForbiddenHttpException) {
            }
        }

        $this->assertSame(1, $this->countSourceMessages());
        $this->assertSame('Translations', $this->plugin()->getSettings()->pluginName);
    }

    public function testEveryActionRequiresItsPermission(): void
    {
        $id = $this->plugin()->messages->addMessage('Hello', 'site', ['fr-CA' => 'Bonjour'])->id;
        $parse = ['translations-admin/utilities/missing', [], 'POST'];
        $importPhp = ['translations-admin/utilities/import', [], 'POST'];
        $exportPhp = ['translations-admin/utilities/export', [], 'POST'];

        foreach ([
            // With the plugin access, every category and every language, but without the permission of the action
            [[], [
                ['translations-admin/messages/add', ['category' => 'site', 'message' => 'New'], 'POST'],
                ['translations-admin/messages/add-multiple', ['category' => 'site', 'sourceMessages' => [['message' => 'New']]], 'POST'],
                ['translations-admin/messages/save', ['translations' => ['fr-CA' => [$id => 'Salut']]], 'POST'],
                ['translations-admin/messages/delete', ['sourceMessageId' => [$id]], 'POST'],
                ['translations-admin/export/index', [], 'GET'],
                ['translations-admin/export/export', ['category' => 'site'], 'POST'],
                ['translations-admin/import/index', [], 'GET'],
                ['translations-admin/import/import', ['category' => 'site'], 'POST'],
                ['translations-admin/utilities/index', [], 'GET'],
                $parse,
                $importPhp,
                $exportPhp,
            ]],
            // The permission of a utility doesn't allow the other ones
            [[Translate::PARSE_TEMPLATES_PERMISSION], [$importPhp, $exportPhp]],
            [[Translate::PHP_TRANSLATION_FILES_PERMISSION], [$parse]],
        ] as [$permissions, $actions]) {
            $this->loginAs([Controller::ACCESS_PLUGIN_PERMISSION, ...$permissions]);
            foreach ($actions as [$route, $params, $method]) {
                try {
                    $this->runAction($route, $params, $method);
                    $this->fail("$route doesn't require its permission");
                } catch (ForbiddenHttpException) {
                }
            }
        }

        $this->assertSame(1, $this->countSourceMessages());
        $this->assertSame('Bonjour', $this->storedTranslation('Hello', 'fr-CA'));
        $this->assertFileDoesNotExist(Craft::$app->getPath()->getSiteTranslationsPath() . '/fr-CA/site.php');
    }

    public function testTheMessagesPageHasThePermissionsOfTheUser(): void
    {
        foreach ([
            Translate::SAVE_TRANSLATIONS_PERMISSION => 'save',
            Translate::ADD_TRANSLATIONS_PERMISSION => 'add',
            Translate::DELETE_TRANSLATIONS_PERMISSION => 'delete',
            Translate::EXPORT_TRANSLATIONS_PERMISSION => 'export',
        ] as $permission => $given) {
            $this->loginAs([Controller::ACCESS_PLUGIN_PERMISSION, $permission]);
            $html = $this->renderPage('translations-admin/messages/index');

            $this->assertStringContainsString('<translations-list current-category="site"', $html);
            $this->assertSame($given === 'save' ? 1 : 0, substr_count($html, '<save-translations>'), $permission);
            // The add permission is given to the toolbar and the footer
            foreach (['save' => 1, 'add' => 2, 'delete' => 1, 'export' => 1] as $name => $count) {
                $value = $name === $given ? 'true' : 'false';
                $this->assertSame($count, substr_count($html, ":{$name}-permission=\"{$value}\""), "$permission: $name");
            }
        }
    }

    public function testTheImportAndExportPages(): void
    {
        $this->loginAs([Controller::ACCESS_PLUGIN_PERMISSION, Translate::IMPORT_TRANSLATIONS_PERMISSION, Translate::EXPORT_TRANSLATIONS_PERMISSION]);
        // The options of the category field, and whether they're selected
        $categories = function(string $html): array {
            preg_match('/<select[^>]*name="category".*?<\/select>/s', $html, $select);
            preg_match_all('/<option value="([^"]*)"([^>]*)>/', $select[0], $options);
            return array_combine($options[1], array_map(fn($attributes) => str_contains($attributes, 'selected'), $options[2]));
        };

        $html = $this->renderPage('translations-admin/export/index');
        $this->assertSame(['site', 'other'], array_keys($categories($html)));
        $this->assertStringContainsString('value="translations-admin/export/export"', $html);

        // The category of the previous import stays selected
        $html = $this->renderPage('translations-admin/import/index', ['category' => 'other']);
        $this->assertSame(['site' => false, 'other' => true], $categories($html));
        $this->assertStringContainsString('value="translations-admin/import/import"', $html);
        $this->assertStringContainsString('enctype="multipart/form-data"', $html);
        $this->assertMatchesRegularExpression('/<input type="file"[^>]* name="file"/', $html);

        // Shown again after an import that failed: the category just chosen, not the one of the URL
        $this->runAction('translations-admin/import/import', ['category' => 'other'], query: ['category' => 'site']);
        $this->assertSame('No csv file uploaded.', $this->flash('error'));
        $this->assertSame(['site' => false, 'other' => true], $categories($this->renderPage('translations-admin/import/index', null)));
    }

    public function testIndexRejectsAnUnknownCategory(): void
    {
        $this->loginAs([Controller::ACCESS_PLUGIN_PERMISSION]);
        Craft::$app->getView()->setTemplateMode('cp');

        // The category comes from the URL, as an action param
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $response = Craft::$app->runAction('translations-admin/messages/index', ['category' => 'other']);
        $this->assertSame('other', $response->getBehavior('template')->variables['category']);

        $this->expectException(NotFoundHttpException::class);
        Craft::$app->runAction('translations-admin/messages/index', ['category' => 'notconfigured']);
    }

    public function testSaveRejectsInvalidTranslations(): void
    {
        $id = $this->plugin()->messages->addMessage('Hello', 'site')->id;

        $this->loginAs([Controller::ACCESS_PLUGIN_PERMISSION, Translate::SAVE_TRANSLATIONS_PERMISSION]);
        $data = $this->runAction('translations-admin/messages/save', ['translations' => [
            'fr-CA' => [$id => ['x']],
            'en-US' => [$id => 'Hello!'],
        ]])->data;

        $this->assertSame(['success' => false, 'messages' => [], 'conflicts' => [], 'deleted' => []], $data);
        $this->assertNull($this->storedTranslation('Hello', 'fr-CA'));
        $this->assertSame('Hello!', $this->storedTranslation('Hello', 'en-US'), 'The valid translations are still saved');
    }

    public function testCategoriesAreNormalized(): void
    {
        $this->loginAsAdmin();

        // Blank and duplicate categories are ignored, and the spaces around them are removed
        $this->runAction('translations-admin/settings/save', [
            'settings' => ['categories' => [['category' => 'site'], ['category' => '  '], ['category' => ' other '], ['category' => 'site ']]],
        ]);
        $stored = ProjectConfigHelper::unpackAssociativeArrays(Craft::$app->getProjectConfig()->get('plugins.translations-admin.settings.categories'));
        $this->assertSame([['category' => 'site'], ['category' => 'other']], $stored, 'Stored as rows, like the previous versions');
        $this->assertSame(['site', 'other'], $this->plugin()->getSettings()->getCategories());

        $this->assertNull($this->runAction('translations-admin/settings/save', [
            'settings' => ['categories' => [['category' => '']]],
        ]), 'At least one category is required');
        $this->assertTrue($this->plugin()->getSettings()->hasErrors('categories'));

        $this->plugin()->getSettings()->categories = [['category' => ''], ['category' => 'other'], ['category' => ' other ']];
        $this->assertSame(['other'], $this->plugin()->getSettings()->getCategories(), 'Also when not validated (e.g. set in the config file)');
    }

    public function testCategoriesCanHaveSlashes(): void
    {
        $this->loginAsAdmin();

        // Like the previous versions. The PHP translation files of the categories stay in the translations folder (see
        // PhpFilesTest)
        $this->runAction('translations-admin/settings/save', [
            'settings' => ['pluginName' => 'Translations', 'categories' => [['category' => 'site'], ['category' => 'forms/contact']]],
        ]);

        $this->assertFalse($this->plugin()->getSettings()->hasErrors(), json_encode($this->plugin()->getSettings()->getErrors()));
        $this->assertContains(['category' => 'forms/contact'], ProjectConfigHelper::unpackAssociativeArrays((array)Craft::$app->getProjectConfig()->get('plugins.translations-admin.settings.categories')));
    }

    public function testTheMessagesOfACategoryNeedItsPermission(): void
    {
        $site = $this->plugin()->messages->addMessage('Site message', 'site')->id;
        $other = $this->plugin()->messages->addMessage('Other message', 'other')->id;
        $this->loginAs([
            Controller::ACCESS_PLUGIN_PERMISSION,
            Translate::SAVE_TRANSLATIONS_PERMISSION,
            Translate::DELETE_TRANSLATIONS_PERMISSION,
            Translate::EXPORT_TRANSLATIONS_PERMISSION,
            PermissionHelper::categoryPermission('site'),
            PermissionHelper::languagePermission('fr-CA'),
        ], false);

        // Saved and deleted only in the categories of the user
        $data = $this->runAction('translations-admin/messages/save', ['translations' => ['fr-CA' => [$site => 'Site', $other => 'Autre']]])->data;
        $this->assertFalse($data['success']);
        $this->assertSame('Site', $this->storedTranslation('Site message', 'fr-CA'));
        $this->assertNull($this->storedTranslation('Other message', 'fr-CA', 'other'));
        $this->runAction('translations-admin/messages/delete', ['sourceMessageId' => [$other]]);
        $this->assertSame([$other], $this->sourceMessageIds('Other message', 'other'));

        // The category pages only list the user's categories
        Craft::$app->getView()->setTemplateMode('cp');
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $response = Craft::$app->runAction('translations-admin/export/index');
        $this->assertSame(['site'], array_column($response->getBehavior('template')->variables['categories'], 'value'));

        foreach ([
            ['translations-admin/messages/get-translations', ['category' => 'other'], 'GET'],
            ['translations-admin/export/export', ['category' => 'other'], 'POST'],
            ['translations-admin/messages/add', ['category' => 'other', 'message' => 'x'], 'POST'],
        ] as [$route, $params, $method]) {
            try {
                $this->runAction($route, $params, $method);
                $this->fail("{$route} gives the category");
            } catch (ForbiddenHttpException) {
            }
        }

        $this->expectException(ForbiddenHttpException::class);
        Craft::$app->runAction('translations-admin/messages/index', ['category' => 'other']);
    }

    public function testTheMessagesPageNeedsACategory(): void
    {
        $this->loginAs([Controller::ACCESS_PLUGIN_PERMISSION], false);
        Craft::$app->getView()->setTemplateMode('cp');
        $_SERVER['REQUEST_METHOD'] = 'GET';

        $this->expectException(ForbiddenHttpException::class);
        Craft::$app->runAction('translations-admin/messages/index');
    }

    public function testTheTranslationsOfALanguageNeedItsPermission(): void
    {
        $id = $this->plugin()->messages->addMessage('Hello', 'site', ['en-US' => 'Hello EN'])->id;
        $this->loginAs([
            Controller::ACCESS_PLUGIN_PERMISSION,
            Translate::SAVE_TRANSLATIONS_PERMISSION,
            Translate::ADD_TRANSLATIONS_PERMISSION,
            Translate::DELETE_TRANSLATIONS_PERMISSION,
            PermissionHelper::categoryPermission('site'),
            PermissionHelper::languagePermission('fr-CA'),
        ], false);

        $languages = $this->runAction('translations-admin/messages/get-translations', ['category' => 'site'], 'GET')->data['languages'];
        $this->assertSame(['en-US' => false, 'fr-CA' => true], array_column($languages, 'editable', 'id'));

        // Nothing saved when a language isn't the user's
        $data = $this->runAction('translations-admin/messages/save', ['translations' => ['fr-CA' => [$id => 'Bonjour'], 'en-US' => [$id => 'Hi']]])->data;
        $this->assertFalse($data['success']);
        $this->assertSame('Translations not saved: you aren’t allowed to save the translations in en-US.', $data['error']);
        $this->assertNull($this->storedTranslation('Hello', 'fr-CA'));
        $this->assertTrue($this->runAction('translations-admin/messages/save', ['translations' => ['fr-CA' => [$id => 'Bonjour']]])->data['success']);

        // Pasted without the other languages, which are told
        $data = $this->runAction('translations-admin/messages/add-multiple', ['category' => 'site', 'sourceMessages' => [
            ['message' => 'Pasted', 'languages' => ['fr-CA' => 'Collé', 'en-US' => 'Pasted EN']],
        ]])->data;
        $this->assertSame(['en-US'], $data['skippedLanguages']);
        $this->assertSame('Collé', $this->storedTranslation('Pasted', 'fr-CA'));
        $this->assertNull($this->storedTranslation('Pasted', 'en-US'));

        // Not deleted with translations in the other languages
        $data = $this->runAction('translations-admin/messages/delete', ['sourceMessageId' => [$id, $this->sourceMessageIds('Pasted')[0]]])->data;
        $this->assertFalse($data['success']);
        $this->assertSame([], $this->sourceMessageIds('Pasted'), 'The other one is deleted');
        $this->assertSame([$id], $this->sourceMessageIds('Hello'));
        $this->assertSame('A message wasn’t deleted: it has translations in languages you aren’t allowed to change.', $data['error']);
    }

    public function testTheCsvImportOnlyImportsTheLanguagesOfTheUser(): void
    {
        $file = Craft::$app->getPath()->getTempPath() . '/permissions.csv';
        $this->plugin()->controllerMap['import'] = ['class' => ImportControllerWithFile::class, 'filePath' => $file, 'fileName' => 'permissions.csv'];
        $this->loginAs([Controller::ACCESS_PLUGIN_PERMISSION, Translate::IMPORT_TRANSLATIONS_PERMISSION, PermissionHelper::categoryPermission('site'), PermissionHelper::languagePermission('fr-CA')], false);

        try {
            file_put_contents($file, "Key,en-US,fr-CA\nHello,Hello EN,Bonjour\n");
            $this->runAction('translations-admin/import/import', ['category' => 'site']);
            $this->assertStringContainsString('Ignored columns: en-US.', $this->flash('success'));
            $this->assertSame('Bonjour', $this->storedTranslation('Hello', 'fr-CA'));
            $this->assertNull($this->storedTranslation('Hello', 'en-US'));

            file_put_contents($file, "Key,en-US\nHello,Hello EN\n");
            $this->runAction('translations-admin/import/import', ['category' => 'site']);
            $this->assertSame('You aren’t allowed to save the translations of the languages of this file (en-US).', $this->flash('error'));
        } finally {
            @unlink($file);
        }
    }

    public function testHtmlNeedsItsPermission(): void
    {
        $id = $this->plugin()->messages->addMessage('Link', 'site', ['en-US' => '<a href="/">Link</a>'])->id;
        $file = Craft::$app->getPath()->getTempPath() . '/html.csv';
        $this->plugin()->controllerMap['import'] = ['class' => ImportControllerWithFile::class, 'filePath' => $file, 'fileName' => 'html.csv'];
        $base = [
            Controller::ACCESS_PLUGIN_PERMISSION,
            Translate::SAVE_TRANSLATIONS_PERMISSION,
            Translate::ADD_TRANSLATIONS_PERMISSION,
            Translate::IMPORT_TRANSLATIONS_PERMISSION,
        ];
        $this->loginAs($base);

        try {
            // Not saved, pasted or imported when new or changed
            $data = $this->runAction('translations-admin/messages/save', ['translations' => ['fr-CA' => [$id => '<b>Lien</b>']]])->data;
            $this->assertSame('Translations not saved: you aren’t allowed to save HTML in the translations (“<b>Lien</b>”).', $data['error']);
            $this->assertNull($this->storedTranslation('Link', 'fr-CA'));

            // Also a tag made by the branches of a choice once formatted
            $choice = '{count,choice,0#a<|9999#b}img src=x onerror=alert(1)>';
            $this->assertFalse($this->runAction('translations-admin/messages/save', ['translations' => ['fr-CA' => [$id => $choice]]])->data['success']);

            // Also a Markdown link to a script (e.g. in the instructions of a field), however it's written
            foreach (['[Docs](javascript:alert(1))', '[Docs]( JaVa&#x73;cript:alert(1))', "[docs]: java\tscript:alert(1)", '[Docs](data:text/html,x)', '[Docs](javascript\:alert(1))', "[Docs][1]\n\n[1]: javascript\\:alert(1)"] as $link) {
                $this->assertFalse($this->runAction('translations-admin/messages/save', ['translations' => ['fr-CA' => [$id => $link]]])->data['success'], $link);
            }
            $this->assertTrue($this->runAction('translations-admin/messages/save', ['translations' => ['fr-CA' => [$id => '[Docs](https://example.com) (data: yes)']]])->data['success']);
            $this->assertTrue($this->runAction('translations-admin/messages/save', ['translations' => ['fr-CA' => [$id => null]]])->data['success']);

            $data = $this->runAction('translations-admin/messages/add-multiple', ['category' => 'site', 'sourceMessages' => [['message' => 'New', 'languages' => ['fr-CA' => '<img src=x onerror=alert(1)>']]]])->data;
            $this->assertFalse($data['success']);
            $this->assertSame([], $this->sourceMessageIds('New'));

            file_put_contents($file, "Key,fr-CA\nLink,<i>Lien</i>\n");
            $this->runAction('translations-admin/import/import', ['category' => 'site']);
            $this->assertStringStartsWith('You aren’t allowed to save HTML in the translations', $this->flash('error'));
            $this->assertNull($this->storedTranslation('Link', 'fr-CA'));

            // The HTML already saved (e.g. by an admin) can be sent again, and a file exported from the category imported again
            $this->assertTrue($this->runAction('translations-admin/messages/save', ['translations' => ['en-US' => [$id => '<a href="/">Link</a>']]])->data['success']);
            file_put_contents($file, "Key,en-US\nLink,<a href=\"/\">Link</a>\n");
            $this->runAction('translations-admin/import/import', ['category' => 'site']);
            $this->assertNotNull($this->flash('success'));

            // With the permission
            $this->loginAs([...$base, Translate::SAVE_HTML_TRANSLATIONS_PERMISSION]);
            $this->assertTrue($this->runAction('translations-admin/messages/save', ['translations' => ['fr-CA' => [$id => '<b>Lien</b>']]])->data['success']);
            $this->assertSame('<b>Lien</b>', $this->storedTranslation('Link', 'fr-CA'));
        } finally {
            @unlink($file);
        }
    }

    public function testThePhpFilesAreOnlyExportedWhereAdminChangesAreAllowed(): void
    {
        $this->plugin()->messages->addMessage('Hello', 'site', ['fr-CA' => 'Bonjour']);
        $path = Craft::$app->getPath()->getSiteTranslationsPath();
        $this->loginAs([Controller::ACCESS_PLUGIN_PERMISSION, Translate::PHP_TRANSLATION_FILES_PERMISSION]);
        $this->assertNull($this->runAction('translations-admin/utilities/index', [], 'GET')->getBehavior(TemplateResponseBehavior::NAME)->variables['phpExportError']);

        Craft::$app->getConfig()->getGeneral()->allowAdminChanges = false;
        try {
            $page = $this->runAction('translations-admin/utilities/index', [], 'GET')->getBehavior(TemplateResponseBehavior::NAME);
            $this->assertSame('The PHP translation files can’t be exported here: admin changes aren’t allowed in this environment. Export them in development, then deploy them.', $page->variables['phpExportError']);
            $html = Craft::$app->getView()->renderTemplate($page->template, $page->variables, View::TEMPLATE_MODE_CP);
            $this->assertMatchesRegularExpression('/<button class="btn disabled" type="submit" name="action" value="translations-admin\/utilities\/export" disabled aria-describedby="php-export-hint">/', $html);
            $this->assertStringContainsString('<p id="php-export-hint" class="light">The PHP translation files can’t be exported here', $html);

            $this->runAction('translations-admin/utilities/export');
            $this->assertSame('The PHP translation files can’t be exported here: admin changes aren’t allowed in this environment. Export them in development, then deploy them.', $this->flash('error'));
            $this->assertFileDoesNotExist("{$path}/fr-CA/site.php");

            // Still imported
            $this->runAction('translations-admin/utilities/import');
            $this->assertNotNull($this->flash('success'));
        } finally {
            Craft::$app->getConfig()->getGeneral()->allowAdminChanges = true;
        }
    }

    public function testTheUtilitiesHandleTheChosenCategoriesAndLanguages(): void
    {
        $this->plugin()->messages->addMessage('Hello', 'site', ['fr-CA' => 'Bonjour', 'en-US' => 'Hello EN']);
        $this->plugin()->messages->addMessage('Other', 'other', ['fr-CA' => 'Autre']);
        $path = Craft::$app->getPath()->getSiteTranslationsPath();
        $this->loginAs([Controller::ACCESS_PLUGIN_PERMISSION, Translate::PHP_TRANSLATION_FILES_PERMISSION, Translate::PARSE_TEMPLATES_PERMISSION]);

        $this->runAction('translations-admin/utilities/export', ['categories' => ['site'], 'languages' => ['fr-CA']]);
        $this->assertSame('1 translation(s) exported to PHP files.', $this->flash('success'));
        $this->assertFileExists("{$path}/fr-CA/site.php");
        $this->assertFileDoesNotExist("{$path}/fr-CA/other.php");
        $this->assertFileDoesNotExist("{$path}/en-US/site.php");

        // All of them selected
        $this->runAction('translations-admin/utilities/export', ['categories' => '*', 'languages' => '*']);
        $this->assertFileExists("{$path}/fr-CA/other.php");

        $this->runAction('translations-admin/utilities/export', ['categories' => '', 'languages' => '*']);
        $this->assertSame('Choose at least one category and one language.', $this->flash('error'));

        $siteMessages = $this->countSourceMessages(['category' => 'site']);
        $this->runAction('translations-admin/utilities/missing', ['categories' => ['other']]);
        $this->assertSame('2 translation(s) imported.', $this->flash('success'));
        $this->assertSame($siteMessages, $this->countSourceMessages(['category' => 'site']), 'Not the messages of the other categories');

        // Only the languages the user can save: the export replaces the files the site falls back to
        $this->loginAs([Controller::ACCESS_PLUGIN_PERMISSION, Translate::PHP_TRANSLATION_FILES_PERMISSION, PermissionHelper::categoryPermission('site'), PermissionHelper::languagePermission('fr-CA')], false);
        $this->runAction('translations-admin/utilities/export', ['languages' => ['en-US', 'fr-CA']]);
        $this->assertSame('You aren’t allowed to save the translations of some of these languages.', $this->flash('error'));

        $this->expectException(BadRequestHttpException::class);
        $this->runAction('translations-admin/utilities/import', ['categories' => ['other']]);
    }

    public function testTheUtilitiesCheckEveryOptionByDefault(): void
    {
        $view = Craft::$app->getView();
        $view->setTemplateMode('cp');
        $checked = function(string $html, string $name): array {
            preg_match_all('/<input type="checkbox"[^>]*name="' . preg_quote($name, '/') . '"[^>]*>/', $html, $matches);
            return array_map(fn($input) => str_contains($input, ' checked'), $matches[0]);
        };
        $this->loginAsAdmin();

        // Without the "All" option
        $html = $view->renderTemplate('translations-admin/utilities', [
            'categories' => [['label' => 'site', 'value' => 'site']],
            'languages' => [['label' => 'French', 'value' => 'fr-CA']],
            'canParse' => true,
            'canUsePhpFiles' => true,
            'phpExportError' => null,
            'title' => 'Utilities',
        ]);
        $this->assertSame([true, true], $checked($html, 'categories[]'));
        $this->assertSame([true], $checked($html, 'languages[]'));

        // With it
        $html = $view->renderTemplate('translations-admin/utilities', [
            'categories' => [['label' => 'site', 'value' => 'site'], ['label' => 'other', 'value' => 'other']],
            'languages' => [['label' => 'French', 'value' => 'fr-CA'], ['label' => 'English', 'value' => 'en-US']],
            'canParse' => true,
            'canUsePhpFiles' => true,
            'phpExportError' => null,
            'title' => 'Utilities',
        ]);
        $this->assertSame([true, true], $checked($html, 'categories'), 'The "All" options');
    }

    private function loginAsAdmin(): void
    {
        $user = User::find()->username('admin-user')->status(null)->one();
        if (!$user) {
            $user = new User(['username' => 'admin-user', 'email' => 'admin-user@example.com', 'admin' => true]);
            $this->assertTrue(Craft::$app->getElements()->saveElement($user, false));
        }

        Craft::$app->getUser()->setIdentity($user);
    }

    private function loginAs(array $permissions, bool $allCategoriesAndLanguages = true): void
    {
        // The plugin access is nested under the control panel access, it is ignored without it
        if (in_array(Controller::ACCESS_PLUGIN_PERMISSION, $permissions, true)) {
            $permissions[] = 'accessCp';
            // Like the update gives them to the users with the plugin access
            if ($allCategoriesAndLanguages) {
                foreach ($this->plugin()->settings->getCategories() as $category) {
                    $permissions[] = PermissionHelper::categoryPermission($category);
                }
                foreach (LocaleHelper::getSiteLocaleIds() as $language) {
                    $permissions[] = PermissionHelper::languagePermission($language);
                }
            }
        }
        $permissions = array_values(array_unique(array_map('strtolower', $permissions)));
        sort($permissions);
        // The permissions of the current settings (e.g. a category added by the test): Craft keeps the registered ones
        Craft::$app->set('userPermissions', \craft\services\UserPermissions::class);

        $username = 'user-' . md5(implode(',', $permissions));
        $user = User::find()->username($username)->status(null)->one();
        if (!$user) {
            $user = new User(['username' => $username, 'email' => "{$username}@example.com"]);
            $this->assertTrue(Craft::$app->getElements()->saveElement($user, false));
            Craft::$app->getUserPermissions()->saveUserPermissions($user->id, $permissions);
        }

        Craft::$app->getUser()->setIdentity($user);
    }

    /**
     * Returns and removes a flash message of the last action.
     */
    private function flash(string $type): ?string
    {
        return Craft::$app->getSession()->getFlash($type, null, true);
    }

    /**
     * Returns the HTML of a control panel page, requested with query params, or in the current request (null).
     */
    private function renderPage(string $route, ?array $query = []): string
    {
        $response = $query === null ? Craft::$app->runAction($route) : $this->runAction($route, $query, 'GET');
        $page = $response->getBehavior(TemplateResponseBehavior::NAME);
        // Twig keeps the user of the first page rendered by the test
        $variables = [...$page->variables, 'currentUser' => Craft::$app->getUser()->getIdentity()];

        return Craft::$app->getView()->renderPageTemplate($page->template, $variables, View::TEMPLATE_MODE_CP);
    }

    private function runAction(string $route, array $params = [], string $method = 'POST', array $query = []): ?Response
    {
        $_SERVER['REQUEST_METHOD'] = $method;
        $request = Craft::$app->getRequest();
        $request->enableCsrfValidation = false;
        $request->setBodyParams($method === 'POST' ? $params : []);
        $request->setQueryParams($method === 'GET' ? $params : $query);

        $response = Craft::$app->runAction($route);

        return $response instanceof Response ? $response : null;
    }
}
