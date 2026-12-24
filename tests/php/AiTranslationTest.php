<?php

use CraftCms\Cms\Ai\Ai as CraftAi;
use CraftCms\Cms\Ai\Settings as AiSettings;
use CraftCms\Cms\Queue\Enums\JobStatus;
use CraftCms\Cms\Queue\JobProgress;
use CraftCms\Cms\Support\Facades\Ai;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Queue;
use Laravel\Ai\AiServiceProvider;
use Laravel\Ai\Prompts\AgentPrompt;
use mutation\translate\ai\TranslationAgent;
use mutation\translate\jobs\TranslateWithAiJob;
use mutation\translate\services\AiTranslationService;
use mutation\translate\Translate;

beforeEach(function () {
    // An AI that adds "FR" to the texts, or returns its own translations
    $this->ai = new class
    {
        public int $calls = 0;

        /** @var array<string, string> By text */
        public array $translations = [];

        /** @var string[] The texts sent to the AI */
        public array $texts = [];

        /** Runs while the AI translates (e.g. someone saving a translation meanwhile) */
        public ?Closure $during = null;

        /** The error of the AI provider (e.g. a wrong API key) */
        public ?string $error = null;

        public function task(mixed ...$arguments): static
        {
            return $this;
        }

        public function prompt(mixed $agent, string $prompt, mixed ...$arguments): array
        {
            $this->calls++;
            if ($this->error !== null) {
                throw new RuntimeException($this->error);
            }
            $items = json_decode(substr($prompt, strpos($prompt, '[')), true);
            array_push($this->texts, ...array_column($items, 'text'));
            ($this->during)?->__invoke();

            return ['translations' => array_map(fn ($item) => [
                'id' => $item['id'],
                'translation' => $this->translations[$item['text']] ?? "FR {$item['text']}",
            ], $items)];
        }
    };
    Ai::swap($this->ai);
});

/**
 * Adds messages without a French translation, and returns their IDs
 *
 * @return int[]
 */
function addEmptyMessages(int $count): array
{
    return array_map(fn ($i) => addMessage("Message {$i}"), range(1, $count));
}

it('fills the empty translations', function () {
    $empty = addMessage('Home');
    $filled = addMessage('Contact', ['fr' => 'Nous joindre']);

    $result = app(AiTranslationService::class)->translate('site', null, '', ['fr']);

    expect($result)->toMatchArray(['translated' => 1, 'failed' => 0])
        ->and(translation($empty, 'fr'))->toBe('FR Home')
        ->and(translation($filled, 'fr'))->toBe('Nous joindre');
});

it('doesn’t save a translation that lost a placeholder or changed the HTML', function () {
    $placeholder = addMessage('Hello {name}');
    $html = addMessage('<a href="/contact">Contact</a>');
    $this->ai->translations = [
        'Hello {name}' => 'Bonjour',
        '<a href="/contact">Contact</a>' => '<a href="/contact" onclick="alert(1)">Contact</a>',
    ];

    $result = app(AiTranslationService::class)->translate('site', null, '', ['fr'], allowHtml: true);

    expect($result)->toMatchArray(['translated' => 0, 'failed' => 2])
        ->and(translation($placeholder, 'fr'))->toBeNull()
        ->and(translation($html, 'fr'))->toBeNull();
});

it('stops between batches and returns the remaining messages', function () {
    $ids = addEmptyMessages(AiTranslationService::BATCH_SIZE + 5);
    $translations = app(AiTranslationService::class);

    $first = $translations->translate('site', null, '', ['fr'], canContinue: fn () => false);
    expect($first['translated'])->toBe(AiTranslationService::BATCH_SIZE)
        ->and($first['remaining']['fr'])->toHaveCount(5);

    $next = $translations->translate('site', $first['remaining']['fr'], '', ['fr'], only: $first['remaining']);
    expect($next)->toMatchArray(['translated' => 5, 'remaining' => []])
        ->and(array_filter(array_map(fn ($id) => translation($id, 'fr'), $ids)))->toHaveCount(count($ids));
});

