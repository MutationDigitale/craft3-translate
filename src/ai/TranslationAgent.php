<?php

namespace mutation\translate\ai;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Promptable;

/**
 * Translates a batch of static messages from one language to another, as JSON (one translation per message ID).
 */
class TranslationAgent implements Agent, HasStructuredOutput
{
    use Promptable;

    public function __construct(
        private readonly string $sourceLanguage,
        private readonly string $targetLanguage,
        private readonly string $category,
    ) {}

    public function instructions(): string
    {
        return <<<INSTRUCTIONS
            You translate the static messages of a website (buttons, labels, notices and short texts of its templates, in the
            "{$this->category}" category) from {$this->sourceLanguage} to {$this->targetLanguage}.

            Rules:
            - Translate each text naturally and concisely, for the interface of a website, keeping its meaning and tone.
            - Keep every placeholder in braces exactly as it is (e.g. {name}, {count}): don't translate, rename or remove it.
            - Keep the ICU syntax (e.g. {count, plural, one{# item} other{# items}}): only translate the texts inside the
              branches, and use the plural categories of {$this->targetLanguage}.
            - Keep the HTML tags, the Markdown and the line breaks as they are, only translating the text around them.
            - Don't add quotes, explanations or notes.
            - Return one translation per text, with the same ID.
            INSTRUCTIONS;
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'translations' => $schema->array()->items($schema->object([
                'id' => $schema->integer()->required(),
                'translation' => $schema->string()->required(),
            ]))->required(),
        ];
    }
}
