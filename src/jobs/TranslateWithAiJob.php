<?php

namespace mutation\translate\jobs;

use CraftCms\Cms\Queue\Job;
use CraftCms\Cms\Support\Facades\I18N;
use Illuminate\Support\Facades\Log;
use mutation\translate\services\AiTranslationService;

/**
 * Translates messages with AI in the queue, with its progress in the control panel: a request would time out with many
 * messages (a few seconds for each batch).
 */
class TranslateWithAiJob extends Job
{
    /**
     * Long enough for a whole category with a local model
     */
    public int $timeout = 3600;

    /**
     * Not again when it fails: the translations saved before the failure are kept, and the next run only fills the
     * remaining empty ones
     */
    public int $tries = 1;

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

    protected function defaultDescription(): string
    {
        // Translated when it's shown, in the language of each user (like Craft's jobs)
        return I18N::prep('Translating the “{category}” messages with AI', ['category' => $this->category], 'translations-admin');
    }

    public function handle(AiTranslationService $translations): void
    {
        $result = $translations->translate(
            $this->category,
            $this->sourceMessageIds,
            $this->sourceLanguage,
            $this->targetLanguages,
            $this->overwrite,
            $this->allowHtml,
            function (int $done, int $total) {
                $this->setProgress($total > 0 ? (int) floor($done / $total * 100) : 100, I18N::prep('{done} of {total} translations', [
                    'done' => $done,
                    'total' => $total,
                ], 'translations-admin'));
            },
        );

        Log::info("AI translations of the \"{$this->category}\" category: {$result['translated']} saved, {$result['failed']} not translated.");
    }
}