it('queues another job for the remaining messages, without trying the failed ones again', function () {
    Queue::fake();
    $ids = addEmptyMessages(AiTranslationService::BATCH_SIZE * 2 + 5);
    $this->ai->translations = ['Message 1' => ''];

    $job = new TranslateWithAiJob('site', null, '', ['fr']);
    // One batch for each job
    $job->timeout = AiTranslationService::TIMEOUT;
    $runs = 0;
    while ($job !== null && $runs++ < 10) {
        $job->handle(app(AiTranslationService::class));
        $queued = Queue::pushed(TranslateWithAiJob::class)->last();
        $job = $queued !== $job && $queued?->remaining !== null && $queued->done > $job->done ? $queued : null;
    }

    expect($runs)->toBe(3)
        ->and($this->ai->calls)->toBe(3)
        ->and(translation($ids[0], 'fr'))->toBeNull()
        ->and(array_filter(array_map(fn ($id) => translation($id, 'fr'), $ids)))->toHaveCount(count($ids) - 1);
});

it('queues the jobs for the remaining messages with a queue running them right away', function () {
    // The tests' queue is `sync`
    $ids = addEmptyMessages(AiTranslationService::BATCH_SIZE * 2 + 5);
    $job = new TranslateWithAiJob('site', null, '', ['fr']);
    // One batch for each job
    $job->timeout = AiTranslationService::TIMEOUT;

    expect(TranslateWithAiJob::dispatchTracked($job))->toBeNull()
        ->and($this->ai->calls)->toBe(3)
        ->and(array_filter(array_map(fn ($id) => translation($id, 'fr'), $ids)))->toHaveCount(count($ids));
});

it('fails with the error of the AI provider when nothing is saved, rather than being done', function () {
    addEmptyMessages(2);
    $this->ai->error = 'Invalid API key';

    expect(fn () => (new TranslateWithAiJob('site', null, '', ['fr']))->handle(app(AiTranslationService::class)))
        ->toThrow(RuntimeException::class, 'Invalid API key');

    // Or because none of its translations were valid
    $this->ai->error = null;
    $this->ai->translations = ['Message 1' => '', 'Message 2' => ''];
    expect(fn () => (new TranslateWithAiJob('site', null, '', ['fr']))->handle(app(AiTranslationService::class)))
        ->toThrow(RuntimeException::class, 'None of the AI’s translations could be saved');

    // Done when some are saved
    $this->ai->translations = ['Message 1' => ''];
    (new TranslateWithAiJob('site', null, '', ['fr']))->handle(app(AiTranslationService::class));
    expect(translation(Translate::getInstance()->sourceMessage->getSourceMessageId('site', 'Message 2'), 'fr'))->toBe('FR Message 2');
});

it('follows the jobs of a worker from the ID of the first one', function () {
    config()->set('queue.default', 'database');
    addEmptyMessages(AiTranslationService::BATCH_SIZE * 2 + 5);
    $job = new TranslateWithAiJob('site', null, '', ['fr']);
    // One batch for each job
    $job->timeout = AiTranslationService::TIMEOUT;
    $first = TranslateWithAiJob::dispatchTracked($job);

    $this->artisan('queue:work --once');
    $second = TranslateWithAiJob::currentUid($first);
    $this->artisan('queue:work --once');
    $third = TranslateWithAiJob::currentUid($first);

    expect($this->ai->calls)->toBe(2)
        ->and(array_unique([$first, $second, $third]))->toHaveCount(3)
        // Waiting for the worker
        ->and(app(JobProgress::class)->getProgress($third)?->status)->toBe(JobStatus::Pending);
});

it('follows the jobs from the ID of the first one', function () {
    cache()->put('translations-admin:ai-job-next:a', 'b');
    cache()->put('translations-admin:ai-job-next:b', 'c');

    expect(TranslateWithAiJob::currentUid('a'))->toBe('c')
        ->and(TranslateWithAiJob::currentUid('x'))->toBe('x');
});

it('only lets the AI change the texts of some attributes with the HTML permission', function () {
    $alt = addMessage('<img src="/logo.png" alt="Logo">');
    $src = addMessage('<img src="/home.png" alt="Home">');
    $this->ai->translations = [
        '<img src="/logo.png" alt="Logo">' => '<img src="/logo.png" alt="Logo FR">',
        '<img src="/home.png" alt="Home">' => '<img src="/accueil.png" alt="Accueil">',
    ];

    $result = app(AiTranslationService::class)->translate('site', null, '', ['fr'], allowHtml: true);

    expect($result)->toMatchArray(['translated' => 1, 'failed' => 1])
        ->and(translation($alt, 'fr'))->toBe('<img src="/logo.png" alt="Logo FR">')
        ->and(translation($src, 'fr'))->toBeNull();
});

