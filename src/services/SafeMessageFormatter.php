<?php

namespace mutation\translate\services;

use Closure;
use Illuminate\Support\Facades\Log;
use IntlException;
use Yiisoft\Translator\IntlMessageFormatter;
use Yiisoft\Translator\MessageFormatterInterface;

/**
 * Formats the messages of a category of the database like Craft (ICU), like the Craft 5 versions:
 *
 * - A message that isn't translated in any locale is formatted in the source language (the "Source Language" setting),
 *   e.g. its plurals and numbers. Craft would format it in the last locale it looked for a translation in (the app's
 *   fallback locale).
 * - An invalid translation (e.g. an unclosed brace) is returned as it is instead of failing the page.
 *
 * @internal
 */
class SafeMessageFormatter implements MessageFormatterInterface
{
    /**
     * @param  Closure(): string|null  $sourceLanguage  Returns the source language
     */
    public function __construct(
        private readonly ?string $category = null,
        private readonly ?DbMessageReader $reader = null,
        private readonly ?Closure $sourceLanguage = null,
        private readonly MessageFormatterInterface $formatter = new IntlMessageFormatter,
    ) {}

    public function format(string $message, array $parameters, string $locale): string
    {
        // Without parameters, the message is returned as it is (like Craft): no need to know its language
        if ($parameters !== [] && $this->isUntranslated($message, $locale)) {
            $locale = ($this->sourceLanguage)() ?: $locale;
        }

        try {
            return $this->formatter->format($message, $parameters, $locale);
        } catch (IntlException $e) {
            Log::warning("The \"{$message}\" translation ({$locale}) couldn't be formatted: {$e->getMessage()}");

            return $message;
        }
    }

    /**
     * Returns whether the formatted text is a message without a translation, and not a translation (the translator formats
     * both): it isn't in the database for the locale, nor one of its translations.
     */
    private function isUntranslated(string $message, string $locale): bool
    {
        if ($this->category === null || $this->reader === null || $this->sourceLanguage === null) {
            return false;
        }

        return $this->reader->getMessage($message, $this->category, $locale) === null
            && ! $this->reader->isTranslation($message, $this->category, $locale);
    }
}
