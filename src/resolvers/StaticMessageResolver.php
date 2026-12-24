<?php

namespace mutation\translate\resolvers;

use Craft;
use craft\elements\User;
use craft\events\RegisterGqlSchemaComponentsEvent;
use mutation\translate\base\Controller;
use mutation\translate\helpers\LocaleHelper;
use mutation\translate\helpers\PermissionHelper;
use mutation\translate\Translate;

class StaticMessageResolver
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
    public static function registerSchemaComponent(RegisterGqlSchemaComponentsEvent $event): void
    {
        $event->queries[Translate::getInstance()->name][self::SCHEMA_COMPONENT . ':read'] = [
            'label' => Craft::t('translations-admin', 'Query for static messages'),
            'info' => Craft::t('translations-admin', 'Adds the “staticMessages” query: the translations of every category and language.'),
            // Like the control panel, which the plugin is part of
            'authenticated' => fn(User $user): bool => $user->can('accessCp') && $user->can(Controller::ACCESS_PLUGIN_PERMISSION),
        ];
    }

    public static function resolve($root, $args)
    {
        // Saved with the cached GraphQL result. Always added, so changing the setting doesn't leave stale results.
        Craft::$app->getElements()->collectCacheTags([self::CACHE_TAG]);

        // Only the categories of the settings and the site languages, before they're queried: the lists can be of any length.
        // In any case, like MySQL compared them before (e.g. `fr-ca` for `fr-CA`).
        $categories = self::matching(Translate::getInstance()->settings->getCategories(), (array)($args['category'] ?? 'site'));
        // The language of the site by default, not the user's (in GraphiQL): Craft caches the results by site
        $languages = self::matching(LocaleHelper::getSiteLocaleIds(), (array)($args['language'] ?? Craft::$app->getSites()->getCurrentSite()->language));

        // A schema of a user (Craft 5.12 and later): only the categories they can access (see the category permissions),
        // when they can still access the control panel
        $schema = Craft::$app->getGql()->getActiveSchema();
        $user = property_exists($schema, 'user') ? $schema->user : null;
        if ($user !== null) {
            $categories = $user->can('accessCp') ? PermissionHelper::accessibleCategories($categories, $user) : [];
        }
        if ($categories === [] || $languages === []) {
            return [];
        }

        return Translate::getInstance()->sourceMessage->getSourceMessagesByLanguagesAndCategories($languages, $categories);
    }

    /**
     * The known values matching the given ones, ignoring case
     *
     * @param string[] $known
     * @return string[]
     */
    private static function matching(array $known, array $values): array
    {
        $wanted = array_flip(array_map(fn($value) => mb_strtolower((string)$value), $values));

        return array_values(array_filter($known, fn(string $value) => isset($wanted[mb_strtolower($value)])));
    }
}
