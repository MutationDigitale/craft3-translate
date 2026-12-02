<?php

/**
 * Translations admin settings
 *
 * Published to `config/craft/translations-admin.php` with `php artisan vendor:publish --tag=translations-admin`. The values
 * set here override the plugin settings saved in the control panel.
 */

return [
    // The language the messages are written in (empty for the language of the primary site), to format the messages without
    // a translation
    // 'sourceLanguage' => '',

    // The categories of the messages managed in the control panel (letters, numbers, hyphens and underscores)
    // 'categories' => [['category' => 'site']],

    // Whether the missing translations are added to the database when the pages are visited
    // 'addMissingTranslations' => true,

    // Whether the missing translations are only added by the site requests (not the control panel or the console)
    // 'addMissingSiteRequestOnly' => true,

    // Whether the missing translations are only added when they're translated by a template (Twig `t` filter or Blade `t()`)
    // 'addMissingFromTemplatesOnly' => false,

    // The messages not added to the database, identified by a part of the string
    // 'excludedMessages' => [['message' => 'Excluded part']],

    // Which cached GraphQL results are cleared when the translations change: `all` or `staticMessages`
    // 'gqlCacheInvalidation' => 'all',

    // Additional folders of templates the "Parse templates" utility parses (paths or aliases), besides the site templates
    // 'templatePaths' => [],
];
