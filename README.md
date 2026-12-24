# Translations admin plugin for Craft CMS

This plugin adds a control panel interface for your clients to edit your static translations for each language side by side.

![Screenshot](./img/translate-plugin-screenhot.jpg)

## Features

- Add, edit or delete translations in the Control Panel with each language side by side.

- Choose a category, filter by missing translations (in any displayed language or in a specific one), search by keywords (ignoring case and accents) and sort by key/date.

- Export all or a subset of your translations to a CSV file and import it back after translators worked on it.

- Translations will be kept inside your database instead of PHP files for a better workflow.

- Optionally, missing translations are automatically added to the database when a page is visited.

- Ability to parse your twig templates or migrate from your existing PHP translations (and export it back to PHP files), for the chosen categories and languages. The import only fills the empty translations of the database, and the export replaces the files.

- GraphQL support to query your translations.

- Tools for Craft's MCP server (Craft 5.12 and later), so AI agents can read and save the translations (see [MCP](#mcp)).

- The control panel interface is available in English and French.

## Requirements

This plugin requires Craft CMS 5.6.0 or later and PHP 8.2 or later.

On a MySQL server, the backups need MySQL's own `mysqldump`, not MariaDB's (check it with `mysqldump --version`): MySQL can't restore a backup made with MariaDB's, because it includes the values of a column that the database generates.

## Installation

Install the plugin via the **Plugin Store** or by command line:
```
composer require mutation/translate
php craft plugin/install translations-admin
```

You can now edit your translations in the control panel `/admin/translations-admin`.

## Permissions

Users need the **Access Translations** permission (named after the **Plugin Name** setting) to see the messages page, the permission of each category they work on (**Access the “site” category**, etc.), and the permission of each language they translate (**Translate “French”**, etc.). Like Craft's permissions, each one allows its own actions without the others (e.g. **Import translations** saves translations without **Save translations**), and the permissions of their groups add up:

| Permission | Allows |
| --- | --- |
| Save translations | Editing the translations on the messages page |
| Save HTML in translations | Saving, pasting and importing (from CSV files) new or changed translations with HTML, with the other permissions |
| Add messages | Adding messages, and copying messages with their translations to paste them in another category |
| Delete messages | Deleting messages and their translations |
| Export translations | Downloading CSV files |
| Import translations | Importing CSV files (adds their messages and replaces the translations) |
| Parse templates | Adding the missing messages of the templates (utilities) |
| Import and export PHP translation files | Importing the PHP files to the database, and exporting the database to them (utilities), only where admin changes are allowed |
| Access the “…” category | Seeing and changing the messages of the category, everywhere in the plugin (the messages page, the exports and imports, and the utilities) |
| Translate “…” | Saving, pasting, importing (CSV or PHP files) and exporting to the PHP files the translations of the language, with the other permissions. The other languages are read-only on the messages page |

The translations of a language are shared by its sites, so the languages have their own permissions rather than Craft's site permissions. The messages with translations in languages a user can't translate can't be deleted by them.

Admins have every permission. The plugin's settings are only for admins, like Craft's settings, and read-only where admin changes are disallowed.

Translations can contain HTML, which can change the site and the control panel (e.g. the instructions of the fields, translated in the `site` category). Only the admins and the users with the **Save HTML in translations** permission can save, paste or import new or changed translations with HTML (or a Markdown link to a script, e.g. `[Docs](javascript:…)`), so only give it to trusted users. The PHP translation files are imported as they are: they're written by the developers.

## Settings

You can either go to the **settings page** or create a file `translations-admin.php` in your `config` directory.

- **Plugin Name**: How the plugin should be named in the CP
- **Source Language**: By default, the plugin uses the primary site for the source language, but you can override it with this setting.
- **Categories**: Choose the source message categories you want to have in your database and control panel. Don't add the categories of Craft and plugins (e.g. `app`, `yii` or a plugin handle): their translations would then only come from the database, and the control panel would lose its own translations.
- **Add missing translations**: Controls whether missing translations are automatically added to the database when a page is visited.
- **Add missing translations for site request only**: Controls whether missing translations are only added when the request is from the site.
- **Add missing translations from templates only**: Controls whether missing translations are only added when they are translated in a template with the `t` filter (disabled by default). When disabled, the messages translated in PHP code are also added, including the names Craft translates itself in the `site` category (e.g. sites, sections and fields).
- **Excluded messages**: Messages that should not be added to the database, identified by a part of the string (basic matching, no regex — see example).
- **GraphQL cache invalidation**: Which cached GraphQL results are cleared when the translations change: `all` (default) or `staticMessages`. Choose `staticMessages` to keep the other cached results (e.g. entries) when editors change translations, if they don't output translations of these categories (e.g. a Twig template rendered by a field).

Config file example:
```PHP
<?php

return [
    'pluginName' => 'Translations',
    'sourceLanguage' => 'en',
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
    'gqlCacheInvalidation' => 'staticMessages'
];
```

The "Parse templates" utility parses the site templates, and the other directories set as `templatePaths` in a `config/translations.php` file (aliases are supported, e.g. `'templatePaths' => ['@root/modules/templates']`).

