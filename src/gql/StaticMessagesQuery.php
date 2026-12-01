<?php

namespace mutation\translate\gql;

use CraftCms\Cms\Element\ElementCaches;
use CraftCms\Cms\Gql\GqlEntityRegistry;
use CraftCms\Cms\Gql\Queries\Query;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\Type;
use mutation\translate\services\SourceMessageService;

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

    public static function getQueries(bool $checkToken = true): array
    {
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

        $categories = $args['category'] ?? 'site';
        $languages = $args['language'] ?? str_replace('_', '-', app()->getLocale());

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
