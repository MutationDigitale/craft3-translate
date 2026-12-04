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
     * Returns whether the user (the current one by default) can save translations with HTML.
     */
    public static function canSaveHtml(?Authenticatable $user = null): bool
    {
        return ($user ? Gate::forUser($user) : Gate::getFacadeRoot())->check(Translate::SAVE_HTML_TRANSLATIONS_PERMISSION);
    }
}
