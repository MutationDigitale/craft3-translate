<?php

namespace mutation\translate\helpers;

use Craft;
use craft\elements\User;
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
     * Returns whether a translation contains HTML markup (a tag, a comment or a processing instruction), or a Markdown link
     * to a script.
     *
     * With the ICU syntax, a `<` followed by an argument, the end of a branch (also the `|` of a choice) or a quote can also
     * become a tag once formatted (e.g. `{count, plural, other{<}}img …>` or `<{tag}>`), so these count as HTML too.
     */
    public static function containsHtml(?string $translation): bool
    {
        if ($translation === null) {
            return false;
        }

        $pattern = str_contains($translation, '{') ? '/<[a-zA-Z\/!?{}|\']/' : '/<[a-zA-Z\/!?]/';

        return preg_match($pattern, $translation) === 1 || self::containsScriptLink($translation);
    }

    /**
     * Returns whether a translation has a Markdown link to a script (e.g. `[Docs](javascript:…)`): the instructions of the
     * fields are Markdown, whose links keep their URL. Like the browsers, the entities are decoded and the spaces ignored
     * (e.g. `java&#x73;cript:`), and like Markdown, the backslashes (e.g. `javascript\:`).
     */
    private static function containsScriptLink(string $translation): bool
    {
        $decoded = html_entity_decode($translation, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $compact = strtolower((string)preg_replace('/[\s\x00-\x1F<\\\\]+/u', '', $decoded));

        return preg_match('/\][(:](javascript|vbscript|data):/', $compact) === 1;
    }

    /**
     * Returns whether the user (the current one by default) can save translations with HTML.
     */
    public static function canSaveHtml(?User $user = null): bool
    {
        $user ??= Craft::$app->getUser()->getIdentity();

        return $user !== null && $user->can(Translate::SAVE_HTML_TRANSLATIONS_PERMISSION);
    }
}
