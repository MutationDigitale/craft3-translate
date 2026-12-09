<?php

namespace mutation\translate;

use CraftCms\Cms\Ai\AiTasks;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Cp\Data\NavItem;
use CraftCms\Cms\Gql\Events\GqlSchemaComponentsResolving;
use CraftCms\Cms\Mcp\CapabilityRegistry;
use CraftCms\Cms\Plugin\Plugin;
use CraftCms\Cms\Plugin\PluginSettings;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\Translation\I18N;
use CraftCms\Cms\Translation\Locale;
use CraftCms\Cms\Ui\Controls\Combobox;
use CraftCms\Cms\Ui\Controls\Lightswitch;
use CraftCms\Cms\Ui\Controls\Table;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Nodes\Field as UiField;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\User\Data\Permission;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use mutation\translate\ai\TranslateMessagesTask;
use mutation\translate\console\commands\DeleteCommand;
use mutation\translate\console\commands\ExportCommand;
use mutation\translate\console\commands\ImportCommand;
use mutation\translate\console\commands\ParseTemplatesCommand;
use mutation\translate\gql\StaticMessagesQuery;
use mutation\translate\helpers\LocaleHelper;
use mutation\translate\helpers\PermissionHelper;
use mutation\translate\mcp\TranslationsCapabilities;
use mutation\translate\models\Settings;
use mutation\translate\services\AiTranslationService;
use mutation\translate\services\DbMessageReader;
use mutation\translate\services\ExportService;
use mutation\translate\services\ImportService;
use mutation\translate\services\MessagesService;
use mutation\translate\services\SafeMessageFormatter;
use mutation\translate\services\SourceMessageService;
use mutation\translate\services\TemplateService;
use mutation\translate\widgets\MissingTranslationsWidget;
use Yiisoft\Translator\CategorySource;
use Yiisoft\Translator\Event\MissingTranslationEvent;

use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\t;

/**
 * Translations admin plugin
 *
 * @method static Translate getInstance()
 * @method Settings getSettings()
 *
 * @property-read MessagesService $messages
 * @property-read SourceMessageService $sourceMessage
 * @property-read TemplateService $template
 * @property-read ImportService $import
 * @property-read ExportService $export
 * @property-read AiTranslationService $aiTranslations
 * @property-read Settings $settings
 */
class Translate extends Plugin
{
    public const SAVE_TRANSLATIONS_PERMISSION = 'saveTranslations';

    public const SAVE_HTML_TRANSLATIONS_PERMISSION = 'saveHtmlTranslations';

    public const TRANSLATE_WITH_AI_PERMISSION = 'translateWithAi';

    public const ADD_TRANSLATIONS_PERMISSION = 'addTranslations';

    public const DELETE_TRANSLATIONS_PERMISSION = 'deleteTranslations';

    public const EXPORT_TRANSLATIONS_PERMISSION = 'exportTranslations';

    public const IMPORT_TRANSLATIONS_PERMISSION = 'importTranslations';

    public const PARSE_TEMPLATES_PERMISSION = 'parseTranslationsTemplates';

    public const PHP_TRANSLATION_FILES_PERMISSION = 'translationsPhpFiles';

    public const ACCESS_PLUGIN_PERMISSION = 'accessPlugin-translations-admin';

    /**
     * The services, available as properties of the plugin (e.g. `Translate::getInstance()->messages`)
     */
    private const SERVICES = [
        'messages' => MessagesService::class,
        'sourceMessage' => SourceMessageService::class,
        'template' => TemplateService::class,
        'import' => ImportService::class,
        'export' => ExportService::class,
        'aiTranslations' => AiTranslationService::class,
    ];

    // No minimum version to update from: the migrations of the Craft 5 versions are kept (database/migrations), and Craft 6
    // can only be updated from Craft 5
    public string $schemaVersion = '5.0.0';

    public bool $hasCpSection = true;

    public bool $hasCpSettings = true;

    public bool $hasReadOnlyCpSettings = true;

    protected array $commands = [
        ImportCommand::class,
        ExportCommand::class,
        DeleteCommand::class,
        ParseTemplatesCommand::class,
    ];

    protected array $gqlQueries = [
        StaticMessagesQuery::class,
    ];

    protected array $widgets = [
        MissingTranslationsWidget::class,
    ];

    /**
     * The control panel build (`npm run build`, in `public/build`): it registers the plugin's Inertia pages, so they're
     * opened without reloading the control panel.
     */
    protected array $vite = [
        'assets/cp.js',
    ];

    public function __get(string $name): mixed
    {
        if ($name === 'settings') {
            return $this->getSettings();
        }

        if (isset(self::SERVICES[$name])) {
            return $this->app->make(self::SERVICES[$name]);
        }

        throw new \LogicException(sprintf('Unknown property %s::$%s', static::class, $name));
    }