it('keeps the HTML exactly without the HTML permission', function () {
    $alt = addMessage('<img src="/logo.png" alt="Logo">');
    $text = addMessage('<b>Home</b>');
    $this->ai->translations = [
        '<img src="/logo.png" alt="Logo">' => '<img src="/logo.png" alt="Logo FR">',
        '<b>Home</b>' => '<b>Accueil</b>',
    ];

    $result = app(AiTranslationService::class)->translate('site', null, '', ['fr']);

    expect($result)->toMatchArray(['translated' => 1, 'failed' => 1])
        ->and(translation($alt, 'fr'))->toBeNull()
        ->and(translation($text, 'fr'))->toBe('<b>Accueil</b>');
});

it('doesn’t save a translation that adds HTML to a text without HTML', function () {
    $id = addMessage('Home');
    $this->ai->translations = ['Home' => '<img src=x onerror="alert(1)">'];

    $result = app(AiTranslationService::class)->translate('site', null, '', ['fr'], allowHtml: true);

    expect($result)->toMatchArray(['translated' => 0, 'failed' => 1])
        ->and(translation($id, 'fr'))->toBeNull();
});

it('doesn’t save a translation that lost the HTML of its text', function (bool $allowHtml) {
    $link = addMessage('Read our <a href="/privacy">policy</a>');
    $escaped = addMessage('<b>Sale</b>');
    $this->ai->translations = [
        'Read our <a href="/privacy">policy</a>' => 'Lisez notre politique',
        '<b>Sale</b>' => '&lt;b&gt;Solde&lt;/b&gt;',
    ];

    $result = app(AiTranslationService::class)->translate('site', null, '', ['fr'], allowHtml: $allowHtml);

    expect($result)->toMatchArray(['translated' => 0, 'failed' => 2])
        ->and(translation($link, 'fr'))->toBeNull()
        ->and(translation($escaped, 'fr'))->toBeNull();
})->with([true, false]);

it('doesn’t save a translation whose ICU syntax is invalid', function (string $translation) {
    $text = '{count, plural, one{# item} other{# items}}';
    $id = addMessage($text);
    $this->ai->translations = [$text => $translation];

    $result = app(AiTranslationService::class)->translate('site', null, '', ['fr']);

    expect($result)->toMatchArray(['translated' => 0, 'failed' => 1])
        ->and(translation($id, 'fr'))->toBeNull();
})->with([
    'missing brace' => '{count, plural, one{# article} other{# articles}',
    'translated keywords' => '{count, plural, un{# article} autre{# articles}}',
    'missing branch' => '{count, plural, one{# article}}',
]);

it('keeps the placeholders, also in the plural branches', function () {
    $kept = addMessage('Hello {name}');
    $renamed = addMessage('Bye {name}');
    $plural = addMessage('{count, plural, one{# item for {name}} other{# items}}');
    $this->ai->translations = [
        'Hello {name}' => 'Bonjour {name}',
        'Bye {name}' => 'Au revoir {nom}',
        '{count, plural, one{# item for {name}} other{# items}}' => '{count, plural, one{# article pour {name}} other{# articles}}',
    ];

    $result = app(AiTranslationService::class)->translate('site', null, '', ['fr']);

    expect($result)->toMatchArray(['translated' => 2, 'failed' => 1])
        ->and(translation($kept, 'fr'))->toBe('Bonjour {name}')
        ->and(translation($renamed, 'fr'))->toBeNull()
        ->and(translation($plural, 'fr'))->toBe('{count, plural, one{# article pour {name}} other{# articles}}');
});

