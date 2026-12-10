<?php

namespace mutation\translate;

use Craft;
use craft\base\Model;
use craft\base\Plugin;
use craft\elements\User;
use craft\events\RegisterComponentTypesEvent;
use craft\events\RegisterGqlQueriesEvent;
use craft\events\RegisterGqlTypesEvent;
use craft\events\RegisterUrlRulesEvent;
use craft\events\RegisterUserPermissionsEvent;
use craft\helpers\Gql as GqlHelper;
use craft\helpers\UrlHelper;
use craft\i18n\I18N;
use craft\services\Gql;
use craft\services\Mcp;
use craft\services\UserPermissions;
use craft\web\UrlManager;
use GraphQL\Type\Definition\Type;
use mutation\translate\arguments\StaticMessageArguments;
use mutation\translate\helpers\LocaleHelper;
use mutation\translate\helpers\PermissionHelper;
use mutation\translate\interfaces\StaticMessageInterface;
use mutation\translate\mcp\TranslationsCapabilities;
use mutation\translate\models\Settings;
use mutation\translate\resolvers\StaticMessageResolver;
use mutation\translate\services\DbMessageSource;
use mutation\translate\services\ExportService;
use mutation\translate\services\ImportService;
use mutation\translate\services\MessagesService;
use mutation\translate\services\SourceMessageService;
use mutation\translate\services\TemplateService;
use yii\base\Event;
use yii\i18n\MessageSource;
use yii\i18n\MissingTranslationEvent;
use yii\queue\Queue;

/**
 * Class Translate
 * @package mutation\translate
 * @property MessagesService $messages
 * @property SourceMessageService $sourceMessage
 * @property TemplateService $template
 * @property ImportService $import
 * @property ExportService $export
 * @property Settings $settings
 */
class Translate extends Plugin
{
    public const SAVE_TRANSLATIONS_PERMISSION = 'saveTranslations';
    public const SAVE_HTML_TRANSLATIONS_PERMISSION = 'saveHtmlTranslations';
    public const ADD_TRANSLATIONS_PERMISSION = 'addTranslations';
    public const DELETE_TRANSLATIONS_PERMISSION = 'deleteTranslations';
    public const EXPORT_TRANSLATIONS_PERMISSION = 'exportTranslations';
    public const IMPORT_TRANSLATIONS_PERMISSION = 'importTranslations';
    public const PARSE_TEMPLATES_PERMISSION = 'parseTranslationsTemplates';
    public const PHP_TRANSLATION_FILES_PERMISSION = 'translationsPhpFiles';

    /**
     * @deprecated in 4.4.0. Replaced with "Parse templates" ([[PARSE_TEMPLATES_PERMISSION]]) and "Import and export PHP
     * translation files" ([[PHP_TRANSLATION_FILES_PERMISSION]]).
     */
    public const TRANSLATIONS_UTILITIES_PERMISSION = 'translationsUtilities';

    /**
     * @deprecated in 4.4.0. The settings are only for admins, like Craft's settings.
     */
    public const CHANGE_TRANSLATIONS_SETTINGS_PERMISSION = 'changeTranslationsSettings';

    /**
     * Updated by the migrations that change the project config (e.g. the permissions of the user groups), so they change it
     * once, where the update runs: the other environments get the change with the project config
     */
    public string $schemaVersion = '4.4.0';

    public bool $hasCpSettings = true;
    public bool $hasReadOnlyCpSettings = true;

    public static function config(): array
    {
        return [
            'components' => [
                'messages' => MessagesService::class,
                'sourceMessage' => SourceMessageService::class,
                'template' => TemplateService::class,
                'import' => ImportService::class,
                'export' => ExportService::class,
            ],
        ];
    }

    public function init()
    {
        parent::init();

        $this->name = $this->settings->pluginName;

        if (Craft::$app->getRequest()->getIsConsoleRequest()) {
            $this->controllerNamespace = 'mutation\translate\console\controllers';
        }

        if (Craft::$app->getPlugins()->isPluginEnabled($this->handle)) {
            $this->initDbMessages();
        }

        $this->initPermissions();
        $this->initSiteUrls();
        $this->initCpUrls();
        $this->initAddMissingTranslations();
        $this->initGraphqlSupport();
        $this->initMcp();
    }

