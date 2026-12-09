<?php

namespace mutation\translate\controllers;

use CraftCms\Cms\Cp\Data\ActionItem;
use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Queue\Enums\JobStatus;
use CraftCms\Cms\Queue\JobProgress;
use CraftCms\Cms\Support\Url;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use mutation\translate\helpers\LocaleHelper;
use mutation\translate\helpers\PermissionHelper;
use mutation\translate\jobs\TranslateWithAiJob;
use mutation\translate\models\Settings;
use Throwable;

use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\t;

/**
 * Base controller for the plugin control panel pages and actions
 */
abstract class Controller
{
    use RespondsWithFlash;

    /** How long the owner of a translation with AI is kept, to show its progress (see aiJobs()) */
    private const int AI_JOB_OWNER_DAYS = 7;

    public function __construct(
        protected readonly Settings $settings,
    ) {}

    /**
     * Returns a control panel screen rendered by one of the plugin's Inertia pages (see `assets/cp.js`), with the plugin
     * breadcrumbs and subnav: it's opened without reloading the control panel, unlike a Twig template.
     *
     * @param  array<string, mixed>  $props
     * @param  ActionItem[]  $crumbs  Crumbs after the page's one (e.g. the category menu of the messages page)
     */
    protected function cpPage(string $page, string $title, string $subnavItem, array $props = [], array $crumbs = []): CpScreenResponse
    {
        return $this->cpScreen($title, $subnavItem, $crumbs)
            ->inertiaPage("translations-admin/{$page}", ['title' => $title, ...$props]);
    }