it('doubles an apostrophe before a placeholder, so it isn’t quoted', function () {
    $placeholder = addMessage('Welcome to {site}');
    $quoted = addMessage("Type '{name}' for {name}");
    $this->ai->translations = [
        'Welcome to {site}' => "Bienvenue à l'{site}",
        "Type '{name}' for {name}" => "Tapez '{name}' pour {name}",
    ];

    app(AiTranslationService::class)->translate('site', null, '', ['fr']);

    expect(translation($placeholder, 'fr'))->toBe("Bienvenue à l''{site}")
        // The text quotes a placeholder itself: kept as it is
        ->and(translation($quoted, 'fr'))->toBe("Tapez '{name}' pour {name}")
        ->and(\CraftCms\Cms\t('Welcome to {site}', ['site' => 'Acme'], 'site', 'fr'))->toBe("Bienvenue à l'Acme");
});

it('doesn’t replace the translations filled while the AI translates them', function () {
    $id = addMessage('Home');
    $this->ai->during = fn () => Translate::getInstance()->messages->saveTranslations(['fr' => [$id => 'Accueil (humain)']]);

    $result = app(AiTranslationService::class)->translate('site', null, '', ['fr']);

    expect($result)->toMatchArray(['translated' => 0, 'failed' => 0])
        ->and(translation($id, 'fr'))->toBe('Accueil (humain)');
});

it('replaces the existing translations when asked to', function () {
    $id = addMessage('Home', ['fr' => 'Maison']);

    $translations = app(AiTranslationService::class);

    expect($translations->countTranslations('site', null, '', ['fr']))->toBe(0)
        ->and($translations->countTranslations('site', null, '', ['fr'], overwrite: true))->toBe(1)
        ->and($translations->translate('site', null, '', ['fr'], overwrite: true)['translated'])->toBe(1)
        ->and(translation($id, 'fr'))->toBe('FR Home');
});

it('translates the messages themselves, or the translations of a site language', function () {
    $translated = addMessage('Home', ['fr' => 'Accueil']);
    $untranslated = addMessage('Contact');
    $translations = app(AiTranslationService::class);

    $translations->translate('site', null, 'fr', ['fr', 'fr-CA']);

    // Only the messages translated in the source language, not to the source language itself
    expect($this->ai->texts)->toBe(['Accueil'])
        ->and(translation($translated, 'fr-CA'))->toBe('FR Accueil')
        ->and(translation($untranslated, 'fr-CA'))->toBeNull();

    $this->ai->texts = [];
    $translations->translate('site', null, '', ['fr-CA']);

    expect($this->ai->texts)->toBe(['Contact'])
        ->and(translation($untranslated, 'fr-CA'))->toBe('FR Contact');
});

it('only translates the selected messages', function () {
    $selected = addMessage('Home');
    $other = addMessage('Contact');

    app(AiTranslationService::class)->translate('site', [$selected], '', ['fr']);

    expect(translation($selected, 'fr'))->toBe('FR Home')
        ->and(translation($other, 'fr'))->toBeNull();
});

it('translates with the AI of Craft, from the source language to the target language', function () {
    // Craft's own service, with a provider that isn't called: the responses are faked by laravel/ai (its service provider
    // isn't discovered in the tests)
    $this->app->register(AiServiceProvider::class);
    $this->app->forgetInstance(CraftAi::class);
    Ai::clearResolvedInstance(CraftAi::class);
    expect(AiTranslationService::isAvailable())->toBeFalse();
    config()->set('ai.providers', ['test' => ['driver' => 'openai', 'key' => 'test']]);
    app(AiSettings::class)->defaults = ['text' => ['provider' => 'test', 'model' => 'test-model']];
    expect(AiTranslationService::isAvailable())->toBeTrue();
    $id = addMessage('Home', ['fr' => 'Accueil']);
    TranslationAgent::fake([['translations' => [['id' => $id, 'translation' => 'Home page']]]]);

    $result = app(AiTranslationService::class)->translate('site', null, 'fr', ['en-US']);

    expect($result)->toMatchArray(['translated' => 1, 'failed' => 0, 'error' => null])
        ->and(translation($id, 'en-US'))->toBe('Home page');
    TranslationAgent::assertPrompted(fn (AgentPrompt $prompt) => str_contains($prompt->prompt, 'Accueil')
        && $prompt->timeout === AiTranslationService::TIMEOUT
        && str_contains($prompt->agent->instructions(), 'from French (fr) to English (United States) (en-US)')
        // The response read by the service
        && array_keys($prompt->agent->schema(new JsonSchemaTypeFactory)) === ['translations']);
});
