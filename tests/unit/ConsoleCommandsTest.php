<?php

namespace mutation\translate\tests\unit;

use Craft;
use craft\helpers\FileHelper;
use mutation\translate\console\controllers\UtilitiesController;
use yii\console\ExitCode;

/**
 * The `translations-admin/utilities/*` commands.
 *
 * Craft's `ConsoleTest` always gets a web application with Codeception 5, so the controller is run directly, with its
 * output captured.
 */
class ConsoleCommandsTest extends TestCase
{
    public function testExportAndImport(): void
    {
        $this->plugin()->messages->addMessage('Hello', 'site', ['fr-CA' => 'Bonjour']);

        $export = $this->command();
        $this->assertSame(ExitCode::OK, $export->runAction('export'));
        $this->assertSame(['2 translation(s) exported to PHP files.' . PHP_EOL], $export->stdout);

        $this->plugin()->messages->deleteAllMessages();

        $import = $this->command();
        $this->assertSame(ExitCode::OK, $import->runAction('import'));
        $this->assertSame(['1 translation(s) imported to the database.' . PHP_EOL], $import->stdout);
        $this->assertSame('Bonjour', $this->storedTranslation('Hello', 'fr-CA'));
    }

    public function testFailuresReturnAnErrorExitCode(): void
    {
        FileHelper::writeToFile(Craft::$app->getPath()->getSiteTranslationsPath() . '/fr-CA/site.php', '<?php return [ broken');

        $import = $this->command();
        $this->assertSame(ExitCode::UNSPECIFIED_ERROR, $import->runAction('import'));
        $this->assertSame(['Translations couldn’t be imported to the database.' . PHP_EOL], $import->stderr);
    }

    public function testThePhpFilesAreOnlyExportedWhereAdminChangesAreAllowed(): void
    {
        $this->plugin()->messages->addMessage('Hello', 'site', ['fr-CA' => 'Bonjour']);
        Craft::$app->getConfig()->getGeneral()->allowAdminChanges = false;

        try {
            $export = $this->command();
            $this->assertSame(ExitCode::UNSPECIFIED_ERROR, $export->runAction('export'));
            $this->assertStringContainsString('admin changes aren’t allowed in this environment', $export->stderr[0]);
            $this->assertFileDoesNotExist(Craft::$app->getPath()->getSiteTranslationsPath() . '/fr-CA/site.php');
        } finally {
            Craft::$app->getConfig()->getGeneral()->allowAdminChanges = true;
        }
    }

    public function testDelete(): void
    {
        $this->plugin()->messages->addMessage('Hello', 'site');

        $delete = $this->command();
        $this->assertSame(ExitCode::OK, $delete->runAction('delete'));
        $this->assertSame(['All translations deleted.' . PHP_EOL], $delete->stdout);
        $this->assertSame(0, $this->countSourceMessages());
    }

    public function testTheCategoriesAndLanguagesCanBeChosen(): void
    {
        $this->plugin()->messages->addMessage('Hello', 'site', ['fr-CA' => 'Bonjour', 'en-US' => 'Hello EN']);
        $this->plugin()->messages->addMessage('Other', 'other', ['fr-CA' => 'Autre']);
        $path = Craft::$app->getPath()->getSiteTranslationsPath();

        $export = $this->command();
        $this->assertSame(ExitCode::OK, $export->runAction('export', ['category' => 'site', 'language' => 'fr-CA']));
        $this->assertSame(['1 translation(s) exported to PHP files.' . PHP_EOL], $export->stdout);
        $this->assertFileExists("{$path}/fr-CA/site.php");
        $this->assertFileDoesNotExist("{$path}/fr-CA/other.php");
        $this->assertFileDoesNotExist("{$path}/en-US/site.php");

        $import = $this->command();
        $this->assertSame(ExitCode::USAGE, $import->runAction('import', ['category' => 'unknown,site', 'language' => 'de']));
        $this->assertSame(['Unknown categories: unknown.' . PHP_EOL, 'Languages without a site: de.' . PHP_EOL], $import->stderr);
    }

    public function testParse(): void
    {
        $parse = $this->command();
        $this->assertSame(ExitCode::OK, $parse->runAction('parse', ['category' => 'other']));
        $this->assertSame(['2 translation(s) imported.' . PHP_EOL], $parse->stdout);
        $this->assertSame(0, $this->countSourceMessages(['category' => 'site']));

        $parse = $this->command();
        $this->assertSame(ExitCode::OK, $parse->runAction('parse'));
        $this->assertSame(0, $this->countSourceMessages(['category' => 'other']) - 2);
        $this->assertGreaterThan(0, $this->countSourceMessages(['category' => 'site']));
    }

    public function testDeleteAsksForAConfirmationInProduction(): void
    {
        $this->plugin()->messages->addMessage('Hello', 'site');
        // Like `--env=production`, `CRAFT_ENVIRONMENT` or `ENVIRONMENT`
        $env = Craft::$app->env;
        Craft::$app->env = 'production';
        try {
            $delete = $this->command();
            $delete->interactive = false;
            // Not without a prompt to confirm it (e.g. in a deploy script)
            $this->assertSame(ExitCode::USAGE, $delete->runAction('delete'));
            $this->assertSame(['Pass --force to delete them in production.' . PHP_EOL], $delete->stderr);
            $this->assertSame(1, $this->countSourceMessages());

            $delete = $this->command();
            $delete->interactive = false;
            $this->assertSame(ExitCode::OK, $delete->runAction('delete', ['force' => '1']));
            $this->assertSame(0, $this->countSourceMessages());

            $this->plugin()->messages->addMessage('Hello', 'site');
            foreach ([[false, 1], [true, 0]] as [$confirmed, $messagesLeft]) {
                $delete = $this->command();
                $delete->confirmed = $confirmed;
                $this->assertSame(ExitCode::OK, $delete->runAction('delete'));
                $this->assertSame($messagesLeft, $this->countSourceMessages());
            }
        } finally {
            Craft::$app->env = $env;
        }
    }

    private function command(): UtilitiesController
    {
        $controller = new class('utilities', $this->plugin()) extends UtilitiesController {
            public array $stdout = [];
            public array $stderr = [];
            public bool $confirmed = false;

            public function confirm($message, $default = false)
            {
                return $this->confirmed;
            }

            // The tests don't have a terminal
            protected function checkTty(): void
            {
            }

            public function stdout($string)
            {
                $this->stdout[] = $string;
                return strlen($string);
            }

            public function stderr($string)
            {
                $this->stderr[] = $string;
                return strlen($string);
            }
        };
        return $controller;
    }
}
