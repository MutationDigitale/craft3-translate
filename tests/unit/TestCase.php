<?php

namespace mutation\translate\tests\unit;

use Craft;
use craft\models\GqlSchema;
use mutation\translate\resolvers\StaticMessageResolver;
use UnitTester;

/**
 * Base class of the plugin tests: two sites (en-US and fr-CA), empty translation tables and caches.
 */
abstract class TestCase extends \craft\test\TestCase
{
    use TranslationsTestTrait;

    protected UnitTester $tester;

    protected function _before(): void
    {
        parent::_before();
        $this->setUpTranslations();
    }

    /**
     * A GraphQL schema with the `staticMessages` query, also made the active one (e.g. for the resolver)
     */
    protected function staticMessagesSchema(): GqlSchema
    {
        $schema = new GqlSchema(['name' => 'Translations', 'scope' => [StaticMessageResolver::SCHEMA_COMPONENT . ':read']]);
        Craft::$app->getGql()->setActiveSchema($schema);

        return $schema;
    }

    protected function _after(): void
    {
        $this->removeTranslationFiles();

        parent::_after();
    }
}
