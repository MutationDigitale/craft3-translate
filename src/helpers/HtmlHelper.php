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
     * The attributes whose text can be translated when the tags don't have to be exactly the same (see {@see hasSameTags()}).
     */
    private const TRANSLATABLE_ATTRIBUTES = ['alt', 'title', 'aria-label', 'placeholder'];

    /**
     * An attribute of a tag, with its value (quoted or not)
     */
    private const ATTRIBUTE_PATTERN = '/([^\s\/>"\'=]+)(?:\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>"\'=`<]+))?/';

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
     * Returns whether a translation has the same HTML tags as its text: the same tags exactly, as they're written, or the
     * same tags with the same attributes, where only the texts of the translatable attributes can differ (e.g. `alt`).
     */
    public static function hasSameTags(string $text, string $translation, bool $exact = true): bool
    {
        return self::tags($text, $exact) === self::tags($translation, $exact)
            // Not more scripts than the text (e.g. an onclick added to its link)
            && self::scriptCount($translation) <= self::scriptCount($text);
    }

    /**
     * Returns the number of event handler attributes (e.g. `onclick=`) and `javascript:` URLs of a text. Like the browsers,
     * an attribute can follow a space, a slash or a quote (e.g. `title="x"/onclick=…`).
     */
    private static function scriptCount(string $text): int
    {
        return preg_match_all('/[\s\/"\']on[a-z]+\s*=|javascript\s*:/i', $text);
    }

    /**
     * Returns the HTML tags of a text, sorted: as they're written, or with only the names of the translatable attributes
     *
     * @return string[]
     */
    private static function tags(string $text, bool $exact): array
    {
        // An element, until the ">" that isn't in a quoted attribute (e.g. `<a title="1>2" href="/">`), or like containsHtml(),
        // a comment or a "<" followed by an ICU argument, the end of a branch or a quote (e.g. `<{tag}>`), until the next ">"
        preg_match_all(
            '/<\s*(\/?)\s*(?:([a-zA-Z][\w:-]*)((?:"[^"]*"|\'[^\']*\'|[^>"\'])*)|(!--|!|\?|[{}\'])([^>]*))>?/',
            $text,
            $matches,
            PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL,
        );
        $tags = array_map(function (array $match) use ($exact) {
            $match = [$match[0], $match[1], $match[2] ?? $match[4], $match[2] !== null ? $match[3] : $match[5]];

            return $exact ? preg_replace('/\s+/', ' ', $match[0]) : self::comparableTag($match);
        }, $matches);
        sort($tags);

        return $tags;
    }

    /**
     * Returns a tag with its attributes in order, without the texts of the translatable ones. As it's written when its
     * attributes can't be read (e.g. a comment or an ICU argument), so it must be the same.
     *
     * @param  string[]  $match  The closing slash, the name and the attributes of the tag
     */
    private static function comparableTag(array $match): string
    {
        [$whole, $slash, $name, $attributes] = $match;
        if (! preg_match('/^[a-zA-Z]/', $name)) {
            return preg_replace('/\s+/', ' ', $whole);
        }

        // Like the browsers: the attributes are separated by spaces or slashes (e.g. `href="/"/onclick=…`)
        preg_match_all(self::ATTRIBUTE_PATTERN, $attributes, $parts, PREG_SET_ORDER);
        // Something else than attributes (e.g. a quote that isn't closed): as it's written
        if (trim(preg_replace(self::ATTRIBUTE_PATTERN, '', $attributes), " \t\n\r\f/") !== '') {
            return preg_replace('/\s+/', ' ', $whole);
        }

        $comparable = [$slash.strtolower($name)];
        foreach ($parts as $part) {
            $attribute = strtolower($part[1]);
            $comparable[] = in_array($attribute, self::TRANSLATABLE_ATTRIBUTES, true) ? $attribute : $attribute.'='.($part[2] ?? '');
        }

        return implode(' ', $comparable);
    }

    /**
     * Returns whether the user (the current one by default) can save translations with HTML.
     */
    public static function canSaveHtml(?Authenticatable $user = null): bool
    {
        return ($user ? Gate::forUser($user) : Gate::getFacadeRoot())->check(Translate::SAVE_HTML_TRANSLATIONS_PERMISSION);
    }
}