    public function getCpNavItem(): ?array
    {
        $currentUser = Craft::$app->getUser()->getIdentity();

        $item = parent::getCpNavItem();
        $item['subnav']['translations'] = ['label' => Craft::t('translations-admin', 'Messages'), 'url' => 'translations-admin'];

        if ($currentUser instanceof User) {
            if ($currentUser->can(self::EXPORT_TRANSLATIONS_PERMISSION)) {
                $item['subnav']['export'] = ['label' => Craft::t('translations-admin', 'Export'), 'url' => 'translations-admin/export-messages'];
            }
            if ($currentUser->can(self::IMPORT_TRANSLATIONS_PERMISSION)) {
                $item['subnav']['import'] = ['label' => Craft::t('translations-admin', 'Import'), 'url' => 'translations-admin/import-messages'];
            }
            if (self::canUseUtilities($currentUser)) {
                $item['subnav']['utilities'] = [
                    'label' => Craft::t('translations-admin', 'Utilities'),
                    'url' => 'translations-admin/translations-utilities',
                ];
            }
            if ($currentUser->admin) {
                $item['subnav']['settings'] = ['label' => Craft::t('translations-admin', 'Settings'), 'url' => 'translations-admin/plugin-settings'];
            }
        }

        return $item;
    }

    /**
     * Whether a user can use one of the utilities
     */
    public static function canUseUtilities(User $user): bool
    {
        return $user->can(self::PARSE_TEMPLATES_PERMISSION) || $user->can(self::PHP_TRANSLATION_FILES_PERMISSION);
    }

    protected function createSettingsModel(): ?Model
    {
        return new Settings();
    }

    public function getSettingsResponse(): mixed
    {
        return Craft::$app->getResponse()->redirect(UrlHelper::cpUrl('translations-admin/plugin-settings'));
    }

    public function getReadOnlySettingsResponse(): mixed
    {
        return $this->getSettingsResponse();
    }

    /**
     * Returns whether the missing translations can be added to the database in the current request.
     */
    private function canAddMissingTranslations(): bool
    {
        if (!$this->settings->addMissingTranslations) {
            return false;
        }

        return !$this->settings->addMissingSiteRequestOnly || (Craft::$app->has('request', true) && Craft::$app->getRequest()->getIsSiteRequest());
    }

    private function initDbMessages()
    {
        /** @var I18N $i18n */
        $i18n = Craft::$app->getComponents(false)['i18n'];

        foreach ($this->settings->getCategories() as $category) {
            $i18n->translations[$category] = $this->dbMessageSourceConfig();
        }

        Craft::$app->setComponents(
            [
                'i18n' => $i18n,
            ]
        );

        // A queue worker (e.g. `craft queue/listen`) runs the jobs in one process: the translations a job loaded would be the
        // ones of the next jobs (e.g. their emails), without the translations saved since. Loaded again for each job, like
        // for a new request.
        Event::on(Queue::class, Queue::EVENT_BEFORE_EXEC, function() {
            $this->resetDbMessageSources();
        });
    }

    /**
     * The config of the message source of a category
     */
    private function dbMessageSourceConfig(): array
    {
        return [
            'class' => DbMessageSource::class,
            'sourceLanguage' => $this->settings->getSourceLanguage(),
            'forceTranslation' => true,
        ];
    }

    /**
     * Forgets the translations the message sources of the categories loaded: they're read from the database again when
     * they're used.
     *
     * @internal
     */
    public function resetDbMessageSources(): void
    {
        $i18n = Craft::$app->getI18n();
        foreach ($this->settings->getCategories() as $category) {
            // Created again from its config when it's used (see I18N::getMessageSource())
            if (($i18n->translations[$category] ?? null) instanceof DbMessageSource) {
                $i18n->translations[$category] = $this->dbMessageSourceConfig();
            }
        }
    }

