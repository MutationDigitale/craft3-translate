# Translations admin plugin for Craft CMS

This plugin adds a control panel interface for your clients to edit your static translations for each language side by side.

![Screenshot](./img/translate-plugin-screenhot.jpg)

## Features

- Add, edit or delete translations in the Control Panel with each language side by side.

- Choose a category, filter by missing translations (in any displayed language or in a specific one), search by keywords (ignoring case and accents) and sort by key/date.

- Export all or a subset of your translations to a CSV file and import it back after translators worked on it.

- Translations will be kept inside your database instead of PHP files for a better workflow. A message without a translation falls back like the other translations of Craft 6: to the PHP translation files of the `site` category (`lang/<language>/site.php`), to the parent language (e.g. `fr-CA` to `fr`), then to the base language of the app's fallback locale (`APP_FALLBACK_LOCALE`, e.g. `en`). The PHP files exported by the "PHP translation files" utility are part of this fallback: export them again in development (or delete them) after emptying or deleting translations.

- Optionally, missing translations are automatically added to the database when a page is visited.

- Parse your Twig and Blade templates to add their messages.

- Import and export the PHP translation files (`lang/<language>/<category>.php`) from the utilities, for the chosen categories and languages, e.g. to migrate from them. The import fills the empty translations of the database, and the export replaces the files (a file is emptied when its category has no translations left in the language). The export is only available where admin changes are allowed (e.g. in development): like the project config, the files are part of the project, deployed with it.

- GraphQL support to query your translations.

- A "Missing translations" dashboard widget, and tools for Craft's AI assistant and MCP server (see [AI assistant and MCP](#ai-assistant-and-mcp)).

- The control panel interface is available in English and French.

## Requirements

This plugin requires Craft CMS 6.0.0-beta.3 or later and PHP 8.5 or later. For Craft CMS 5, use the 4.x versions.

On a MySQL server, the backups need MySQL's own `mysqldump`, not MariaDB's (check it with `mysqldump --version`): MySQL can't restore a backup made with MariaDB's, because it includes the values of a column that the database generates.

## Installation

Install the plugin by command line (the Craft 6 versions are in beta):
```
composer require mutation/translate:^5.0@beta
php artisan craft:plugin:install translations-admin
```

You can now edit your translations in the control panel `/admin/translations-admin`.

## Permissions

Users need the **Access Translations** permission (named after the **Plugin Name** setting) to see the messages page, the permission of each category they work on (**Access the “site” category**, etc.), and the permission of each language they translate (**Translate “French”**, etc.). Like Craft's permissions, each one allows its own actions without the others (e.g. **Import translations** saves translations without **Save translations**), and the permissions of their groups add up:

| Permission | Allows |
| --- | --- |
| Save translations | Editing the translations on the messages page and with the AI assistant tools |
| Save HTML in translations | Saving, pasting and importing (from CSV files) new or changed translations with HTML, with the other permissions. Without it, the translations with AI keep the exact HTML of the texts |
| Add messages | Adding messages, and copying messages with their translations to paste them in another category |
| Delete messages | Deleting messages and their translations |
| Export translations | Downloading CSV files |
| Import translations | Importing CSV files (adds their messages and replaces the translations) |
| Translate with AI | Translating messages with AI (messages page) and the empty messages (utilities) |
| Parse templates | Adding the missing messages of the templates (utilities) |
| Import and export PHP translation files | Importing the PHP files to the database, and exporting the database to them (utilities). The export replaces the files the site falls back to, only where admin changes are allowed |
| Access the “…” category | Seeing and changing the messages of the category, everywhere in the plugin (the messages page, the exports and imports, the utilities, the dashboard widget and the AI assistant tools) |
| Translate “…” | Saving, pasting, importing (CSV or PHP files), exporting to the PHP files and translating with AI the translations of the language, with the other permissions. The other languages are read-only on the messages page |

The translations of a language are shared by its sites, so the languages have their own permissions rather than Craft's site permissions. The messages with translations in languages a user can't translate can't be deleted by them.

Admins have every permission. The plugin's settings are only for admins, like Craft's settings, and read-only where admin changes are disallowed.

Translations can contain HTML, which can change the site and the control panel (e.g. the instructions of the fields, translated in the `site` category). Only the admins and the users with the **Save HTML in translations** permission can save, paste or import new or changed translations with HTML, so only give it to trusted users. The PHP translation files are imported as they are: they're written by the developers.

## Settings

You can either go to the **settings page** or create a `config/craft/translations-admin.php` file (`php artisan vendor:publish --tag=translations-admin` creates it). The values of the file override the ones of the settings page. The file of the Craft 5 versions, `config/translations-admin.php`, isn't read anymore.

