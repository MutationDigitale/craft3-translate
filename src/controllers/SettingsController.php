<?php

namespace mutation\translate\controllers;

use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Cp\Data\ActionItem;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Plugin\Plugins;
use CraftCms\Cms\Plugin\PluginSettingsUi;
use CraftCms\Cms\Support\Url;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use mutation\translate\models\Settings;
use mutation\translate\Translate;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\t;

/**
 * The settings page of the plugin, for the users with the "Change translations settings" permission (Craft's own plugin
 * settings page is only for admins).
 */
class SettingsController extends Controller
{
    public function __construct(
        Settings $settings,
        private readonly Translate $plugin,
        private readonly Plugins $plugins,
        private readonly GeneralConfig $generalConfig,
        private readonly PluginSettingsUi $settingsUi,
    ) {
        parent::__construct($settings);
    }

    public function index(): CpScreenResponse
    {
        $plugin = $this->plugin;
        $readOnly = ! $this->generalConfig->allowAdminChanges;
        $title = t('Settings', category: 'translations-admin');

        return new CpScreenResponse()
            ->title($title)
            ->docTitle("{$plugin->getSettings()->pluginName} - {$title}")
            ->crumbs([
                new ActionItem()->label($plugin->getSettings()->pluginName)->href(Url::cpUrl('translations-admin')),
                new ActionItem()->label($title),
            ])
            ->selectedSubnavItem('settings')
            ->redirectUrl('translations-admin/plugin-settings')
            ->ui($this->settingsUi->render($plugin, $readOnly), props: [
                'submit' => [
                    'method' => 'post',
                    'url' => Url::actionUrl('translations-admin/settings/save'),
                ],
                ...($readOnly ? [] : [
                    'refreshUrl' => Url::actionUrl('translations-admin/settings/render-ui'),
                ]),
            ]);
    }

    public function save(Request $request): Response
    {
        abort_unless($this->generalConfig->allowAdminChanges, 403, 'Administrative changes are disallowed in this environment.');

        // Only this plugin settings can be saved, regardless of the request params, and only the ones of the settings page:
        // the others (e.g. `templatePaths`, the folders the templates utility reads) are set in the config file
        $settings = $request->input('settings', []);
        abort_if(! is_array($settings), 400, 'Invalid settings.');
        $settings = Arr::only($settings, Settings::EDITABLE_SETTINGS);

        $plugin = $this->plugin;

        if (! $this->plugins->savePluginSettings($plugin, $settings)) {
            $errors = [];
            foreach ($plugin->getSettings()->errors()->getMessages() as $attribute => $messages) {
                $errors["settings.$attribute"] = $messages;
            }

            throw ValidationException::withMessages($errors);
        }

        return $this->asSuccess(t('Plugin settings saved.'), redirect: Url::cpUrl('translations-admin/plugin-settings'));
    }

    public function renderUi(Request $request): JsonResponse
    {
        $data = $request->validate([
            'values' => ['required', 'array'],
            'scope' => ['required', 'array', 'min:1'],
            'scope.0' => ['required', 'in:settings'],
            'scope.*' => ['string'],
        ]);

        return new JsonResponse([
            'ui' => $this->settingsUi->refresh($this->plugin, $data['values'], $data['scope']),
        ]);
    }
}