    private function initPermissions()
    {
        Event::on(
            UserPermissions::class,
            UserPermissions::EVENT_REGISTER_PERMISSIONS,
            function(RegisterUserPermissionsEvent $event) {
                // Like Craft's permissions, each one allows its own actions (e.g. the import saves translations without "Save
                // translations"), in the categories and the languages of the user
                $event->permissions[] = [
                    'heading' => Craft::t('translations-admin', 'Translations admin'),
                    'permissions' => [
                        self::SAVE_TRANSLATIONS_PERMISSION => [
                            'label' => Craft::t('translations-admin', 'Save translations'),
                            'info' => Craft::t('translations-admin', 'Edit the translations on the messages page, in the languages the user can translate.'),
                        ],
                        self::SAVE_HTML_TRANSLATIONS_PERMISSION => [
                            'label' => Craft::t('translations-admin', 'Save HTML in translations'),
                            'info' => Craft::t('translations-admin', 'Without it, new or changed translations with HTML can’t be saved, pasted or imported.'),
                            'warning' => Craft::t('translations-admin', 'HTML in translations can change the site and the control panel (e.g. the instructions of the fields): only give it to trusted users.'),
                        ],
                        self::ADD_TRANSLATIONS_PERMISSION => [
                            'label' => Craft::t('translations-admin', 'Add messages'),
                            'info' => Craft::t('translations-admin', 'Add messages on the messages page, and paste messages with their translations.'),
                        ],
                        self::DELETE_TRANSLATIONS_PERMISSION => [
                            'label' => Craft::t('translations-admin', 'Delete messages'),
                            'info' => Craft::t('translations-admin', 'Delete messages and their translations on the messages page.'),
                        ],
                        self::EXPORT_TRANSLATIONS_PERMISSION => [
                            'label' => Craft::t('translations-admin', 'Export translations'),
                            'info' => Craft::t('translations-admin', 'Download the translations as CSV files.'),
                        ],
                        self::IMPORT_TRANSLATIONS_PERMISSION => [
                            'label' => Craft::t('translations-admin', 'Import translations'),
                            'info' => Craft::t('translations-admin', 'Import CSV files: adds their messages and replaces the translations.'),
                        ],
                        self::PARSE_TEMPLATES_PERMISSION => [
                            'label' => Craft::t('translations-admin', 'Parse templates'),
                            'info' => Craft::t('translations-admin', 'Add the missing messages of the templates, in the utilities.'),
                        ],
                        self::PHP_TRANSLATION_FILES_PERMISSION => [
                            'label' => Craft::t('translations-admin', 'Import and export PHP translation files'),
                            'info' => Craft::t('translations-admin', 'In the utilities: the import fills the empty translations, the export replaces the PHP files.'),
                        ],
                    ],
                ];

                // The translations of a language are only saved with its permission, whatever the sites of the language (their
                // translations are shared)
                $languagePermissions = [];
                foreach (LocaleHelper::getSiteLocales() as $locale) {
                    $languagePermissions[PermissionHelper::languagePermission($locale->id)] = [
                        'label' => Craft::t('translations-admin', 'Translate “{language}”', ['language' => $locale->getDisplayName(Craft::$app->language)]),
                    ];
                }
                // Like the sections of entries: the messages of a category are only seen and changed with its permission
                $categoryPermissions = [];
                foreach ($this->settings->getCategories() as $category) {
                    $categoryPermissions[PermissionHelper::categoryPermission($category)] = [
                        'label' => Craft::t('translations-admin', 'Access the “{category}” category', ['category' => $category]),
                    ];
                }
                $event->permissions[] = [
                    'heading' => Craft::t('translations-admin', 'Translations admin languages'),
                    'permissions' => $languagePermissions,
                ];
                $event->permissions[] = [
                    'heading' => Craft::t('translations-admin', 'Translations admin categories'),
                    'permissions' => $categoryPermissions,
                ];
            }
        );
    }

