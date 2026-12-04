<?php

namespace mutation\translate\helpers;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;
use mutation\translate\Translate;

/**
 * The HTML in the translations: a translation is output as HTML in some places (e.g. the instructions of the fields in the
 * control panel, or the templates outputting it raw), so only the users allowed to save HTML can save it.
 *
 * @internal
 */
class HtmlHelper
{
    /**
     * Returns whether a translation contains HTML markup (a tag, a comment or a processing instruction).
     *
     * With the ICU syntax, a `<` followed by an argument, the end of a branch or a quote can also become a tag once
     * formatted (e.g. `{count, plural, other{<}}img …>` or `<{tag}>`), so these count as HTML too.
     */
    public static function containsHtml(?string $translation): bool
    {
        if ($translation === null) {
            return false;
        }

        $pattern = str_contains($translation, '{') ? '/<[a-zA-Z\/!?{}\']/' : '/<[a-zA-Z\/!?]/';

        return preg_match($pattern, $translation) === 1;
    }

    /**
     * Returns whether a translation has the same HTML tags as its text: the same tags exactly (with their attributes), or
     * only the same kinds of tags (e.g. `a` and `strong`, as many times) without more scripts.
     */
    public static function hasSameTags(string $text, string $translation, bool $exact = true): bool
    {
        return self::tags($text, $exact) === self::tags($translation, $exact)
            // Not more scripts than the text (e.g. an onclick added to its link)
            && self::scriptCount($translation) <= self::scriptCount($text);
    }

    /**
     * Returns the number of event handler attributes (e.g. `onclick=`) and `javascript:` URLs of a text.
     */
    private static function scriptCount(string $text): int
    {
        return preg_match_all('/\son[a-z]+\s*=|javascript\s*:/i', $text);
    }

    /**
     * Returns the HTML tags of a text, sorted: as they're written, or only their names (e.g. `a` and `/a`)
     *
     * @return string[]
     */
    private static function tags(string $text, bool $exact): array
    {
        // Like containsHtml(), also a "<" followed by an ICU argument, the end of a branch or a quote (e.g. `<{tag}>`)
        preg_match_all('/<\s*(\/?)\s*([a-zA-Z][\w:-]*|!--|!|\?|[{}\'])[^>]*>?/', $text, $matches, PREG_SET_ORDER);
        $tags = array_map(fn ($match) => $exact ? preg_replace('/\s+/', ' ', $match[0]) : $match[1].strtolower($match[2]), $matches);
        sort($tags);

        return $tags;
    }

    /**
     * Returns whether the user (the current one by default) can save translations with HTML.
     */
    public static function canSaveHtml(?Authenticatable $user = null): bool
    {
        return ($user ? Gate::forUser($user) : Gate::getFacadeRoot())->check(Translate::SAVE_HTML_TRANSLATIONS_PERMISSION);
    }
}