- **Plugin Name**: How the plugin should be named in the CP
- **Categories**: Choose the source message categories you want to have in your database and control panel. They can only contain letters, numbers, hyphens and underscores, and can't only differ by case (e.g. `site` and `Site`). Don't add the categories of Craft and plugins (e.g. `app` or a plugin handle): their translations in the database would replace the ones of Craft and the plugins. The categories with other characters (e.g. `forms/contact`, from Craft 5) aren't used to translate the site (a warning is logged), but their messages can still be seen, exported and copied in the control panel.
- **Add missing translations**: Controls whether missing translations are automatically added to the database when a page is visited.
- **Add missing translations for site request only**: Controls whether missing translations are only added when the request is from the site.
- **Add missing translations from templates only**: Controls whether missing translations are only added when they are translated in a template, with the `t` filter of Twig or the `t()` function of Blade (disabled by default). When disabled, the messages translated in PHP code are also added, including the names Craft translates itself in the `site` category (e.g. sites, sections and fields).
- **Excluded messages**: Messages that should not be added to the database, identified by a part of the string (basic matching, no regex — see example).
- **GraphQL cache invalidation**: Which cached GraphQL results are cleared when the translations change: `all` (default) or `staticMessages`. Choose `staticMessages` to keep the other cached results (e.g. entries) when editors change translations, if they don't output translations of these categories (e.g. a Twig template rendered by a field).
- **Template paths** (config file only): The additional directories of templates the "Parse templates" utility parses (aliases are supported).

Config file example:
```PHP
<?php

return [
    'pluginName' => 'Translations',
    'categories' => [
        'site',
        'emails'
    ],
    'addMissingTranslations' => false,
    'addMissingSiteRequestOnly' => false,
    'addMissingFromTemplatesOnly' => true,
    'excludedMessages' => [
        'Submission triggered for',
        'Submission marked as spam'
    ],
    'gqlCacheInvalidation' => 'staticMessages',
    'templatePaths' => [
        '@root/modules/templates'
    ]
];
```

The "Parse templates" utility (or `php artisan translations-admin:parse`, e.g. in a deploy script) parses the site templates (Twig templates and Blade views), and the directories of the **Template paths** setting. It adds the missing messages of the chosen categories (all of them by default), from the `t` filters and `t()` functions whose message and category are texts (not variables). In Blade, pass the category (e.g. `\CraftCms\Cms\t('Home', category: 'site')`, or `t(…)` after `use function CraftCms\Cms\t;`): without it, `t()` uses the `app` category. The `templatePaths` of a `config/translations.php` file (Craft 5 versions) still work while the file stays there, but are deprecated.

## Import and export

The exported CSV files have the key in the first column, followed by a column for each language, with the language name as the header (e.g. `français (Canada)`). They're saved as UTF-8 with a BOM, so Excel shows the accents correctly. The files are imported back by matching the headers to the site languages, so the order of the language columns doesn't matter (the first column is always the key). A header can be the name of the language in itself (`français (Canada)`, used by the exports), in the other languages of your sites or in English (`French (Canada)`), or the language ID (`fr-CA`), in any case. The Import page lists the headers of your sites' languages. The other columns are ignored and listed after the import. Only the `.csv` files with at least one language column are imported.

To protect the translators against formula injection, the exported values that a spreadsheet app would run as a formula (starting with `=`, `+`, `-`, `@`, a tab or a line break) start with an apostrophe, which is removed by the import.

The Export button of the messages page exports the selected messages, or the whole category when none are selected.

The files saved by spreadsheet apps can be imported as is: the delimiter (comma, semicolon or tab) and the encoding (UTF-8, UTF-16 or Windows-1252) are detected automatically. An empty cell clears the translation, and when a key is in the file more than once, its last row wins.

