<?php

namespace mutation\translate\services;

use Illuminate\Support\Facades\Log;
use IntlException;
use Yiisoft\Translator\IntlMessageFormatter;
use Yiisoft\Translator\MessageFormatterInterface;

/**
 * Formats the translations of the database like Craft (ICU), but an invalid translation (e.g. an unclosed brace, saved before
 * the translations were validated) is returned as it is instead of failing the page, like the Craft 5 versions.
 *
 * @internal
 */
class SafeMessageFormatter implements MessageFormatterInterface
{
    public function __construct(
        private readonly MessageFormatterInterface $formatter = new IntlMessageFormatter(),
    ) {}

    public function format(string $message, array $parameters, string $locale): string
    {
        try {
            return $this->formatter->format($message, $parameters, $locale);
        } catch (IntlException $e) {
            Log::warning("The \"{$message}\" translation ({$locale}) couldn't be formatted: {$e->getMessage()}");

            return $message;
        }
    }
}