    private function initSiteUrls()
    {
        Event::on(
            UrlManager::class,
            UrlManager::EVENT_REGISTER_SITE_URL_RULES,
            static function(RegisterUrlRulesEvent $event) {
                $event->rules['translations-admin/utilities/missing'] = 'translations-admin/utilities/missing';
            }
        );
    }

    private function initCpUrls()
    {
        Event::on(
            UrlManager::class,
            UrlManager::EVENT_REGISTER_CP_URL_RULES,
            function(RegisterUrlRulesEvent $event) {
                $event->rules['translations-admin'] = 'translations-admin/messages/index';
                foreach ($this->settings->getCategories() as $category) {
                    // The category is a regex in the rule
                    $categoryPattern = preg_quote($category, '#');
                    $event->rules["translations-admin/<category:{$categoryPattern}>"] = 'translations-admin/messages/index';
                }
                $event->rules['translations-admin/export-messages'] = 'translations-admin/export/index';
                $event->rules['translations-admin/import-messages'] = 'translations-admin/import/index';
                $event->rules['translations-admin/translations-utilities'] = 'translations-admin/utilities/index';
                $event->rules['translations-admin/plugin-settings'] = 'translations-admin/settings/index';
            }
        );
    }

    private function initAddMissingTranslations()
    {
        Event::on(
            MessageSource::class,
            MessageSource::EVENT_MISSING_TRANSLATION,
            function(MissingTranslationEvent $event) {
                if (!$this->canAddMissingTranslations()) {
                    return;
                }

                // Not empty(): "0" is a message
                if ((string)$event->message === '') {
                    return;
                }

                if (!in_array($event->category, $this->settings->getCategories(), true)) {
                    return;
                }

                if ($this->settings->addMissingFromTemplatesOnly && !DbMessageSource::isTranslatedByTemplate()) {
                    return;
                }

                $excludedMessagePattern = $this->settings->getExcludedMessagePattern($event->message);
                if ($excludedMessagePattern !== null) {
                    Craft::info("Excluded translation message: {$event->message} because of message pattern {$excludedMessagePattern}", 'translations');
                    return;
                }

                $this->sourceMessage->getOrCreateSourceMessageId($event->category, $event->message, $created);

                // Added without a translation: the other GraphQL results don't change (and visits can add many messages)
                if ($created) {
                    $this->messages->invalidateStaticMessagesCaches();
                }
            }
        );
    }

    /**
     * The tools of the translations for Craft's MCP server, which Craft 5.12 added: nothing before
     */
    private function initMcp(): void
    {
        if (!class_exists(Mcp::class)) {
            return;
        }

        Event::on(Mcp::class, Mcp::EVENT_REGISTER_CAPABILITY_TYPES, function(RegisterComponentTypesEvent $event) {
            $event->types[] = TranslationsCapabilities::class;
        });
    }

    private function initGraphqlSupport()
    {
        // The GraphQL schema option of the `staticMessages` query
        Event::on(
            Gql::class,
            Gql::EVENT_REGISTER_GQL_SCHEMA_COMPONENTS,
            [StaticMessageResolver::class, 'registerSchemaComponent']
        );

        Event::on(
            Gql::class,
            Gql::EVENT_REGISTER_GQL_TYPES,
            function(RegisterGqlTypesEvent $event) {
                $event->types[] = StaticMessageInterface::class;
            }
        );

        Event::on(
            Gql::class,
            Gql::EVENT_REGISTER_GQL_QUERIES,
            function(RegisterGqlQueriesEvent $event) {
                // Only for the schemas with the option, like Craft's queries
                if (!GqlHelper::canSchema(StaticMessageResolver::SCHEMA_COMPONENT)) {
                    return;
                }
                $event->queries['staticMessages'] =
                    [
                        'type' => Type::listOf(StaticMessageInterface::getType()),
                        'args' => StaticMessageArguments::getArguments(),
                        'resolve' => StaticMessageResolver::class . '::resolve',
                    ];
            }
        );
    }
}
