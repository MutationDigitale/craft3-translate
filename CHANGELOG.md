# Changelog

## 5.0.0-beta.1 - Unreleased

> [!IMPORTANT]
> This is a beta release for Craft 6 (currently in beta): it requires Craft 6.0.0-beta.3 or later, and PHP 8.5.
>
> - Updating from 4.3.0 or earlier: read the Important notes of 4.4.0 too, the update makes the same permission and GraphQL changes. When updating from 4.4.0, the users and groups keep the category and language permissions they have
> - Move the config file from `config/translations-admin.php` to `config/craft/translations-admin.php`: the old file isn't read anymore
> - Modules using the plugin's PHP API need to be updated: its events, models and services changed (see Removed)
> - Check the messages without a translation: instead of showing the message, they now fall back to the PHP translation files of the `site` category, to the parent language (e.g. `fr-CA` to `fr`), then to the base language of `APP_FALLBACK_LOCALE` (e.g. `en`), see Changed. The "Source Language" setting is removed

### Added
- Add support for Craft 6
- **Translate with AI**, with the AI provider and model of the "Translate static messages" task in Settings → AI:
  - The selected messages, from the messages page (Actions → Translate with AI…)
  - The empty messages of the chosen categories (all of them by default), from the utilities
  - Choose the language to translate from (or the messages themselves) and the languages to translate to (the ones the user can save, see the language permissions of 4.4.0)
  - The translations run in the queue, and only fill the empty translations unless the existing ones are replaced
  - Their progress is shown on the page that queued them, and the messages page shows the new translations once they're done (the unsaved changes are kept)
  - Add the "Translate with AI" permission
  - A translation whose HTML differs from the text's isn't saved: without the "Save HTML in translations" permission it keeps the same tags exactly, with it the same kinds of tags without new scripts
