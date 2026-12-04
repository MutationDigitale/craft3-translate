<?php

namespace mutation\translate\controllers;

use CraftCms\Cms\Cp\Data\ActionItem;
use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Support\Url;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use mutation\translate\helpers\LocaleHelper;
use mutation\translate\models\Settings;

use function CraftCms\Cms\t;

/**
 * Base controller for the plugin control panel pages and actions
 */
abstract class Controller
{
    use RespondsWithFlash;

    public function __construct(
        protected readonly Settings $settings,
    ) {}

    /**
     * Returns a control panel screen rendered by one of the plugin's Inertia pages (see `assets/cp.js`), with the plugin
     * breadcrumbs and subnav: it's opened without reloading the control panel, unlike a Twig template.
     *
     * @param  array<string, mixed>  $props
     */
    /**
     * @param  ActionItem[]  $crumbs  Crumbs after the page's one (e.g. the category menu of the messages page)
     */
    protected function cpPage(string $page, string $title, string $subnavItem, array $props = [], array $crumbs = []): CpScreenResponse
    {
        $pluginName = $this->settings->pluginName;

        return new CpScreenResponse()
            ->title($title)
            ->docTitle("{$pluginName} - {$title}")
            ->crumbs([
                new ActionItem()->label($pluginName)->href(Url::cpUrl('translations-admin')),
                new ActionItem()->label($title),
                ...$crumbs,
            ])
            ->selectedSubnavItem($subnavItem)
            ->inertiaPage("translations-admin/{$page}", ['title' => $title, ...$props]);
    }

    /**
     * Returns the categories formatted as select options.
     */
    protected function getCategoryOptions(): array
    {
        return array_map(fn ($category) => [
            'value' => $category,
            'label' => $category,
        ], $this->settings->getCategories());
    }

    /**
     * Returns a category request param, making sure it is one of the categories in the settings.
     */
    protected function getRequiredCategoryParam(Request $request, string $name = 'category'): string
    {
        $category = $request->input($name);

        abort_if(
            ! is_string($category) || ! in_array($category, $this->settings->getCategories(), true),
            400,
            t('Invalid category.', category: 'translations-admin'),
        );

        return $category;
    }

    /**
     * Returns the source and target languages of a translation with AI, validated: a site locale ID or '' (the messages
     * themselves) for the source, and other site locale IDs for the targets.
     *
     * @return array{0: string, 1: string[]}
     */
    protected function getAiLanguagesParams(Request $request): array
    {
        $localeIds = LocaleHelper::getSiteLocaleIds();
        // An empty string is null here (ConvertEmptyStringsToNull)
        $source = $request->input('sourceLanguage') ?? '';
        $targets = $request->input('targetLanguages', []);

        abort_if(! is_string($source) || ($source !== '' && ! in_array($source, $localeIds, true)), 400, 'Invalid source language.');
        abort_if(! is_array($targets), 400, 'Invalid target languages.');
        $targets = array_values(array_unique(array_filter($targets, fn ($target) => is_string($target) && $target !== $source && in_array($target, $localeIds, true))));
        abort_if($targets === [], 400, t('Choose at least one language to translate to.', category: 'translations-admin'));

        return [$source, $targets];
    }

    /**
     * Returns the response when no AI provider can be used for the plugin's task.
     */
    protected function aiUnavailableResponse(): JsonResponse
    {
        return new JsonResponse([
            'success' => false,
            'error' => t('No AI provider is available for translating: choose one in Settings → AI.', category: 'translations-admin'),
        ]);
    }

    /**
     * Returns the name of the language a translation with AI is made from, for its messages: the language, or the keys.
     */
    protected function aiSourceName(string $sourceLanguage): string
    {
        foreach (LocaleHelper::getSiteLocales() as $locale) {
            if ($locale->id === $sourceLanguage) {
                return $locale->getDisplayName(app()->getLocale());
            }
        }

        return t('the message (its key)', category: 'translations-admin');
    }

    /**
     * Returns a hint to add to "Nothing to translate" with a source language: its translations are often empty, the
     * messages themselves being in that language.
     */
    protected function aiSourceHint(string $sourceLanguage): string
    {
        return $sourceLanguage === ''
            ? ''
            : ' '.t('To translate from the messages themselves, choose “The message (its key)”.', category: 'translations-admin');
    }
}
