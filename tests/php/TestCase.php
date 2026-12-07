<?php

namespace mutation\translate\tests;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Plugin\Plugins;
use CraftCms\Cms\Plugin\Testing\PluginTestCase;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Site\Sites;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Craft with the plugin installed, and `en-US`, `fr` and `fr-CA` sites, in a database emptied for each run (see phpunit.xml.dist).
 * Each test runs in a transaction, rolled back after it.
 */
abstract class TestCase extends PluginTestCase
{
    protected function setUp(): void
    {
        // The database is emptied: never a database that isn't only for the tests
        $database = (string) getenv('DB_DATABASE');
        if (! preg_match('/(^|_)tests?(_|$)/', $database)) {
            throw new RuntimeException("The tests empty their database: its name must contain \"test\" or \"tests\" between underscores, e.g. \"translations_tests\" (DB_DATABASE is \"{$database}\").");
        }

        parent::setUp();

        // Craft's factories (e.g. `User::factory()`), which aren't where Laravel looks for them
        Factory::guessFactoryNamesUsing(fn (string $model) => 'CraftCms\\Cms\\Database\\Factories\\'.class_basename($model).'Factory');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        // Like the config file (`config/craft/translations-admin.php`)
        $app['config']->set('craft.translations-admin', ['categories' => ['site', 'emails']]);
    }

    /**
     * Installs the plugin with Craft, once: its tables would end the transaction of a test on MySQL (an implicit commit),
     * and Craft would be installed again for the next test
     */
    protected function migrateDatabases(): void
    {
        parent::migrateDatabases();

        // French sites, besides Craft's `en-US` one (once: a site saved in a test breaks the next ones). `fr-CA` falls back to `fr`.
        $sites = $this->app->get(Sites::class);
        foreach (['fr' => 'Français', 'fr-CA' => 'Français (Canada)'] as $language => $name) {
            $sites->saveSite(new Site([
                'name' => $name,
                'handle' => str_replace('-', '', strtolower($language)),
                'language' => $language,
                'groupId' => $sites->getPrimarySite()->groupId,
                'baseUrl' => "https://localhost/{$language}/",
                'hasUrls' => true,
            ]));
        }
        $this->composerInstallPlugin();
        $this->installAndEnablePlugin();
        // Saved in the database for the next tests (e.g. the plugin is enabled), like at the end of a request
        $this->app->get(ProjectConfig::class)->saveModifiedConfigData();
    }

    /**
     * Loads the plugin installed with Craft (see {@see migrateDatabases()})
     */
    public function setupInstallsPlugin(): void
    {
        // Installs Craft and the plugin in an empty database (the first query starts the lazy refresh), and checks again
        // whether Craft is installed: Craft remembers a check made before
        DB::connection()->select('select 1');
        Cms::isInstalled(strict: true);

        $this->composerInstallPlugin();
        $this->app->get(Plugins::class)->loadPlugins();

        $routes = $this->app->get('router')->getRoutes();
        $routes->refreshNameLookups();
        $routes->refreshActionLookups();
    }
}