    public function register(): void
    {
        foreach (self::SERVICES as $class) {
            $this->app->singleton($class);
        }

        $this->app->singleton(DbMessageReader::class);

        // The settings, injected in the services and controllers (the same model as getSettings())
        $this->app->bind(Settings::class, fn () => $this->getSettings());
    }

    public function boot(): void
    {
        $this->name = $this->getSettings()->pluginName ?: $this->name;

        if ($this->pluginsService?->isPluginInstalled($this->handle) && $this->pluginsService->isPluginEnabled($this->handle)) {
            $this->keepActionInputs();
            $this->initDbMessages();
            $this->initAddMissingTranslations();
            // The AI task, with its provider and model in Settings → AI
            $this->callAfterResolving(AiTasks::class, fn (AiTasks $tasks) => $tasks->register(TranslateMessagesTask::class));
            // The translations tools of Craft's AI assistant and MCP server
            $this->callAfterResolving(CapabilityRegistry::class, fn (CapabilityRegistry $capabilities) => $capabilities->register(TranslationsCapabilities::class));
            // The GraphQL schema option of the `staticMessages` query
            Event::listen(GqlSchemaComponentsResolving::class, StaticMessagesQuery::registerSchemaComponent(...));
        }
    }

    /**
     * Keeps the inputs of the plugin's actions as they're sent: Laravel trims every request input by default, which would
     * remove the spaces and line breaks around the translations (saved as they are, e.g. "Hello " before a name) and the
     * message keys of a paste, and make the saved translations look changed by someone else (see MessagesController::save()).
     */
    private function keepActionInputs(): void
    {
        $actionTrigger = trim((string) Cms::config()->routing->actionTrigger, '/');
        $pattern = '#(^|/)'.preg_quote($actionTrigger, '#').'/'.preg_quote($this->handle, '#').'/#';

        TrimStrings::skipWhen(fn (Request $request) => preg_match($pattern, $request->path()) === 1);
    }

    #[\Override]
    protected static function createSettings(): ?PluginSettings
    {
        return new Settings;
    }

    #[\Override]
    protected function getPermissions(): array
    {
        // Like Craft's permissions, each one allows its own actions (e.g. the import saves translations without "Save
        // translations"), in the categories and the languages of the user
        return [
            new Permission(
                self::SAVE_TRANSLATIONS_PERMISSION,
                t('Save translations', category: 'translations-admin'),
                info: t('Edit the translations on the messages page, in the languages the user can translate.', category: 'translations-admin'),
            ),
            new Permission(
                self::SAVE_HTML_TRANSLATIONS_PERMISSION,
                t('Save HTML in translations', category: 'translations-admin'),
                info: t('Without it, new or changed translations with HTML can’t be saved, pasted or imported.', category: 'translations-admin'),
                warning: t('HTML in translations can change the site and the control panel (e.g. the instructions of the fields): only give it to trusted users.', category: 'translations-admin'),
            ),
            new Permission(
                self::ADD_TRANSLATIONS_PERMISSION,
                t('Add messages', category: 'translations-admin'),
                info: t('Add messages on the messages page, and copy messages with their translations to another category.', category: 'translations-admin'),
            ),
            new Permission(
                self::DELETE_TRANSLATIONS_PERMISSION,
                t('Delete messages', category: 'translations-admin'),
                info: t('Delete messages and their translations on the messages page.', category: 'translations-admin'),
            ),
            new Permission(
                self::EXPORT_TRANSLATIONS_PERMISSION,
                t('Export translations', category: 'translations-admin'),
                info: t('Download the translations as CSV files.', category: 'translations-admin'),
            ),
            new Permission(
                self::IMPORT_TRANSLATIONS_PERMISSION,
                t('Import translations', category: 'translations-admin'),
                info: t('Import CSV files: adds their messages and replaces the translations.', category: 'translations-admin'),
            ),
            new Permission(
                self::TRANSLATE_WITH_AI_PERMISSION,
                t('Translate with AI', category: 'translations-admin'),
                info: t('Translate the selected messages on the messages page, and the empty messages in the utilities.', category: 'translations-admin'),
                warning: t('Uses the AI provider of Settings → AI, which can cost money.', category: 'translations-admin'),
            ),
            new Permission(
                self::PARSE_TEMPLATES_PERMISSION,
                t('Parse templates', category: 'translations-admin'),
                info: t('Add the missing messages of the templates, in the utilities.', category: 'translations-admin'),
            ),
            new Permission(
                self::PHP_TRANSLATION_FILES_PERMISSION,
                t('Import and export PHP translation files', category: 'translations-admin'),
                info: t('In the utilities: the import fills the empty translations, the export replaces the files the site falls back to.', category: 'translations-admin'),
            ),
            // The translations of a language are only saved with its permission, whatever the sites of the language (their
            // translations are shared)
            ...array_map(fn (Locale $locale) => new Permission(
                PermissionHelper::languagePermission($locale->id),
                t('Translate “{language}”', ['language' => $locale->getDisplayName(app()->getLocale())], 'translations-admin'),
            ), LocaleHelper::getSiteLocales()),
            // Like the sections of entries: the messages of a category are only seen and changed with its permission
            ...array_map(fn (string $category) => new Permission(
                PermissionHelper::categoryPermission($category),
                t('Access the “{category}” category', ['category' => $category], 'translations-admin'),
            ), $this->getSettings()->getCategories()),
        ];
    }

