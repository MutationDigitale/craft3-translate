<?php

namespace mutation\translate\gql;

use CraftCms\Cms\Element\ElementCaches;
use CraftCms\Cms\Gql\Events\GqlSchemaComponentsResolving;
use CraftCms\Cms\Gql\Gql;
use CraftCms\Cms\Gql\GqlEntityRegistry;
use CraftCms\Cms\Gql\GqlHelper;
use CraftCms\Cms\Gql\Queries\Query;
use CraftCms\Cms\User\Elements\User;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\Type;
use mutation\translate\helpers\LocaleHelper;
use mutation\translate\helpers\PermissionHelper;
use mutation\translate\services\SourceMessageService;
use mutation\translate\Translate;

use function CraftCms\Cms\t;

/**
 * The `staticMessages` GraphQL query: the translations of messages, by language and category.
 */
class StaticMessagesQuery extends Query
{
    /**
     * The cache tag of the GraphQL results with a `staticMessages` query, cleared when the translations change if the
     * `gqlCacheInvalidation` setting is `staticMessages`.
     */
    public const CACHE_TAG = 'translations-admin:staticMessages';

    /** The GraphQL schema option allowing the query (Settings → GraphQL → Schemas) */
    public const SCHEMA_COMPONENT = 'translationsAdmin.staticMessages';

    /**
     * Adds the option allowing the query to the GraphQL schemas, like Craft's queries: the schemas without it (e.g. the
     * public one) can't query the translations.
     */
    public static function registerSchemaComponent(GqlSchemaComponentsResolving $event): void
    {
        $event->queries[Translate::getInstance()->name][self::SCHEMA_COMPONENT.':read'] = [
            'label' => t('Query for static messages', category: 'translations-admin'),
            'info' => t('Adds the “staticMessages” query: the translations of every category and language.', category: 'translations-admin'),
            // Like the control panel, which the plugin is part of
            'authenticated' => fn (User $user): bool => $user->can('accessCp') && $user->can(Translate::ACCESS_PLUGIN_PERMISSION),
        ];
    }

    public static function getQueries(bool $checkToken = true): array
    {
        if ($checkToken && ! GqlHelper::canSchema(self::SCHEMA_COMPONENT)) {
            return [];
        }

        return [
            'staticMessages' => [
                'type' => Type::listOf(self::getStaticMessageType()),
                'args' => [
                    'language' => [
                        'name' => 'language',
                        'type' => Type::listOf(Type::string()),
                        'description' => 'Determines which language(s) the static messages should be queried in. Defaults to the current (requested) language.',
                    ],
                    'category' => [
                        'name' => 'category',
                        'type' => Type::listOf(Type::string()),
                        'description' => 'Determines which category(ies) the static messages should be queried in. Defaults to the site category.',
                    ],
                ],
                'resolve' => self::resolve(...),
                'description' => 'Returns the translations of static messages.',
            ],
        ];
    }

    public static function resolve(mixed $root, array $args): array
    {
        // Saved with the cached GraphQL result. Always added, so changing the setting doesn't leave stale results.
        app(ElementCaches::class)->collectCacheTags([self::CACHE_TAG]);

        // Only the categories of the settings and the site languages, before they're queried: the lists can be of any length
        $categories = array_values(array_intersect(
            Translate::getInstance()->getSettings()->getCategories(),
            array_map('strval', (array) ($args['category'] ?? 'site')),
        ));
        $languages = array_values(array_intersect(
            LocaleHelper::getSiteLocaleIds(),
            array_map('strval', (array) ($args['language'] ?? str_replace('_', '-', app()->getLocale()))),
        ));

        // A schema of a user (e.g. OAuth): only the categories they can access (see the "Only some categories" permission),
        // when they can still access the control panel
        $user = app(Gql::class)->getActiveSchema()->user;
        if ($user !== null) {
            $categories = $user->can('accessCp') ? PermissionHelper::accessibleCategories($categories, $user) : [];
        }
        if ($categories === [] || $languages === []) {
            return [];
        }

        return app(SourceMessageService::class)->getSourceMessagesByLanguagesAndCategories($languages, $categories);
    }

    /**
     * The GraphQL type of the static messages
     */
    public static function getStaticMessageType(): Type
    {
        return GqlEntityRegistry::getOrCreate('StaticMessagesType', fn () => new ObjectType([
            'name' => 'StaticMessagesType',
            'fields' => [
                'key' => Type::string(),
                'message' => Type::string(),
                'language' => Type::string(),
                'category' => Type::string(),
                'dateCreated' => Type::string(),
            ],
            'description' => 'This is the interface implemented by static messages.',
        ]));
    }
}
