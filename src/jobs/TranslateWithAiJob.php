<?php

namespace mutation\translate\jobs;

use CraftCms\Cms\Queue\Job;
use CraftCms\Cms\Support\Facades\I18N;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use mutation\translate\services\AiTranslationService;
use RuntimeException;
use WeakMap;

use function CraftCms\Cms\t;

/**
 * Translates messages with AI in the queue, with its progress in the control panel: a request would time out with many
 * messages (a few seconds for each batch).
 *
 * Like Craft's batched jobs, a job stops before its timeout (Craft's default, shorter than the queue's `retry_after`) and
 * queues another one for the remaining messages: a longer job would be run again by another worker, and fail. The control
 * panel follows them with the ID of the first one (see {@see currentUid()}).
 */
class TranslateWithAiJob extends Job
{
    /**
     * @var WeakMap<object, true>|null The event dispatchers {@see dispatchTracked()} listens to (a new app has a new one)
     */
    private static ?WeakMap $listening = null;

    /**
     * @var array{job: self, uid: mixed}|null The job {@see dispatchTracked()} is queuing, and the ID of its progress
     */
    private static ?array $tracked = null;

    /**
     * How long the control panel can follow the jobs (see {@see currentUid()})
     */
    private const int TRACKING_DAYS = 7;

    /**
     * Not again when it fails: the translations saved before the failure are kept, and the next run only fills the
     * remaining empty ones
     */
    public int $tries = 1;

    /**
     * The messages the previous jobs didn't translate yet, by target language (null for the first job)
     *
     * @var array<string, int[]>|null
     */
    public ?array $remaining = null;

    /**
     * The progress of the previous jobs, to show the progress of the whole translation
     */
    public int $done = 0;

    public int $total = 0;

    public int $translated = 0;

    public int $failed = 0;

    /**
     * The last error of the AI provider, of this job or the previous ones
     */
    public ?string $error = null;

    /**
     * @param  int[]|null  $sourceMessageIds  The messages to translate, or null for all the messages of the category
     * @param  string[]  $targetLanguages
     */
    public function __construct(
        public string $category,
        public ?array $sourceMessageIds,
        public string $sourceLanguage,
        public array $targetLanguages,
        public bool $overwrite = false,
        public bool $allowHtml = false,
    ) {
        parent::__construct();
    }

    /**
     * Queues a job, and returns the ID of its progress (the UUID of its payload, see Craft's StoreJob listener), or null
     */
    public static function dispatchTracked(self $job): ?string
    {
        // One listener for the process: one per dispatch would pile up with Octane or a queue worker, and run for every job
        $events = Event::getFacadeRoot();
        self::$listening ??= new WeakMap;
        if (! isset(self::$listening[$events])) {
            self::$listening[$events] = true;
            Event::listen(JobQueued::class, function (JobQueued $event) {
                if (self::$tracked !== null && $event->job === self::$tracked['job']) {
                    self::$tracked['uid'] = $event->payload()['uuid'] ?? null;
                }
            });
        }

        self::$tracked = ['job' => $job, 'uid' => null];
        try {
            dispatch($job);
            $uid = self::$tracked['uid'];
        } finally {
            self::$tracked = null;
        }

        return is_string($uid) ? $uid : null;
    }

    /**
     * Returns the ID of the job translating the messages now, from the ID of the first one
     */
    public static function currentUid(string $uid): string
    {
        // A limit, in case of a loop
        for ($i = 0; $i < 1000 && is_string($next = Cache::get(self::nextUidKey($uid))); $i++) {
            $uid = $next;
        }

        return $uid;
    }

    private static function nextUidKey(string $uid): string
    {
        return "translations-admin:ai-job-next:{$uid}";
    }

    protected function defaultDescription(): string
    {
        // Translated when it's shown, in the language of each user (like Craft's jobs)
        return I18N::prep('Translating the “{category}” messages with AI', ['category' => $this->category], 'translations-admin');
    }

    public function handle(AiTranslationService $translations): void
    {
        $start = microtime(true);
        $first = $this->remaining === null;

        $result = $translations->translate(
            $this->category,
            $first ? $this->sourceMessageIds : array_values(array_unique(array_merge(...array_values($this->remaining)))),
            $this->sourceLanguage,
            $first ? $this->targetLanguages : array_keys($this->remaining),
            $this->overwrite,
            $this->allowHtml,
            function (int $done, int $total) use ($first) {
                if ($first) {
                    $this->total = $total;
                }
                $done += $this->done;
                $this->setProgress($this->total > 0 ? (int) floor(min($done / $this->total, 1) * 100) : 100, I18N::prep('{done} of {total} translations', [
                    'done' => min($done, $this->total),
                    'total' => $this->total,
                ], 'translations-admin'));
            },
            // Not a batch that could end after the timeout of the job, or after it was cancelled
            fn () => microtime(true) - $start + AiTranslationService::TIMEOUT < $this->timeout && $this->shouldStillRun(),
            $this->remaining,
        );

        $this->translated += $result['translated'];
        $this->failed += $result['failed'];
        $this->error = $result['error'] ?? $this->error;

        if ($result['remaining'] !== [] && $this->shouldStillRun()) {
            $this->queueNext($result['remaining'], $this->total - array_sum(array_map('count', $result['remaining'])));

            return;
        }

        Log::info("AI translations of the \"{$this->category}\" category: {$this->translated} saved, {$this->failed} not translated.");

        // Failed, with the reason, rather than done when nothing was saved (e.g. a wrong API key or a stopped provider)
        if ($this->translated === 0 && $this->failed > 0) {
            throw new RuntimeException($this->error ?? t('None of the AI’s translations could be saved: they were empty, or changed the placeholders or the HTML of the texts.', category: 'translations-admin'));
        }
    }

    /**
     * Queues the job translating the remaining messages, followed by the control panel
     *
     * @param  array<string, int[]>  $remaining
     */
    private function queueNext(array $remaining, int $done): void
    {
        $next = clone $this;
        $next->job = null;
        $next->remaining = $remaining;
        $next->done = $done;

        $uid = $this->job?->uuid();
        $nextUid = self::dispatchTracked($next);
        if ($uid !== null && $nextUid !== null) {
            Cache::put(self::nextUidKey($uid), $nextUid, now()->addDays(self::TRACKING_DAYS));
        }
    }
}