    /**
     * Returns the URL of the messages page of a category. Its slashes (e.g. `forms/contact`, from Craft 5) are kept: Apache
     * refuses the encoded ones (%2F).
     *
     * @param  array<string, string>  $params
     */
    public static function categoryUrl(string $category, array $params = []): string
    {
        return Url::cpUrl('translations-admin/'.implode('/', array_map('rawurlencode', explode('/', $category))), $params);
    }

    /**
     * Whether the user can use one of the utilities
     */
    public static function canUseUtilities(): bool
    {
        return Gate::any([self::PARSE_TEMPLATES_PERMISSION, self::PHP_TRANSLATION_FILES_PERMISSION, self::TRANSLATE_WITH_AI_PERMISSION]);
    }

    #[\Override]
    public function getCpNavItem(): NavItem|array|null
    {
        $subnav = [
            'translations' => ['label' => t('Messages', category: 'translations-admin'), 'url' => 'translations-admin'],
        ];

        if (Gate::check(self::EXPORT_TRANSLATIONS_PERMISSION)) {
            $subnav['export'] = ['label' => t('Export', category: 'translations-admin'), 'url' => 'translations-admin/export-messages'];
        }
        if (Gate::check(self::IMPORT_TRANSLATIONS_PERMISSION)) {
            $subnav['import'] = ['label' => t('Import', category: 'translations-admin'), 'url' => 'translations-admin/import-messages'];
        }
        if (self::canUseUtilities()) {
            $subnav['utilities'] = ['label' => t('Utilities', category: 'translations-admin'), 'url' => 'translations-admin/translations-utilities'];
        }
        if (currentUser()?->isAdmin()) {
            $subnav['settings'] = ['label' => t('Settings', category: 'translations-admin'), 'url' => 'translations-admin/plugin-settings'];
        }

        $item = parent::getCpNavItem();

        if (! $item instanceof NavItem) {
            return $item;
        }

        return $item->subnav(array_values(array_map(
            fn (array $subitem) => new NavItem()->label($subitem['label'])->href($subitem['url']),
            $subnav,
        )));
    }

    public function getSettingsResponse(): mixed
    {
        return redirect(Url::cpUrl('translations-admin/plugin-settings'));
    }

    public function getReadOnlySettingsResponse(): mixed
    {
        return $this->getSettingsResponse();
    }

    #[\Override]
    public function settingsUi(UiContext $context = new UiContext): ?Ui
    {
        $c = 'translations-admin';

        return Ui::make([
            UiField::make(t('Plugin Name', category: $c), Text::make('pluginName'))
                ->instructions(t('How the plugin should be named in the CP', category: $c))
                ->required(),
            UiField::make(t('Categories', category: $c))
                ->instructions(t("Choose the source message categories you want to have in your database and control panel (only letters, numbers, hyphens and underscores). Don't add the categories of Craft and plugins (e.g. `app`): their translations in the database would replace the ones of Craft and the plugins.", category: $c))
                ->required()
                ->control(Table::make('categories')
                    ->columns([
                        'category' => ['heading' => t('Category', category: $c), 'type' => 'singleline', 'code' => true],
                    ])
                    ->defaultValues(['category' => ''])
                    ->allowAdd()
                    ->allowDelete()
                    ->allowReorder()),
            UiField::make(t('Add missing translations', category: $c), Lightswitch::make('addMissingTranslations'))
                ->instructions(t('Controls whether missing translations are automatically added to the database when a page is visited.', category: $c)),
            UiField::make(t('Add missing translations for site request only', category: $c), Lightswitch::make('addMissingSiteRequestOnly'))
                ->instructions(t('Controls whether missing translations are only added when the request is from the site.', category: $c)),
            UiField::make(t('Add missing translations from templates only', category: $c), Lightswitch::make('addMissingFromTemplatesOnly'))
                ->instructions(t('Controls whether missing translations are only added when they are translated in a template (with the `t` filter in Twig, or `t()` in Blade). When disabled, the messages translated in PHP code are also added, including the names Craft translates itself (e.g. sites, sections and fields).', category: $c)),
            UiField::make(t('Excluded messages', category: $c))
                ->instructions(t('Messages that should not be added to the database, identified by a part of the string (basic matching, no regex)', category: $c))
                ->control(Table::make('excludedMessages')
                    ->columns([
                        'message' => ['heading' => t('Excluded message', category: $c), 'type' => 'singleline', 'code' => true],
                    ])
                    ->defaultValues(['message' => ''])
                    ->allowAdd()
                    ->allowDelete()
                    ->allowReorder()),
            UiField::make(t('GraphQL cache invalidation', category: $c), Combobox::make('gqlCacheInvalidation')->options([
                ['label' => t('All the GraphQL results', category: $c), 'value' => Settings::GQL_CACHE_INVALIDATION_ALL],
                ['label' => t('Only the staticMessages queries', category: $c), 'value' => Settings::GQL_CACHE_INVALIDATION_STATIC_MESSAGES],
            ]))
                ->instructions(t("Which cached GraphQL results are cleared when the translations change. Clear only the `staticMessages` queries if the other GraphQL queries don't output translations of these categories (e.g. a Twig template rendered by a field).", category: $c)),
        ]);
    }