    /**
     * Returns a control panel screen with the plugin's title, breadcrumbs and subnav.
     *
     * @param  ActionItem[]  $crumbs  Crumbs after the page's one
     */
    protected function cpScreen(string $title, string $subnavItem, array $crumbs = []): CpScreenResponse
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
            ->selectedSubnavItem($subnavItem);
    }

    /**
     * Returns the categories of the settings the current user can access (see the category permissions).
     *
     * @return string[]
     */
    protected function accessibleCategories(): array
    {
        return PermissionHelper::accessibleCategories($this->settings->getCategories());
    }

    /**
     * Returns the categories formatted as select options.
     */
    protected function getCategoryOptions(): array
    {
        return array_map(fn ($category) => [
            'value' => $category,
            'label' => $category,
        ], $this->accessibleCategories());
    }

    /**
     * Returns a category request param, making sure it is one of the categories in the settings.
     */
    protected function getRequiredCategoryParam(Request $request, string $name = 'category'): string
    {
        $category = $request->input($name);

        abort_if(
            ! is_string($category) || ! in_array($category, $this->accessibleCategories(), true),
            400,
            t('Invalid category.', category: 'translations-admin'),
        );

        return $category;
    }

    /**
     * Returns the categories of a request param (a list), making sure they're categories the user can access, in the order of
     * the settings. Without the param, all of them.
     *
     * @return string[]
     */
    protected function getCategoriesParam(Request $request, string $name = 'categories'): array
    {
        $accessible = $this->accessibleCategories();
        if (! $request->has($name)) {
            return $accessible;
        }
        $categories = $request->input($name);

        abort_if(
            ! self::isStringList($categories) || array_diff($categories, $accessible) !== [],
            400,
            t('Invalid category.', category: 'translations-admin'),
        );

        return array_values(array_intersect($accessible, $categories));
    }

    /**
     * Returns whether a request param is a non-empty list of strings (e.g. not `categories[0][]=…`, which `array_diff()`
     * can't compare).
     */
    protected static function isStringList(mixed $value): bool
    {
        return is_array($value) && $value !== [] && array_all($value, fn ($item) => is_string($item));
    }

    /**
     * Returns the languages of a request param (a list of site locale IDs), in the order of the sites. Without the param, all
     * of them.
     *
     * @return string[]
     */
    protected function getLanguagesParam(Request $request, string $name = 'languages'): array
    {
        $siteLocaleIds = LocaleHelper::getSiteLocaleIds();
        if (! $request->has($name)) {
            return $siteLocaleIds;
        }
        $languages = $request->input($name);

        abort_if(
            ! self::isStringList($languages) || array_diff($languages, $siteLocaleIds) !== [],
            400,
            'Invalid languages.',
        );

        return array_values(array_intersect($siteLocaleIds, $languages));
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
        // Only the languages the user can save translations in
        abort_if(PermissionHelper::savableLanguages($targets) !== $targets, 403, t('You aren’t allowed to save the translations of some of these languages.', category: 'translations-admin'));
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
     * Returns the response when a translation with AI failed in the request: with a queue that runs the jobs right away
     * (e.g. the sync queue), its error is the job's.
     */
    protected function aiFailedResponse(Throwable $e): JsonResponse
    {
        return new JsonResponse([
            'success' => false,
            'error' => t('The translation with AI failed: {error}', ['error' => $e->getMessage()], 'translations-admin'),
        ]);
    }

    /**
     * Returns the name of the language a translation with AI is made from, for its messages: the language, or the keys.
     */
    protected function aiSourceName(string $sourceLanguage): string
    {
        return (LocaleHelper::getSiteLocalesById()[$sourceLanguage] ?? null)?->getDisplayName(app()->getLocale())
            ?? t('the message (its key)', category: 'translations-admin');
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

    /**
     * Queues a translation with AI, and returns the ID of its progress (see {@see aiJobs()}), or null when it's unknown (e.g.
     * with a queue that isn't tracked by Craft).
     */
    protected function dispatchAiJob(TranslateWithAiJob $job): ?string
    {
        $uid = TranslateWithAiJob::dispatchTracked($job);
        if ($uid === null) {
            return null;
        }
        // Its progress is only shown to the user who queued it (see aiJobs())
        Cache::put(self::aiJobOwnerKey($uid), currentUser()?->getCraftUserId(), now()->addDays(self::AI_JOB_OWNER_DAYS));

        return $uid;
    }

    private static function aiJobOwnerKey(string $uid): string
    {
        return "translations-admin:ai-job-owner:{$uid}";
    }

    /**
     * Returns the progress of translations with AI, e.g. to show it and reload the translations once they're done: the
     * status (`pending`, `running`, `failed` or `done`), the progress (0-100), its label and the error. Only for the jobs the
     * user queued: the other ones (e.g. of another user or plugin) are `done`, like the unknown ones.
     */
    public function aiJobs(Request $request): JsonResponse
    {
        $uids = $request->query('uids');
        $uids = array_slice(array_filter(explode(',', is_string($uids) ? $uids : ''), fn ($uid) => preg_match('/^[\w-]{1,64}$/', $uid)), 0, 50);
        $progress = app(JobProgress::class);
        $userId = currentUser()?->getCraftUserId();

        $jobs = [];
        foreach ($uids as $uid) {
            // The job translating the messages now: a job queues another one for the remaining messages
            // Compared as strings: the Redis cache store gives back the numbers as strings
            $owner = Cache::get(self::aiJobOwnerKey($uid));
            $job = $userId !== null && is_scalar($owner) && (string) $owner === (string) $userId ? $progress->getProgress(TranslateWithAiJob::currentUid($uid)) : null;
            // Not found: done and removed (or cancelled), there's nothing more to wait for
            $status = match ($job?->status) {
                JobStatus::Pending, JobStatus::Delayed => 'pending',
                JobStatus::Reserved => 'running',
                JobStatus::Failed => 'failed',
                default => 'done',
            };
            $jobs[$uid] = [
                'status' => $status,
                'progress' => $status === 'done' ? 100 : (int) ($job->progress ?? 0),
                'label' => $status === 'running' ? $job?->label : null,
                'error' => $status === 'failed' ? ($job->error ?: null) : null,
            ];
        }

        return new JsonResponse(['jobs' => (object) $jobs]);
    }
}