## Import and export

The exported CSV files have the key in the first column, followed by a column for each language, with the language name as the header (e.g. `français (Canada)`). They're saved as UTF-8 with a BOM, so Excel shows the accents correctly. The files are imported back by matching the headers to the site languages, so the order of the language columns doesn't matter (the first column is always the key). A header can be the name of the language in itself (`français (Canada)`, used by the exports), in the other languages of your sites or in English (`French (Canada)`), or the language ID (`fr-CA`), in any case. The Import page lists the headers of your sites' languages. The other columns are ignored and listed after the import. Only the `.csv` files with at least one language column are imported.

To protect the translators against formula injection, the exported values that a spreadsheet app would run as a formula (starting with `=`, `+`, `-`, `@`, a tab or a line break) start with an apostrophe, which is removed by the import.

The Export button of the messages page exports the selected messages, or the whole category when none are selected.

The files saved by spreadsheet apps can be imported as is: the delimiter (comma, semicolon or tab) and the encoding (UTF-8, UTF-16 or Windows-1252) are detected automatically. An empty cell clears the translation, and when a key is in the file more than once, its last row wins.

## Console commands

```
php craft translations-admin/utilities/import   # Import PHP translations to the database
php craft translations-admin/utilities/export   # Export database translations to PHP files
php craft translations-admin/utilities/parse    # Parse the templates for missing translations
php craft translations-admin/utilities/delete   # Delete all database translations (asks for confirmation in production, unless --force)
```

The `import`, `export` and `parse` commands handle every category, and every site language for `import` and `export`, unless they're given some with `--category` and `--language` (comma-separated for more than one, e.g. `php craft translations-admin/utilities/export --category=site --language=fr,fr-CA`). Like the utility, `export` only works where admin changes are allowed (e.g. in development): like the project config, the PHP files are part of the project, deployed with it.

## MCP

With Craft 5.12 and later, Craft's MCP server gets the translations tools of the plugin, with the permissions of the user (who needs **Access the control panel** and **Access Translations**):
- `translations_overview`: the categories and languages, with the number of empty translations
- `translations_search`: the messages of a category and their translations (by text, or empty in a language)
- `translations_save`: saves translations of a category in one language (with the **Save translations** permission and the language's). Only the empty translations are filled, unless the existing ones are replaced. It's marked as destructive, so the MCP clients can ask the user before it runs

E.g. ask an agent connected to the MCP server (or to `php craft mcp/serve --user=<username>`) to "translate the empty French translations of the site category". The earlier versions of Craft don't have the MCP server: the plugin works the same without it.

## GraphQL

The `staticMessages` query is available to the GraphQL schemas with **Query for static messages** checked (under the plugin's name, in **Settings → GraphQL → Schemas**), including the public schema. It returns the translations of every category and language, except for the schemas of users (Craft 5.12 and later): only the categories they can access (see [Permissions](#permissions)), and only with the **Access the control panel** and **Access Translations** permissions.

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

The languages default to the language of the current site, and the categories to `site`. Only the categories of the settings and the site languages are returned, and only the existing translations, `message` is `null` when a translation is empty.

When the translations change, every cached GraphQL result is cleared by default. Set **GraphQL cache invalidation** to `staticMessages` to clear only the cached results with a `staticMessages` query (they're tagged `translations-admin:staticMessages`). The missing translations added when the pages are visited, or by the "Parse templates" utility, only clear the cached `staticMessages` results, whatever the setting: they have no translation yet, so the other results don't change.

## Events

You can use these custom events in your plugin or module to do any actions after translations are added, saved or deleted (example: empty the cache):
```PHP
use mutation\translate\services\MessagesService;
use yii\base\Event;

Event::on(MessagesService::class, MessagesService::EVENT_AFTER_SAVE_MESSAGES, function (Event $e) { ... });
Event::on(MessagesService::class, MessagesService::EVENT_AFTER_ADD_MESSAGE, function (Event $e) { ... });
Event::on(MessagesService::class, MessagesService::EVENT_AFTER_DELETE_MESSAGES, function (Event $e) { ... });
```

## Methods

You can create a new translation programmatically (in migrations or otherwise):
```PHP
use mutation\translate\Translate as TranslatePlugin;
...
TranslatePlugin::getInstance()->messages->addMessage("Lorem ipsum", "site");
```
The second parameter is the category (site, emails, etc.)

## Tests

The tests use [Codeception](https://codeception.com/) with the [Craft test framework](https://craftcms.com/docs/4.x/testing/) (only documented for Craft 4). They install Craft and the plugin in a database that is **emptied on every run**.

With [DDEV](https://ddev.com/), the project's own database is used:
```
ddev start
ddev composer install
ddev composer test
```

Without DDEV, copy `tests/.env.example` to `tests/.env`, point it to an empty MySQL, MariaDB or PostgreSQL database, then run `composer test`.

The control panel interface (`assets`) has its own tests, with [Vitest](https://vitest.dev/):
```
npm install
npm test
```

The tests run on GitHub Actions for the pushes to `master` and `4.x`, and the pull requests, with PHP 8.2 and 8.4 on MySQL, MariaDB and PostgreSQL.