    /**
     * Returns whether the missing translations can be added to the database in the current request.
     */
    private function canAddMissingTranslations(): bool
    {
        $settings = $this->getSettings();

        if (! $settings->addMissingTranslations) {
            return false;
        }

        return ! $settings->addMissingSiteRequestOnly || (! $this->app->runningInConsole() && request()->isSiteRequest());
    }

    /**
     * Adds a database message source for each category, after Craft's own sources (e.g. the `site` PHP files): the
     * translator looks up the last source first, and falls back to the previous ones when it doesn't have a translation.
     */
    private function initDbMessages(): void
    {
        $this->callAfterResolving(I18N::class, function (I18N $i18n) {
            $reader = $this->app->make(DbMessageReader::class);
            $formatter = new SafeMessageFormatter;

            foreach ($this->getSettings()->getCategories() as $category) {
                if (! Settings::isValidCategoryName($category)) {
                    Log::warning("The \"{$category}\" translations category is skipped: Craft 6 only supports letters, numbers, hyphens and underscores in category names.");

                    continue;
                }

                $i18n->addCategorySources(new CategorySource($category, $reader, $formatter));
            }
        });

        // The reader and Craft's I18N keep the translations they loaded for the process: with Octane or a queue worker, the
        // process handles more than one operation, and must read the translations saved by the other processes again, like
        // a new PHP-FPM process. The Octane events are the ones Craft resets its state on, listened to by their names, so
        // Octane doesn't need to be installed.
        Event::listen([
            'Laravel\\Octane\\Events\\RequestReceived',
            'Laravel\\Octane\\Events\\TaskReceived',
            'Laravel\\Octane\\Events\\TickReceived',
            JobProcessing::class,
        ], function () {
            $this->app->make(DbMessageReader::class)->reset();
            $this->loggedExclusions = [];
        });
    }

    /**
     * @var array<string, true> The excluded messages already logged, by category and message (for the operation, like the
     *                          translations the reader loaded)
     */
    private array $loggedExclusions = [];

    private function initAddMissingTranslations(): void
    {
        Event::listen(MissingTranslationEvent::class, function (MissingTranslationEvent $event) {
            $category = $event->getCategory();
            $message = $event->getMessage();

            // Not empty(): "0" is a message
            if ($message === '') {
                return;
            }

            $settings = $this->getSettings();

            if (! in_array($category, $settings->getCategories(), true) || ! $this->canAddMissingTranslations()) {
                return;
            }

            // The checks without a database query first, like the previous versions
            if ($settings->addMissingFromTemplatesOnly && ! DbMessageReader::isTranslatedByTemplate()) {
                return;
            }

            $excludedMessagePattern = $settings->getExcludedMessagePattern($message);
            if ($excludedMessagePattern !== null) {
                // Once per operation: Craft looks for a message in each source and fallback language
                $key = $category."\0".$message;
                if (! isset($this->loggedExclusions[$key])) {
                    $this->loggedExclusions[$key] = true;
                    Log::debug("Excluded translation message: {$message} because of message pattern {$excludedMessagePattern}");
                }

                return;
            }

            // Already in the database (e.g. without a translation in this language, or looked up in a fallback locale)
            $reader = $this->app->make(DbMessageReader::class);
            if ($reader->hasMessage($category, $message)) {
                return;
            }

            $this->sourceMessage->getOrCreateSourceMessageId($category, $message, $created);
            $reader->addKnownMessage($category, $message);

            // Added without a translation: the other GraphQL results don't change (and visits can add many messages)
            if ($created) {
                $this->messages->invalidateStaticMessagesCaches();
            }
        });
    }
}
