<?php

namespace mutation\translate\controllers;

use CraftCms\Cms\Cp\Data\ActionItem;
use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Support\Url;
use Illuminate\Http\Request;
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
    protected function cpPage(string $page, string $title, string $subnavItem, array $props = []): CpScreenResponse
    {
        $pluginName = $this->settings->pluginName;

        return new CpScreenResponse()
            ->title($title)
            ->docTitle("{$pluginName} - {$title}")
            ->crumbs([
                new ActionItem()->label($pluginName)->href(Url::cpUrl('translations-admin')),
                new ActionItem()->label($title),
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
}
