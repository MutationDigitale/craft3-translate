<?php

namespace mutation\translate;

use Craft;
use craft\base\Model;
use craft\base\Plugin;
use craft\elements\User;
use craft\events\RegisterGqlQueriesEvent;
use craft\events\RegisterGqlTypesEvent;
use craft\events\RegisterUrlRulesEvent;
use craft\events\RegisterUserPermissionsEvent;
use craft\helpers\UrlHelper;
use craft\i18n\I18N;
use craft\services\Gql;
use craft\services\UserPermissions;
use craft\web\UrlManager;
use GraphQL\Type\Definition\Type;
use mutation\translate\arguments\StaticMessageArguments;
use mutation\translate\interfaces\StaticMessageInterface;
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
    public const ADD_TRANSLATIONS_PERMISSION = 'addTranslations';
    public const DELETE_TRANSLATIONS_PERMISSION = 'deleteTranslations';
    public const EXPORT_TRANSLATIONS_PERMISSION = 'exportTranslations';
    public const IMPORT_TRANSLATIONS_PERMISSION = 'importTranslations';
    public const TRANSLATIONS_UTILITIES_PERMISSION = 'translationsUtilities';
    public const CHANGE_TRANSLATIONS_SETTINGS_PERMISSION = 'changeTranslationsSettings';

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
            if ($currentUser->can(self::TRANSLATIONS_UTILITIES_PERMISSION)) {
                $item['subnav']['utilities'] = [
                    'label' => Craft::t('translations-admin', 'Utilities'),
                    'url' => 'translations-admin/translations-utilities',
                ];
            }
            if ($currentUser->can(self::CHANGE_TRANSLATIONS_SETTINGS_PERMISSION)) {
                $item['subnav']['settings'] = ['label' => Craft::t('translations-admin', 'Settings'), 'url' => 'translations-admin/plugin-settings'];
            }
        }

        return $item;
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
            $i18n->translations[$category] = [
                'class' => DbMessageSource::class,
                'sourceLanguage' => $this->settings->getSourceLanguage(),
                'forceTranslation' => true,
            ];
        }

        Craft::$app->setComponents(
            [
                'i18n' => $i18n,
            ]
        );
    }

    private function initPermissions()
    {
        Event::on(
            UserPermissions::class,
            UserPermissions::EVENT_REGISTER_PERMISSIONS,
            function(RegisterUserPermissionsEvent $event) {
                $event->permissions[] = [
                    'heading' => Craft::t('translations-admin', 'Translations admin'),
                    'permissions' => [
                        self::SAVE_TRANSLATIONS_PERMISSION => [
                            'label' => Craft::t('translations-admin', 'Save translations'),
                        ],
                        self::ADD_TRANSLATIONS_PERMISSION => [
                            'label' => Craft::t('translations-admin', 'Add translations'),
                        ],
                        self::DELETE_TRANSLATIONS_PERMISSION => [
                            'label' => Craft::t('translations-admin', 'Delete translations'),
                        ],
                        self::EXPORT_TRANSLATIONS_PERMISSION => [
                            'label' => Craft::t('translations-admin', 'Export translations'),
                        ],
                        self::IMPORT_TRANSLATIONS_PERMISSION => [
                            'label' => Craft::t('translations-admin', 'Import translations'),
                        ],
                        self::TRANSLATIONS_UTILITIES_PERMISSION => [
                            'label' => Craft::t('translations-admin', 'Use translations utilities'),
                        ],
                        self::CHANGE_TRANSLATIONS_SETTINGS_PERMISSION => [
                            'label' => Craft::t('translations-admin', 'Change translations settings'),
                        ],
                    ],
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

    private function initGraphqlSupport()
    {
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