A file isn't imported when it has new or changed translations with HTML and the user can't save HTML in translations (see [Permissions](#permissions)). The same applies to the translations saved or pasted in the messages page.

## Translate with AI

The plugin adds a **Translate static messages** task to the AI settings of Craft (**Settings → AI**), where you choose its provider and model (or use the default ones). The model needs to support structured output.

- In the messages page, select messages (or all the results of the category), then **Actions → Translate with AI…**. Choose the language to translate from (or the messages themselves, their keys), and the languages to translate to. Only the empty translations are filled, unless **Replace the existing translations** is checked.
- In the utilities, **Translate empty messages with AI** translates the messages without a translation in the chosen categories and languages (all the categories by default).

The translations run in the queue, in batches of 20 messages, and are saved as they're translated (the queue needs to run, e.g. with `php artisan queue:work`). Like Craft's batched jobs, a job queues another one for the remaining messages after a few minutes. The placeholders (e.g. `{name}`) and the ICU syntax are kept: a translation whose placeholders differ from the text's, or whose ICU syntax is invalid, isn't saved. Neither is a translation whose HTML differs from the text's: without the **Save HTML in translations** permission, it must keep the same tags exactly; with it, the same tags and attributes, where only the texts of the `alt`, `title`, `aria-label` and `placeholder` attributes can be translated. Users need the **Translate with AI** permission (and the permissions of the categories and languages); the AI provider can cost money.

## AI assistant and MCP

Craft's AI assistant and MCP server get the translations tools of the plugin, with the permissions of the user (who needs **Access the control panel** and **Access Translations**):
- `translations_overview`: the categories and languages, with the number of empty translations
- `translations_search`: the messages of a category and their translations (by text, or empty in a language)
- `translations_save`: saves translations of a category in one language (with the **Save translations** permission and the language's). Only the empty translations are filled, unless the existing ones are replaced. The user approves it before it runs

E.g. ask the assistant to "translate the empty French translations of the site category".

## Console commands

```
php artisan translations-admin:import   # Import PHP translations to the database
php artisan translations-admin:export   # Export database translations to PHP files (not the empty ones)
php artisan translations-admin:delete   # Delete all database translations (asks for confirmation in production, unless --force)
php artisan translations-admin:parse    # Parse the templates for missing translations
```

The `import`, `export` and `parse` commands handle every category, and every site language for `import` and `export`, unless they're given some with `--category` and `--language` (repeated for more than one, e.g. `php artisan translations-admin:export --category=site --language=fr --language=fr-CA`). Like the utility, `export` only works where admin changes are allowed (e.g. in development): like the project config, the PHP files are part of the project, deployed with it.

The PHP translation files are in the `lang` folder (e.g. `lang/fr-CA/site.php`), the one Craft 6 reads: move the files of a Craft 5 `@translations` alias there. The commands of the Craft 5 versions (`php craft translations-admin/utilities/import`, etc.) still work.

## GraphQL

The `staticMessages` query is available to the GraphQL schemas with **Query for static messages** checked (under the plugin's name, in **Settings → GraphQL → Schemas**), including the public schema. It returns the translations of every category and language, except for the schemas of users (e.g. with OAuth): only the categories they can access (see [Permissions](#permissions)), and only with the **Access the control panel** and **Access Translations** permissions.

Query static messages this way:
```GRAPHQL
{
  staticMessages(language:["en-CA", "fr-CA"], category: ["site", "emails"]) {
    key
    message
    language
    category
    dateCreated
  }
}
```

The languages default to the current language, and the categories to `site`. Only the existing translations are returned, `message` is `null` when a translation is empty.

When the translations change, every cached GraphQL result is cleared by default. Set **GraphQL cache invalidation** to `staticMessages` to clear only the cached results with a `staticMessages` query (they're tagged `translations-admin:staticMessages`). The missing translations added when the pages are visited, or by the "Parse templates" utility, only clear the cached `staticMessages` results, whatever the setting: they have no translation yet, so the other results don't change.

## Events

You can listen to these Laravel events in your plugin or module to do any actions after translations are added, saved or deleted (example: empty the cache):
```PHP
use Illuminate\Support\Facades\Event;
use mutation\translate\events\MessageAdded;
use mutation\translate\events\MessagesDeleted;
use mutation\translate\events\MessagesSaved;

Event::listen(MessagesSaved::class, function (MessagesSaved $event) { ... });
Event::listen(MessageAdded::class, function (MessageAdded $event) { ... }); // $event->sourceMessage
Event::listen(MessagesDeleted::class, function (MessagesDeleted $event) { ... });
```

`MessageAdded` is dispatched for the messages added (or pasted) in the messages page and with `addMessage()`, not for the missing translations added when the pages are visited, by the "Parse templates" utility or by the imports. These classes replace the `MessagesService::EVENT_AFTER_*` events of the Craft 5 versions.

## Methods

You can create a new translation programmatically (in migrations or otherwise):
```PHP
use mutation\translate\Translate as TranslatePlugin;
...
TranslatePlugin::getInstance()->messages->addMessage("Lorem ipsum", "site");
```
The second parameter is the category (site, emails, etc.)

## Tests

The control panel interface (`assets`) has tests, with [Vitest](https://vitest.dev/):
```
npm install
npm test
```

The PHP code has tests, with [Pest](https://pestphp.com/): they install Craft and the plugin in a MySQL, MariaDB or PostgreSQL database only for the tests (its name must contain `test` or `tests` between underscores, e.g. `translations_tests`), emptied when they run. The connection is in `phpunit.xml.dist` (`translations_tests` on `127.0.0.1`, as `root`), and can be changed with the `DB_*` environment variables:
```
composer install
DB_CONNECTION=pgsql DB_PORT=5432 DB_PASSWORD=secret composer test
```

The interface is built with Vite (`npm run build`, in `public/build`).
