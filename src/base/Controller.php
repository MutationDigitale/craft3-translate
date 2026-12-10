<?php

namespace mutation\translate\base;

use Craft;
use craft\helpers\UrlHelper;
use mutation\translate\helpers\LocaleHelper;
use mutation\translate\helpers\PermissionHelper;
use mutation\translate\Translate;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\Response;

/**
 * Base controller for the plugin control panel pages
 */
abstract class Controller extends \craft\web\Controller
{
    public const ACCESS_PLUGIN_PERMISSION = 'accessPlugin-translations-admin';

    /**
     * Craft only checks the plugin access of the control panel pages, not of the action requests (`actions/...`).
     *
     * @inheritdoc
     */
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        $this->requirePermission(self::ACCESS_PLUGIN_PERMISSION);

        return true;
    }

    /**
     * Renders a control panel page with the plugin breadcrumbs and subnav.
     */
    protected function renderCpPage(string $template, string $title, string $uri, string $subnavItem, array $variables = []): Response
    {
        $pluginName = Translate::getInstance()->settings->pluginName;

        return $this->renderTemplate($template, array_merge([
            'title' => $title,
            'crumbs' => [
                [
                    'label' => $pluginName,
                    'url' => UrlHelper::cpUrl('translations-admin'),
                ],
                [
                    'label' => $title,
                    'url' => UrlHelper::cpUrl($uri),
                ],
            ],
            'docTitle' => "{$pluginName} - {$title}",
            'selectedSubnavItem' => $subnavItem,
        ], $variables));
    }

    /**
     * Returns the categories of the settings the user can access (see [[PermissionHelper::canAccessCategory()]]).
     *
     * @return string[]
     */
    protected function getAccessibleCategories(): array
    {
        return PermissionHelper::accessibleCategories(Translate::getInstance()->settings->getCategories());
    }

    /**
     * Returns the categories the user can access, formatted as select options.
     */
    protected function getCategoryOptions(): array
    {
        return array_map(fn($category) => [
            'value' => $category,
            'label' => $category,
        ], $this->getAccessibleCategories());
    }

    /**
     * Returns a category request param, making sure it is one of the categories in the settings, and that the user can
     * access it.
     *
     * @throws BadRequestHttpException
     * @throws ForbiddenHttpException
     */
    protected function getRequiredCategoryParam(string $name = 'category'): string
    {
        $category = $this->request->getRequiredParam($name);

        if (!is_string($category) || !in_array($category, Translate::getInstance()->settings->getCategories(), true)) {
            throw new BadRequestHttpException(Craft::t('translations-admin', 'Invalid category.'));
        }

        if (!PermissionHelper::canAccessCategory($category)) {
            throw new ForbiddenHttpException(Craft::t('translations-admin', 'You aren’t allowed to access the “{category}” category.', ['category' => $category]));
        }

        return $category;
    }

    /**
     * Returns the categories of a request param (a list of categories of the settings), in the order of the settings. Without
     * the param (or with `*`, all of them selected), all the categories the user can access, and none with an empty string
     * (none checked).
     *
     * @return string[]
     * @throws BadRequestHttpException
     */
    protected function getCategoriesParam(string $name = 'categories'): array
    {
        $accessible = $this->getAccessibleCategories();
        $categories = $this->request->getBodyParam($name);
        if ($categories === null || $categories === '*') {
            return $accessible;
        }
        // None checked
        if ($categories === '') {
            return [];
        }

        if (!self::isStringList($categories) || array_diff($categories, $accessible) !== []) {
            throw new BadRequestHttpException(Craft::t('translations-admin', 'Invalid category.'));
        }

        return array_values(array_intersect($accessible, $categories));
    }

    /**
     * Returns the languages of a request param (a list of site locale IDs), in the order of the sites. Without the param (or
     * with `*`, all of them selected), null, and none with an empty string (none checked).
     *
     * @return string[]|null
     * @throws BadRequestHttpException
     */
    protected function getLanguagesParam(string $name = 'languages'): ?array
    {
        $languages = $this->request->getBodyParam($name);
        if ($languages === null || $languages === '*') {
            return null;
        }
        // None checked
        if ($languages === '') {
            return [];
        }

        $siteLocaleIds = LocaleHelper::getSiteLocaleIds();
        if (!self::isStringList($languages) || array_diff($languages, $siteLocaleIds) !== []) {
            throw new BadRequestHttpException('Invalid languages.');
        }

        return array_values(array_intersect($siteLocaleIds, $languages));
    }

    /**
     * Returns whether a request param is a non-empty list of strings (e.g. not `categories[0][]=…`, which `array_diff()` can't
     * compare).
     */
    protected static function isStringList(mixed $value): bool
    {
        if (!is_array($value) || $value === []) {
            return false;
        }
        foreach ($value as $item) {
            if (!is_string($item)) {
                return false;
            }
        }

        return true;
    }
}
