<?php

namespace mutation\translate\widgets;

use CraftCms\Cms\Dashboard\Widgets\Widget;
use CraftCms\Cms\Support\Url;
use Illuminate\Support\Facades\Gate;
use mutation\translate\helpers\LocaleHelper;
use mutation\translate\helpers\PermissionHelper;
use mutation\translate\Translate;
use Override;

use function CraftCms\Cms\t;

/**
 * The number of empty translations by category and language, linked to the messages of the category with the empty ones in
 * the language.
 */
class MissingTranslationsWidget extends Widget
{
    #[Override]
    public static function displayName(): string
    {
        return t('Missing translations', category: 'translations-admin');
    }

    #[Override]
    public static function icon(): string
    {
        return 'language';
    }

    #[Override]
    public static function isSelectable(): bool
    {
        return Gate::check(Translate::ACCESS_PLUGIN_PERMISSION) && parent::isSelectable();
    }

    #[Override]
    protected static function allowMultipleInstances(): bool
    {
        return false;
    }

    #[Override]
    public function component(): ?string
    {
        return 'craft:html-widget';
    }

    /** @return array{html: string} */
    #[Override]
    public function props(): array
    {
        return ['html' => $this->html()];
    }

    private function html(): string
    {
        if (! Gate::check(Translate::ACCESS_PLUGIN_PERMISSION)) {
            return $this->paragraph(t('You aren’t allowed to access the translations.', category: 'translations-admin'));
        }

        $categories = PermissionHelper::accessibleCategories(Translate::getInstance()->settings->getCategories());
        if ($categories === []) {
            return $this->paragraph(t('You aren’t allowed to access any translations category.', category: 'translations-admin'));
        }

        $locales = LocaleHelper::getSiteLocales();
        $counts = Translate::getInstance()->sourceMessage->getEmptyCounts($categories, array_map(fn ($locale) => $locale->id, $locales));

        if (array_sum(array_map('array_sum', $counts)) === 0) {
            return $this->paragraph(t('All the messages are translated.', category: 'translations-admin'));
        }

        $e = fn (string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $appLocale = app()->getLocale();

        $html = '<style>'
            .'.ta-missing{width:100%;border-collapse:collapse;font-size:13px}'
            .'.ta-missing th,.ta-missing td{padding:4px 6px;text-align:end;border-block-end:1px solid var(--c-border-subtle,#e5e7eb)}'
            .'.ta-missing th:first-child,.ta-missing td:first-child{text-align:start}'
            .'.ta-missing thead th{font-weight:500;color:var(--c-text-quiet,#6b7280)}'
            .'.ta-missing tbody tr:last-child td,.ta-missing tbody tr:last-child th{border-block-end:0}'
            .'.ta-missing__none{color:var(--c-text-quiet,#9ca3af)}'
            .'.ta-missing-wrap{overflow-x:auto}'
            .'</style>';
        $html .= '<div class="ta-missing-wrap"><table class="ta-missing"><thead><tr><th scope="col">'.$e(t('Category', category: 'translations-admin')).'</th>';
        foreach ($locales as $locale) {
            $html .= '<th scope="col"><abbr title="'.$e($locale->getDisplayName($appLocale)).'">'.$e($locale->id).'</abbr></th>';
        }
        $html .= '</tr></thead><tbody>';
        foreach ($categories as $category) {
            $html .= '<tr><th scope="row">'.$e($category).'</th>';
            foreach ($locales as $locale) {
                $count = $counts[$category][$locale->id] ?? 0;
                if ($count === 0) {
                    $html .= '<td class="ta-missing__none">0</td>';

                    continue;
                }
                $url = Url::cpUrl('translations-admin/'.implode('/', array_map('rawurlencode', explode('/', $category))), ['empty' => $locale->id]);
                $label = t('{count, plural, =1{# empty translation} other{# empty translations}} in {language} ({category})', [
                    'count' => $count,
                    'language' => $locale->getDisplayName($appLocale),
                    'category' => $category,
                ], 'translations-admin');
                $html .= '<td><a href="'.$e($url).'" aria-label="'.$e($label).'">'.$e(number_format($count)).'</a></td>';
            }
            $html .= '</tr>';
        }

        return $html.'</tbody></table></div>';
    }

    private function paragraph(string $text): string
    {
        return '<p>'.htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'</p>';
    }
}