- **Craft's AI assistant and MCP server** can read and save the translations (`translations_overview`, `translations_search` and `translations_save` tools), with the permissions of the user (who needs "Access the control panel" and "Access Translations"): e.g. "translate the empty French translations of the site category". Saving only fills the empty translations unless asked to replace them, and needs the user's approval
- The "Parse templates" utility and the "Add missing translations from templates only" setting also find the translations of the Blade templates (e.g. `{{ t('Home', category: 'site') }}`)
- Add a `templatePaths` setting (in the config file), for the additional folders of templates the "Parse templates" utility parses
- Add the `mutation\translate\events\MessageAdded`, `MessagesSaved` and `MessagesDeleted` events (Laravel events)
- The messages page can select the messages of every page, like the element indexes ("Select all N results"), for the actions, the copy and the export
- Choose the number of translations per page (50, 100 or 250), remembered by the browser. The default is now 50 instead of 40
- An empty translation shows what it falls back to on the site (e.g. the translation of the parent language), and where it comes from, as its placeholder
- A translation whose placeholders wouldn't be replaced shows a warning while it's typed: an ICU syntax error (e.g. an unclosed brace), a placeholder the message doesn't have or is missing, or an apostrophe that makes a placeholder a text (e.g. `l'{site}`)
- Add a Date Updated column to the messages page (hidden by default, see View): the last change of the message or of one of its translations. The messages can also be sorted by it
- Add a "Missing translations" dashboard widget: the number of empty translations of each category and language, linked to the messages page showing them

### Changed
- The errors of every page of the plugin say why the server refused an action, when it says (e.g. an expired session), not only the ones of the messages page
- The config file is now `config/craft/translations-admin.php` (`php artisan vendor:publish --tag=translations-admin` creates it)
- The pages of the plugin, and their forms, don't reload the control panel, and use the design of the Craft 6 control panel
- On the messages page, the category is chosen in the breadcrumbs instead of a sidebar, and a message is added with the "New message" button instead of the field of the toolbar
- The messages without a translation now fall back like the other translations of Craft 6, instead of showing the message: to the PHP translation files of the `site` category, to the parent language (e.g. `fr-CA` to `fr`), then to the base language of the app's fallback locale (`APP_FALLBACK_LOCALE`, e.g. `en`, not `en-CA`). They're formatted in the language they fall back to (e.g. their plurals)
- The PHP translation files of the `site` category are used by Craft 6 when the database has no translation, including the files exported by the "PHP translation files" utility: a translation emptied or deleted in the control panel keeps showing the one of the files until they're exported again or deleted
- The Date Created column shows the date and time in the user's time zone, formatted like the other dates of the control panel
- The database translations are read again for each request, task and tick of Octane, and each job of a queue worker, so the translations saved by other processes show without restarting them
- The PHP translation files are now in the `lang` folder of Craft 6 (e.g. `lang/fr/site.php`), also when a `@translations` alias is set: Craft 6 only reads that folder
- The PHP import doesn't fill a language without its own file from the file of its parent language (e.g. `lang/fr/site.php` for `fr-CA`) when the parent is imported too: the site falls back to the parent's translations, which keeps them empty and up to date. The parents are tried in Craft's order (e.g. `sr-Latn` before `sr` for `sr-Latn-RS`)
- The PHP export doesn't write the messages without a translation in the files anymore, and empties the files of the chosen categories that have no translations left in a language
- The translations with parameters are always formatted with the ICU syntax, like the other translations of Craft 6: an apostrophe before a placeholder must be doubled (e.g. `l''{site}`), and the placeholder names can only contain letters, numbers and underscores (e.g. `{firstName}`, not `{first-name}`)
- The console commands are now `php artisan translations-admin:import`, `translations-admin:export`, `translations-admin:parse` and `translations-admin:delete` (`php craft translations-admin/utilities/*` still works)
- The categories can only contain letters, numbers, hyphens and underscores (a limit of Craft 6): the other categories (e.g. `forms/contact`) don't translate the site anymore (a warning is logged), and can't be saved in the settings. Their messages can still be seen, exported and copied in the control panel

### Deprecated
- The `templatePaths` of `config/translations.php`: use the `templatePaths` setting in `config/craft/translations-admin.php`

### Removed
- Remove the "Source Language" setting, which has no effect on Craft 6
- Remove the `MessagesService::EVENT_AFTER_ADD_MESSAGE`, `EVENT_AFTER_SAVE_MESSAGES` and `EVENT_AFTER_DELETE_MESSAGES` events: use the new event classes
- Remove `MessagesService::saveMessages()` (deprecated in 4.3.0): use `saveTranslations()`
- Remove the `translations-admin/utilities/missing` site URL: use `actions/translations-admin/utilities/missing`
- The `SourceMessage` and `Message` models aren't Active Record classes anymore (e.g. no `SourceMessage::find()`), and the services aren't Yii components anymore (`Translate::getInstance()->messages` still works). Their methods have typed parameters
- Remove the `DbMessageSource` service, the GraphQL interface, arguments and resolver classes (replaced by `mutation\translate\gql\StaticMessagesQuery`, the GraphQL schema is the same) and the console controller (replaced by the `translations-admin:*` commands)

## 4.4.0 - Unreleased

> [!IMPORTANT]
> - Give the new "Save HTML in translations" permission to the users (other than admins) who need to save translations with HTML
> - Check the new category and language permissions ("Access the “site” category", "Translate “French”", etc.): the update gives every category and site language to the users and groups with access to the plugin, but a category added to the settings or a site language added later must be given to the users who need it
> - Check **Query for static messages** in the GraphQL schemas that query `staticMessages` (Settings → GraphQL → Schemas): the query isn't available to the other schemas anymore, including the public one
> - The plugin's settings are now only for admins: the "Change translations settings" permission is removed
> - The "Delete all database translations" utility is removed: use `php craft translations-admin/utilities/delete`
> - The "Use translations utilities" permission is replaced with "Parse templates" and "Import and export PHP translation files", given by the update to the users and groups that had it

### Added
- Add the "Save HTML in translations" permission: the translations with HTML can change the site and the control panel (e.g. the instructions of the fields), so the users without it (except the admins) can't save, paste or import new or changed translations with HTML
- Add a permission for each category ("Access the “site” category", etc.), like the sections of entries: the messages of a category can only be seen and changed with it, everywhere in the plugin
- Add a permission for each site language ("Translate “French”", etc.): the translations of a language can only be saved, pasted or imported with it, whatever the sites of the language (they share its translations). The other languages are read-only on the messages page, pasting says which languages weren't pasted, and the messages with translations in the other languages can't be deleted
- The "Parse templates" utility parses the chosen categories (all of them by default)
- Add the `php craft translations-admin/utilities/parse` command, which parses the templates like the utility, e.g. in a deploy script
- The `import`, `export` and `parse` commands can be given the categories and languages to handle, like the utilities (e.g. `--category=site --language=fr,fr-CA`): all of them by default
- Saving translations that someone else changed since the page was loaded shows them in a dialog, to keep theirs or save yours, instead of replacing them. The changes to messages someone else deleted meanwhile are dropped, with a notice
- **Craft's MCP server** (Craft 5.12 and later) can read and save the translations (`translations_overview`, `translations_search` and `translations_save` tools), with the permissions of the user (who needs "Access the control panel" and "Access Translations"): e.g. "translate the empty French translations of the site category". Saving only fills the empty translations unless asked to replace them. Nothing changes with the earlier versions of Craft
- The messages page warns while a translation is typed when its placeholders wouldn't be replaced (e.g. `{nom}` instead of the message's `{name}`, a missing `}`, or an apostrophe that makes a placeholder a text in a message formatted with ICU): the site would show the text as it is. A message with such an error is also pointed out
- A **Date Updated** column on the messages page (hidden by default, in the Columns menu): the last change of the message or of one of its translations, sortable
- Choose 50, 100 or 250 translations per page on the messages page, remembered by the browser
- Once the whole page is selected, **Select all N results** selects the messages of every page (matching the search and filters) for the actions, copying and exporting. The footer tells how many are selected

### Changed
- The "Add translations" and "Delete translations" permissions are now named "Add messages" and "Delete messages"
- The "Use translations utilities" permission is replaced with "Parse templates" and "Import and export PHP translation files". The PHP export replaces the files, so like the import it's only for the languages the user can save
- The "Import PHP translations to DB" and "Export DB translations to PHP" utilities are now one "PHP translation files" utility, with Import and Export buttons for the chosen categories and languages (all of them by default)
- The `staticMessages` GraphQL query is only available to the schemas with the new "Query for static messages" option, like Craft's queries (it was available to every schema, including the public one), and to the schemas of users (Craft 5.12 and later) who can access the control panel and the plugin, with only their categories. It only returns the categories of the settings and the site languages
- The errors of the messages page say why the server refused to save, paste or delete (e.g. a missing permission)
- In production, `php craft translations-admin/utilities/delete` asks for confirmation, unless `--force` is passed (without a prompt, e.g. in a deploy script, it needs `--force`)
- Saving translations and importing CSV or PHP files write the translations in batches: e.g. saving 5,000 translations takes about 90 ms instead of 1.1 s, and importing them about 160 ms instead of 1.4 s
- Adding and pasting messages insert their translations in one query instead of two for each language: e.g. pasting 200 messages in a site with two languages takes about 0.7 s instead of 0.9 s
- The messages page and the exports read the messages in batches: a category of 20,000 messages takes about 25% less memory
- The dates of the messages page are shown in the time zone and the language of the user, instead of the database's (UTC)
- The messages page shows 50 translations per page by default, instead of 40
- The selection of the messages page is kept when the page changes; only the messages hidden by the search and filters (or deleted) leave it
- A saved translation stays where it is while the list is sorted by date, until it's sorted or filtered again
- The fields of the messages page are read-only while the category loads, and the screen readers are told it's loading

### Removed
- Remove the "Change translations settings" permission: the settings are saved in the project config, so like Craft's settings they're only for admins (and read-only where admin changes are disallowed)
- Remove the "Delete all database translations" utility: delete the messages of a category on the messages page, or all of them with `php craft translations-admin/utilities/delete`

### Fixed
- Fix the import of the PHP translation files replacing a translation saved by someone else while it ran: it only fills the empty translations
- Fix the install failing in a database shared with another Craft install with a different table prefix: the indexes and the foreign key of new installs are named by Craft, with the table prefix
- Fix the CSV import cutting the values longer than 32,767 characters (the most a spreadsheet cell can have), and adding a long key cut as a new message: a file with such a value is refused
- Fix a page failing when it translates a missing message that the database can't save (e.g. a request param with an invalid character): it's shown, and not added
- Fix a translation starting with an apostrophe and a line break losing its apostrophe when exported to CSV and imported back: the values starting with a line break now also start with an apostrophe in the CSV export
- Fix Shift-click on the messages page replacing the selection with the range: it now adds the range to the selection, or removes it when unchecking
- Fix the "Empty messages" filter and the unsaved changes treating a translation of only non-breaking spaces as empty, unlike the server
- Fix the queue jobs of a long-running worker (e.g. `php craft queue/listen`) translating with the database translations of when the worker read them: each job reads them again

## 4.3.0 - 2026-12-01

> [!IMPORTANT]
> The update merges the messages that were added more than once to the same category into the oldest one. When their translations differ, the most recently updated one that isn't empty is kept, and the others are listed in the migration output and the logs.

### Added
- Add the French translations of the plugin, and make the remaining interface labels translatable
- Add an "Add missing translations from templates only" setting (disabled by default), so the names Craft translates itself in the `site` category (e.g. sites, sections and fields) aren't added as missing translations ([#75](https://github.com/MutationDigitale/craft3-translate/issues/75))
- Add a confirmation before deleting all translations in the Utilities page
- Add a warning before leaving the page or changing category with unsaved changes. Changing category doesn't warn about the changes being saved, and canceling a Back or Forward keeps the browser history
- Add an error on the messages page when the translations can't be loaded
- Add an "Empty in …" filter for each language, to find the messages that aren't translated in a specific language. The "Empty" filter is renamed "Empty in any displayed language"
- Add a "GraphQL cache invalidation" setting (`gqlCacheInvalidation`), to clear only the cached `staticMessages` results instead of every GraphQL result when the translations change ([#111](https://github.com/MutationDigitale/craft3-translate/issues/111))
- Add `MessagesService::saveTranslations()` (like `saveMessages()`, but returns whether all the translations were saved), `importMessages()` and `deleteAllMessages()`

### Changed
- The tables are converted to the database charset (utf8mb4 by default) on MySQL and MariaDB, and new installs create them with it, so translations can contain any character (e.g. emojis) ([#73](https://github.com/MutationDigitale/craft3-translate/issues/73))
- Imports, saves and deletions are done in a database transaction, so they're not partly applied when they fail
- Imports are much faster with many new messages (e.g. 10,000 in under a second instead of more than a minute)
- The Import page lists the accepted language headers, and the import lists the ignored columns
- The CSV exports start with a UTF-8 BOM, so Excel shows the accents correctly, and the quotes in values are only escaped by doubling them, like the CSV standard. The files without a BOM (e.g. the exports of the previous versions) are still read with `\` as the escape character, like before
- Parsing the templates only adds the messages of the configured categories that aren't excluded, and reports how many were added
- The search of the messages page ignores the accents (e.g. `cafe` finds `café`)
- The messages page is faster with large categories, especially when typing a translation and sorting
- The source language can be left empty in the settings, to follow the primary site language
- The `afterSaveMessages` and `afterDeleteMessages` events are also triggered by the imports and the "Delete all" utility
- The console commands return an error exit code on failure, and the PHP translations import and export errors are logged
- The messages page uses Craft's Ctrl+S shortcut (Cmd+S on a Mac), also while the filter or Columns menu is open

### Deprecated
- Deprecate `MessagesService::saveMessages()`, use `saveTranslations()` instead

### Fixed
- Fix a security issue where users with the "Change translations settings" permission could save the settings of other plugins
- Fix a security issue where users without the plugin access permission could use every action of the plugin with the `actions/` URLs
- Fix a security issue where the PHP translations utilities could write and include files outside the translations folder when a category contained slashes
- Fix a security issue where the CSV export was open to formula injection: the values starting with `=`, `+`, `-`, `@`, a tab or a carriage return now start with an apostrophe, so spreadsheet apps don't run them, and the import removes it
- Fix the save and delete actions accepting the messages of categories that aren't in the settings
- Fix the same message being added more than once to a category when several requests added it at the same time: the database now refuses it (unique hash of the category and the message), and the update merges the existing duplicates
- Fix the pages translating a new message with emojis on MySQL and MariaDB failing, or adding the message again on every request ([#73](https://github.com/MutationDigitale/craft3-translate/issues/73))
- Fix the selected messages that weren't displayed anymore (e.g. on another page or hidden by the search) being deleted, copied or exported with the displayed ones. The deletion confirmation and notice now tell how many messages are deleted
- Fix the translations changed without the keyboard (e.g. pasted with the mouse or corrected by the spell checker) not being saved by the Save button and Ctrl+S until the field lost the focus
- Fix the line breaks being saved as `\r\n` in the control panel, so the multi-line keys added there never matched the ones of the templates
- Fix the CSV import matching the columns to the languages by position instead of by header, which saved translations in the wrong languages when the sites or columns had changed. Files without a language header are now refused
- Fix the CSV import accepting the files that aren't CSV (e.g. a `.txt` file, or an image or Excel file renamed `.csv`), which added junk keys
- Fix the CSV import garbling accented characters when the file isn't UTF-8
- Fix the CSV import changing the values: formulas were calculated (e.g. `=1+1` saved as `2`, or the import failing on an invalid one) and numbers reformatted (e.g. `1.50` to `1.5`)
- Fix the CSV import adding the keys with Windows line breaks (`\r\n`) again, with `\n` line breaks. The translations with Windows line breaks are kept as is when they're not modified
- Fix the CSV import page: errors are shown on the page instead of failing, the chosen category stays selected after an import, and the uploaded file is deleted
- Fix the CSV import reporting a success for a file with a quote that isn't closed, which turned the rest of the file into one key: the import fails and tells the line of the quote
- Fix the "Parse templates" utility ignoring the category passed as the first argument (e.g. `'Hello'|t('other')`). A message or category set in a variable (e.g. `'Hello'|t(category)`) can't be known by parsing, so it's skipped
- Fix the "Parse templates" utility ignoring the `{% embed %}` blocks
- Fix the "Parse templates" utility failing on template paths that don't exist
- Fix unsaved changes being lost or shown as saved: the changes made while saving, the ones made before adding, pasting or deleting messages, and the ones that only add or remove spaces
- Fix the messages of the previous category being shown after a quick category change
- Fix the messages added or pasted while a category was loading disappearing from the list, and a deletion completed after changing category clearing the selection of the new category
- Fix the translations saved before leaving the category and coming back being shown with their previous values, which saving again would restore
- Fix the actions failing after changing category without clean URLs
- Fix pasting saving the empty translations as the text `null`, and the `0` translations as empty
- Fix copying unsaved changes that were then discarded
- Fix pasting not reporting the messages already in the category
- Fix the message to add being lost when it couldn't be added
- Fix pasting twice, and showing an error, when the Paste button was clicked twice
- Fix the messages page not loading when the browser blocks the site data
- Fix the pagination starting at 0, going to an empty page, or not going back to the first page after a search, filter, sort or category change
- Fix the layout of the messages page on small screens
- Fix the read-only users being able to edit the translations
- Fix the accessibility of the messages and Import pages: the select all checkbox and the pagination can be used with the keyboard, the translation fields, checkboxes, filter and Columns menus and file input have accessible names, and screen readers announce the sorted column and the current category
- Fix the category links having no URL, so they couldn't be opened in a new tab
- Fix the Export button of the messages page not showing an error when the export failed
- Fix the PHP translations import failing on an invalid file, or adding keys for the values that aren't text (e.g. arrays)
- Fix the messages without translation rows in the database (e.g. added by a migration) missing from the messages page and the exports
- Fix the "Export DB translations to PHP" utility writing files for the languages of removed sites
- Fix the GraphQL caches not being cleared by the imports, utilities and console commands, and the cached `staticMessages` results not listing the missing translations added when the pages are visited or by the "Parse templates" utility (only these results are cleared then, since the new messages have no translation yet)
- Fix the "Add missing translations" setting ignoring the `0` message
- Fix the category URLs treating the category as a regular expression (e.g. `site.forms` also matching `site-forms`)
- Fix the "Excluded messages" setting excluding everything with an empty row
- Fix the settings accepting an empty plugin name: the save is refused, with the error shown on the field
- Fix deleting messages failing, and only partly deleting them, when one of them was already deleted
- Fix the config file example of the README using the `app` category, which replaces Craft's own translations with the database ones (remove `app` from your categories if you copied it)

## 4.2.3 - 2026-06-10

- Update NodeJS packages for css/js assets

## 4.2.2 - 2026-01-27

- Add request check when adding missing translations to support testing frameworks (thank you @boboldehampsink for the PR [#79](https://github.com/MutationDigitale/craft3-translate/pull/79))
- Change permission check from 'addTranslations' to 'saveTranslations' for save button (thank you @boboldehampsink for the PR [#81](https://github.com/MutationDigitale/craft3-translate/pull/81))
- Update phpoffice/phpspreadsheet composer package to 5.4.0

## 4.2.1 - 2025-06-30

- Add support for multiple template paths (thank you @marknotton-yello for the PR [#71](https://github.com/MutationDigitale/craft3-translate/pull/71))
- Add the ability to copy messages from one category to another ([#14](https://github.com/MutationDigitale/craft3-translate/issues/14))

## 4.2.0 - 2025-06-26

- Add the ability to override the source language ([#67](https://github.com/MutationDigitale/craft3-translate/issues/67))
- Make the Categories setting mandatory ([#76](https://github.com/MutationDigitale/craft3-translate/issues/76))
- Allow to see the settings in read only mode

## 4.1.1 - 2025-01-20

- Fixed a missing import

## 4.1.0 - 2025-01-20

- Added a way to exclude some messages to be added automatically to the database (thank you @mnlmaier for the PR ([#68](https://github.com/MutationDigitale/craft3-translate/pull/68))

## 4.0.2 - 2024-04-30

- Fix requirements

## 4.0.1 - 2024-04-29

- Fix issue when changing category if the CP trigger is different from `admin` ([#64](https://github.com/MutationDigitale/craft3-translate/issues/64))

## 4.0.0 - 2024-04-02

- Craft 5 stable release

## 4.0.0-beta.1 - 2024-01-12

- Craft 5 support

## 3.2.3 - 2024-03-07

- Make PHP translations import more robust by importing only configured categories with fallback language (example: `en` for `en-CA`) and only if it exists ([#62](https://github.com/MutationDigitale/craft3-translate/issues/62))

## 3.2.2 - 2024-02-16

- "Import PHP translations to DB" will now import messages for existing source messages if the message is empty in the imported language ([#61](https://github.com/MutationDigitale/craft3-translate/issues/61))

## 3.2.1 - 2024-02-16

- Fix installation for MySQL when `sql_require_primary_key` is `true` ([#60](https://github.com/MutationDigitale/craft3-translate/issues/60))

## 3.2.0 - 2024-01-12

- Added "Date Created" column with the option to hide it
- Added sorting for "Key" and "Date Created" columns
- Move "actions" button to bottom to reflect changes in new Craft CMS
- Allow selecting multiple lines with shift key
- Export button directly in messages list with the ability to select which messages to export

## 3.1.0 - 2024-01-10

> [!IMPORTANT]
> You'll need to update the users' permissions for them to continue to be able to save, add, or delete translations.

- Add "save", "add" and "delete" permissions ([#58](https://github.com/MutationDigitale/craft3-translate/issues/58))
- PHP import for all categories instead of only site ([#57](https://github.com/MutationDigitale/craft3-translate/issues/57))

## 3.0.4 - 2023-10-10

### Fixed
- Sort messages by language code ([#53](https://github.com/MutationDigitale/craft3-translate/pull/53), thanks @duxabilii)

## 3.0.3 - 2023-06-28

### Fixed
- Register DbMessageSource only when plugin is enabled ([#51](https://github.com/MutationDigitale/craft3-translate/issues/51), thanks @goraxan)

## 3.0.2 - 2023-06-01

### Fixed
- Do not export messages in missing site locales ([#50](https://github.com/MutationDigitale/craft3-translate/pull/50), thanks @birdkiwi)

## 3.0.1 - 2022-11-10

### Changed
- Limit the initial number of languages to 5 and keep the choices of languages inside local storage to improve UX when there are many languages ([#41](https://github.com/MutationDigitale/craft-translate/issues/41))

## 3.0.0 - 2022-05-04

### Changed
- Show the languages in the current Control Panel language with the native name after (same behavior as the language menu in the Sites Settings page)

## 3.0.0-beta.1 - 2022-04-20

### Added
- Support for Craft 4

## 2.7.1 - 2022-01-28

### Fixed
- Fixed a bug where translations were not loaded properly ([#37](https://github.com/MutationDigitale/craft3-translate/issues/37)).

## 2.7.0 - 2022-01-27

### Changed
- Performance improvement by preventing unnecessary DB calls for missing translations

## 2.6.1 - 2022-01-12

### Added
- Invalidate Graphql cache when adding, deleting or saving translations ([#36](https://github.com/MutationDigitale/craft3-translate/issues/36)).

## 2.6.0 - 2022-01-07

### Added
- New events `EVENT_AFTER_SAVE_MESSAGES`, `EVENT_AFTER_ADD_MESSAGE` and `EVENT_AFTER_DELETE_MESSAGES`

## 2.5.3 - 2021-12-09

### Fixed
- Fixed a Javascript error happening where a string was undefined when filtering for empty messages

## 2.5.2 - 2021-11-22

### Fixed
- Fixed a Javascript error happening in rare cases where a string was undefined

## 2.5.1 - 2021-11-09

### Changed
- Better bundle JS/CSS

## 2.5.0 - 2021-11-09

### Added
- New dropdown to limit the number of languages that are shown side by side in the overview
- New command `translations-admin/utilities/import` to import all your PHP translations files to your database
- New command `translations-admin/utilities/export` to export all your database translations to PHP files
- New command `translations-admin/utilities/delete` to delete all translations in the database

### Changed
- Updated to Vue 3
- Refactored utilities to services

### Fixed
- Small layout fixes
- Prevent firing an ajax call twice to get the translations
- Export only the DB translations from the categories selected in the settings to PHP files

## 2.4.8 - 2021-10-28

### Fixed
- Fix an error importing translations from templates when another argument than the category is specified ([#35](https://github.com/MutationDigitale/craft3-translate/issues/35))

## 2.4.7 - 2021-09-21

### Fixed
- Fix sql error when installing plugin

## 2.4.6 - 2021-09-20

### Fixed
- Fix "Parse templates" utilities when twig functions/filters are registered only for Site Requests ([#30](https://github.com/MutationDigitale/craft3-translate/issues/30))

## 2.4.5 - 2021-09-14

### Fixed
- Do not throw an error when failing to parse a twig template
- Support table creation w/o primary key ([#33](https://github.com/MutationDigitale/craft3-translate/pull/33) thanks weotch!)

## 2.4.4 - 2021-06-29

### Fixed
- Wrong translation language when primary site isn't English ([#29](https://github.com/MutationDigitale/craft3-translate/issues/29))
- Make translations case-sensitive (Thanks JeroenOnstuimig [#28](https://github.com/MutationDigitale/craft3-translate/pull/28))
- Fix PostgreSQL database error ([#24](https://github.com/MutationDigitale/craft3-translate/issues/24))

## 2.4.3 - 2021-01-15

### Fixed
- Build assets

## 2.4.2 - 2021-01-15

### Fixed
- Fix a type error in the TranslationsList component (Thanks iloginow [#20](https://github.com/MutationDigitale/craft3-translate/pull/20))

## 2.4.1 - 2020-11-05

### Fixed
- "Parse templates" form action redirects to homepage ([#17](https://github.com/MutationDigitale/craft3-translate/issues/17))

## 2.4.0 - 2020-08-25

### Fixed
- Typo in Config file example ([#11](https://github.com/MutationDigitale/craft3-translate/issues/11))

### Changed
- Unique name of exported csv files ([#12](https://github.com/MutationDigitale/craft3-translate/issues/12))

### Removed
- Removed unnecessary "Update translations" permission because of default "Access Translations" permission ([#13](https://github.com/MutationDigitale/craft3-translate/issues/13))

## 2.3.2 - 2020-05-29

### Fixed
- Really fix GraphQL type

## 2.3.1 - 2020-05-29

### Fixed
- Fix GraphQL type

## 2.3.0 - 2020-05-04

### Added
- GraphQL support

## 2.2.0 - 2020-05-01

### Added
- Utility to export your database translations to PHP files ([#4](https://github.com/MutationDigitale/craft3-translate/issues/4))

## 2.1.0 - 2020-05-01

### Added
- Basic CSV import (must be the same format as the export) ([#6](https://github.com/MutationDigitale/craft3-translate/issues/6))

## 2.0.4 - 2020-04-28

### Fixed
- Fixed a javascript error ([#7](https://github.com/MutationDigitale/craft3-translate/issues/7))

## 2.0.3 - 2020-03-13

### Fixed
- Couple of issues when using Parse Templates utility #3

## 2.0.2 - 2020-03-12

### Fixed
- Mobile CSS improvements

## 2.0.1 - 2020-03-12

### Fixed
- Fixed an error when there is just one category

## 2.0.0 - 2020-03-11

### Added
- Support for Craft 3.4

### Changed
- Moved the PHP translations migration to Utilities page instead of on install

## 1.7.1 - 2019-12-12

### Fixed
- Hide settings when adminAllowChanges is false
- Fix interface glitches

## 1.7.0 - 2019-12-10

### Added
- Utility to parse all site templates to add missing translations
- Utility to delete all translations

### Fixed
- Small css alignment fix

## 1.6.2 - 2019-12-10

### Fixed
- Fixed multiline strings issues in CP

## 1.6.1 - 2019-12-09

### Added
- New setting page
- Allow to change plugin name in settings page

### Changed
- Persist navigation between categories
- Refactoring / cleanup

## 1.6.0 - 2019-12-09

> {warning} You'll need to uninstall and re-install the plugin because of the new handle.

### Changed
- Version update for the warning for the new plugin handle

## 1.5.5 - 2019-12-09

### Fixed
- Moved everything to the new plugin handle `translations-admin`.

## 1.5.4 - 2019-12-09

### Fixed
- Fixed translations sources to be the new plugin handle

## 1.5.3 - 2019-12-09

### Fixed
- Updated plugin name and handle to be the same as the plugin store

## 1.5.2 - 2019-12-08

### Added
- Option to disable adding missing translations

## 1.5.1 - 2019-12-08

### Added
- Save on ctrl/meta + s key ([#1](https://github.com/MutationDigitale/craft3-translate/issues/1))

### Changed
- Changed input texts to textarea to allow multiline strings ([#1](https://github.com/MutationDigitale/craft3-translate/issues/1))

### Fixed
- Fixed action url in JS to get translations

## 1.5.0 - 2019-12-04

### Added
- Added a new page to export translations by categories

### Changed
- By default, add missing translations only for site requests. Configurable with the `$addMissingSiteRequestOnly` settings

### Fixed
- Fixed a bug with the fixed element on scroll

## 1.4.9 - 2019-12-04

### Fixed
- Fixed a small JS error

## 1.4.8 - 2019-12-04

### Added
- Added icons

## 1.4.7 - 2019-12-04

### Fixed
- Performance improvements

## 1.4.6 - 2019-12-04

### Fixed
- Fixed a problem when changing category

## 1.4.5 - 2019-12-03

### Fixed
- Fixed an error when there is only one category

## 1.4.4 - 2019-12-02

### Fixed
- Fixed a bug with the checkbox

## 1.4.3 - 2019-12-02

### Changed
- Admin UI improvements

## 1.4.2 - 2019-12-02

### Changed
- Admin UI improvements

## 1.4.1 - 2019-12-02

### Changed
- Removed admin settings ui and use simple array in settings instead

## 1.4.0 - 2019-11-30

### Added
- Allow multiple categories for translations

## 1.3.2 - 2019-11-29

### Fixed
- Minified JS

## 1.3.1 - 2019-11-29

### Added
- Allow to filter empty translations

### Changed
- Performance improvements to loading message
- Performance improvements to search
- Performance improvements to save

### Fixed
- Css fixed for older Craft versions

## 1.3.0 - 2019-11-29

### Added
- Ability to search messages
- Ability to add a new message
- Ability to delete a message
- Pagination

## Changed
- Improvements to admin UI (everything ajax now)

## 1.2.7 - 2019-11-27

### Fixed
- Fixed migrations

## 1.2.6 - 2019-10-21

### Added
- Migrate existing php translations to db translations on install

## 1.2.5 - 2019-10-21

### Fixed
- Fixed how site translations in `app.php` config are registered

## 1.2.4 - 2019-10-21

### Changed
- Automatically register site translations in `app.php` config

## 1.2.3 - 2019-10-18

### Fixed
- Fixed loadMessagesFromDb not returning values

## 1.2.2 - 2019-10-18

### Fixed
- Updated migration to Install migration

## 1.2.1 - 2019-10-18

### Fixed
- Fixed error if tables are not created

## 1.2.0 - 2019-10-16

### Changed
- Use database to store messages
- Translate strings side by side

## 1.1.0 - 2019-03-24

### Added
- Added specific permission to edit translations

## 1.0.12 - 2018-11-17

### Fixed
- Allow plugin name translation

## 1.0.11 - 2018-10-25

### Fixed
- Ignore the sites and use only the locales

## 1.0.10 - 2018-10-24

### Fixed
- Fixed admin page when site handle is different from language

## 1.0.9 - 2018-10-23

### Changed
- New repository and remove [] from auto-translated strings

## 1.0.8 - 2018-04-16

### Changed
- Release for Craft Stable

## 1.0.7 - 2018-03-21

### Fixed
- Changed composer.json

## 1.0.6 - 2018-02-21

### Fixed
- Create site folder if it doesn't exist

## 1.0.5 - 2018-02-21

### Fixed
- Fixed double CP section

## 1.0.4 - 2018-02-21

### Changed
- Changed composer.json

## 1.0.3 - 2018-02-21

### Added
- Added readme

## 1.0.2 - 2018-02-21

### Added
- Added changelog

## 1.0.1 - 2018-01-10

### Changed
- Improved UI

## 1.0.0 - 2018-01-10

### Added
- Initial Release
