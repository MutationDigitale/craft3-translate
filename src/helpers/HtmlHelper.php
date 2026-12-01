<?php

namespace mutation\translate\helpers;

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
     */
    public static function containsHtml(?string $translation): bool
    {
        return $translation !== null && preg_match('/<[a-zA-Z\/!?]/', $translation) === 1;
    }

    /**
     * Returns whether the current user can save translations with HTML.
     */
    public static function canSaveHtml(): bool
    {
        return Gate::check(Translate::SAVE_HTML_TRANSLATIONS_PERMISSION);
    }
}
