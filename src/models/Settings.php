<?php

namespace mutation\translate\models;

use CraftCms\Cms\Plugin\PluginSettings;
use CraftCms\Cms\Support\Facades\Sites;
use Illuminate\Validation\Rule;

use function CraftCms\Cms\t;

class Settings extends PluginSettings
{
    /**
     * The value of the primary site language option in the settings page, saved as an empty source language.
     *
     * @internal
     */
    public const PRIMARY_SITE_LANGUAGE = '__primary__';

    /**
     * Every cached GraphQL result is cleared when the translations change (the default).
     */
    public const GQL_CACHE_INVALIDATION_ALL = 'all';

    /**
     * Only the cached GraphQL results with a `staticMessages` query are cleared when the translations change.
     */
    public const GQL_CACHE_INVALIDATION_STATIC_MESSAGES = 'staticMessages';

    /**
     * The settings of the plugin's settings page, the ones its users can change (the others are set in the config file).
     *
     * @internal
     */
    public const EDITABLE_SETTINGS = [
        'pluginName',
        'categories',
        'addMissingTranslations',
        'addMissingSiteRequestOnly',
        'addMissingFromTemplatesOnly',
        'excludedMessages',
        'gqlCacheInvalidation',
    ];

    public string $pluginName = 'Translations';

    /**
     * @deprecated in 5.0.0. Craft 6 always translates the messages, whatever the source language. Kept so the stored
     * settings stay valid.
     */
    public ?string $sourceLanguage = '';

    public mixed $categories = [['category' => 'site']];

    public bool $addMissingTranslations = true;

    public bool $addMissingSiteRequestOnly = true;

    public bool $addMissingFromTemplatesOnly = false;

    public mixed $excludedMessages = [];

    public string $gqlCacheInvalidation = self::GQL_CACHE_INVALIDATION_ALL;

    /**
     * @var string[] Additional folders of site templates the "Parse templates" utility parses (paths or aliases), besides the
     *               site template roots. Set in `config/craft/translations-admin.php`.
     */
    public array $templatePaths = [];

    /**
     * Returns whether a category can be registered in the translator of Craft 6, which only allows letters, numbers,
     * hyphens and underscores (e.g. not `forms/contact`).
     */
    public static function isValidCategoryName(string $category): bool
    {
        return preg_match('/^[a-z0-9_-]+$/i', $category) === 1;
    }

    public function attributeLabels(): array
    {
        // The labels of the settings page, used by the validation errors (e.g. "Plugin Name cannot be blank.")
        return [
            'pluginName' => t('Plugin Name', category: 'translations-admin'),
            'sourceLanguage' => t('Source Language', category: 'translations-admin'),
            'categories' => t('Categories', category: 'translations-admin'),
            'addMissingTranslations' => t('Add missing translations', category: 'translations-admin'),
            'addMissingSiteRequestOnly' => t('Add missing translations for site request only', category: 'translations-admin'),
            'addMissingFromTemplatesOnly' => t('Add missing translations from templates only', category: 'translations-admin'),
            'excludedMessages' => t('Excluded messages', category: 'translations-admin'),
            'gqlCacheInvalidation' => t('GraphQL cache invalidation', category: 'translations-admin'),
        ];
    }

    public function prepareForValidation(): void
    {
        // Stored as the rows of the settings page, like the previous versions
        $this->categories = array_map(fn ($category) => ['category' => $category], self::normalizeCategories($this->categories));
        $this->excludedMessages = array_map(fn ($message) => ['message' => $message], $this->getExcludedMessages());
        // An empty source language means the primary site language
        if ($this->sourceLanguage === self::PRIMARY_SITE_LANGUAGE) {
            $this->sourceLanguage = '';
        }
    }

    public function getRules(): array
    {
        return [
            'pluginName' => ['required', 'string'],
            'categories' => ['required', 'array', function (string $attribute, mixed $value, \Closure $fail) {
                $invalid = array_filter(self::normalizeCategories($value), fn ($category) => ! self::isValidCategoryName($category));
                if ($invalid !== []) {
                    $fail(t('Categories can only contain letters, numbers, hyphens and underscores: {categories}.', [
                        'categories' => implode(', ', $invalid),
                    ], 'translations-admin'));
                }
            }],
            'gqlCacheInvalidation' => [Rule::in([self::GQL_CACHE_INVALIDATION_ALL, self::GQL_CACHE_INVALIDATION_STATIC_MESSAGES])],
        ];
    }

    public function getSourceLanguage(): string
    {
        return $this->sourceLanguage ?: Sites::getPrimarySite()->language;
    }

    /**
     * @return string[]
     */
    public function getCategories(): array
    {
        return self::normalizeCategories($this->categories) ?: ['site'];
    }

    /**
     * @return string[]
     */
    public function getExcludedMessages(): array
    {
        if (! $this->excludedMessages) {
            return [];
        }

        // An empty pattern would exclude every message
        return collect($this->excludedMessages)->flatten()
            ->map(fn ($message) => (string) $message)
            ->filter(fn ($message) => trim($message) !== '')
            ->values()
            ->all();
    }

    /**
     * Returns the excluded message pattern that a message contains, or null if it shouldn't be excluded.
     *
     * @internal
     */
    public function getExcludedMessagePattern(string $message): ?string
    {
        foreach ($this->getExcludedMessages() as $pattern) {
            if (str_contains($message, $pattern)) {
                return $pattern;
            }
        }

        return null;
    }

    /**
     * Returns the categories as a list, trimmed, without the empty rows nor the duplicates.
     *
     * @return string[]
     */
    private static function normalizeCategories(mixed $categories): array
    {
        if (! $categories) {
            return [];
        }

        return collect($categories)->flatten()
            ->map(fn ($category) => trim((string) $category))
            ->filter(fn ($category) => $category !== '')
            ->unique()
            ->values()
            ->all();
    }
}
