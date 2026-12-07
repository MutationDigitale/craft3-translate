<?php

/**
 * Exports translations to CSV, modifies the file like a translator would, and imports it back.
 */

use CraftCms\Cms\User\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use mutation\translate\models\Message;
use mutation\translate\models\SourceMessage;
use mutation\translate\Translate;

const CSV_BOM = "\xEF\xBB\xBF";

beforeEach(function () {
    // The files of these tests have HTML (e.g. `<a href=…>`): an admin can save it (see ImportCsvTest for the other users)
    $this->actingAs(User::factory()->admin()->create());
    $this->csvDir = sys_get_temp_dir().'/translations-admin-csv-'.bin2hex(random_bytes(4));
    File::ensureDirectoryExists($this->csvDir);

    $messages = Translate::getInstance()->messages;
    $messages->addMessage('Translated', 'site', ['en-US' => 'Translated EN', 'fr-CA' => 'Traduit']);
    $messages->addMessage('Untranslated', 'site');
    $messages->addMessage('To clear', 'site', ['en-US' => 'Clear me', 'fr-CA' => 'Efface-moi']);
    $messages->addMessage('=SUM(A1:A2)', 'site', ['fr-CA' => '-5 % de rabais']);
    $messages->addMessage("Multi\nline, \"quoted\" 🎉", 'site', ['fr-CA' => "Ligne 1\nLigne 2, « guillemets »"]);
    $messages->addMessage('Other category', 'emails', ['fr-CA' => 'Autre']);
});

afterEach(function () {
    File::deleteDirectory($this->csvDir);
});

/**
 * Imports CSV content in a category, like the import page
 *
 * @param  string[]|null  $languages
 */
function csvImport(string $content, string $category = 'site', ?array $languages = null): array
{
    $file = test()->csvDir.'/'.uniqid('import-', true).'.csv';
    file_put_contents($file, $content);

    return Translate::getInstance()->import->importCsv($file, $category, $languages);
}

function csvExport(string $category = 'site', array $ids = []): string
{
    return Translate::getInstance()->export->exportCsv($category, $ids);
}

/**
 * Writes rows as CSV, like a spreadsheet app
 */
function csvContent(array $rows, string $delimiter = ',', string $lineEnding = "\r\n"): string
{
    $fp = fopen('php://memory', 'w+');
    foreach ($rows as $row) {
        fputcsv($fp, $row, $delimiter, '"', '', $lineEnding);
    }
    rewind($fp);

    return stream_get_contents($fp);
}

function csvParse(string $csv): array
{
    $fp = fopen('php://memory', 'w+');
    fwrite($fp, str_starts_with($csv, CSV_BOM) ? substr($csv, strlen(CSV_BOM)) : $csv);
    rewind($fp);
    $rows = [];
    while (($row = fgetcsv($fp, null, ',', '"', '')) !== false) {
        $rows[] = $row;
    }

    return $rows;
}

/**
 * The rows of an export after the headers, indexed by their first column
 */
function csvExportedRows(string $category = 'site'): array
{
    return array_column(array_slice(csvParse(csvExport($category)), 1), null, 0);
}

/**
 * The translations of a category, by message and language (an empty translation is null)
 *
 * @param  string[]|null  $languages  Only these languages
 * @return array<string, array<string, string|null>>
 */
function csvSnapshot(string $category = 'site', ?array $languages = null): array
{
    $messages = [];
    foreach (Translate::getInstance()->sourceMessage->getSourceMessagesArrayByCategory($category) as $sourceMessage) {
        $translations = array_map(fn ($translation) => $translation === '' ? null : $translation, $sourceMessage['languages']);
        $messages[$sourceMessage['message']] = $languages === null ? $translations : array_intersect_key($translations, array_flip($languages));
    }
    ksort($messages);

    return $messages;
}

/**
 * The IDs of the source messages with this exact message (case and line breaks included)
 *
 * @return int[]
 */
function csvSourceMessageIds(string $message, string $category = 'site'): array
{
    return DB::table(SourceMessage::TABLE)->where('category', $category)->orderBy('id')->get(['id', 'message'])
        ->filter(fn ($row) => $row->message === $message)
        ->map(fn ($row) => (int) $row->id)
        ->values()
        ->all();
}

/**
 * The translation of a message as stored in the database, or false when it has no translation row
 */
function csvStored(string $message, string $language, string $category = 'site'): string|null|false
{
    $ids = csvSourceMessageIds($message, $category);
    if ($ids === []) {
        return false;
    }
    $row = DB::table(Message::TABLE)->where('id', $ids[0])->where('language', $language)->first();

    return $row ? $row->translation : false;
}

/**
 * Inserts a message and its translations directly in the database, like rows added by a previous version (e.g. with \r\n)
 *
 * @param  array<string, string|null>  $translations
 */
function csvInsertRaw(string $category, string $message, array $translations = []): int
{
    $now = '2020-01-01 00:00:00';
    $id = (int) DB::table(SourceMessage::TABLE)->insertGetId([
        'category' => $category,
        'message' => $message,
        'dateCreated' => $now,
        'dateUpdated' => $now,
        'uid' => (string) Str::uuid(),
    ]);
    foreach ($translations as $language => $translation) {
        DB::table(Message::TABLE)->insert([
            'id' => $id,
            'language' => $language,
            'translation' => $translation,
            'dateCreated' => $now,
            'dateUpdated' => $now,
            'uid' => (string) Str::uuid(),
        ]);
    }

    return $id;
}

/**
 * Asserts that importing a file fails with a message starting with a text, and changes nothing
 */
function csvExpectRefused(string $content, string $messageStart): void
{
    $before = csvSnapshot();

    expect(fn () => csvImport($content))->toThrow(function (InvalidArgumentException $e) use ($messageStart) {
        expect($e->getMessage())->toStartWith($messageStart);
    })
        // Not even the rows before the error
        ->and(csvSnapshot())->toBe($before);
}

it('exports the messages of a category with the language names as headers', function () {
    $csv = csvExport();

    // With a BOM, so Excel reads the file as UTF-8
    expect($csv)->toStartWith(CSV_BOM.'Key,');
    $rows = csvParse($csv);
    // The same headers as the previous versions: the native names, in the order of the locale IDs
    expect($rows[0])->toBe(['Key', 'English (United States)', 'français', 'français (Canada)']);
    $byKey = array_column(array_slice($rows, 1), null, 0);
    expect($byKey)->toHaveCount(5)
        ->and($byKey['Translated'])->toBe(['Translated', 'Translated EN', '', 'Traduit'])
        ->and($byKey['Untranslated'])->toBe(['Untranslated', '', '', ''])
        // The values that would be run as formulas are escaped
        ->and($byKey["'=SUM(A1:A2)"])->toBe(["'=SUM(A1:A2)", '', '', "'-5 % de rabais"])
        ->and($byKey["Multi\nline, \"quoted\" 🎉"][3])->toBe("Ligne 1\nLigne 2, « guillemets »");
});

it('exports the selected messages in the order of the selection', function () {
    $ids = [csvSourceMessageIds('To clear')[0], csvSourceMessageIds('Translated')[0], 999999];

    $rows = csvParse(csvExport('site', $ids));

    expect(array_column(array_slice($rows, 1), 0))->toBe(['To clear', 'Translated']);
});

it('changes nothing when an unmodified export is imported', function () {
    $before = csvSnapshot();

    $result = csvImport(csvExport());

    expect($result)->toBe(['created' => 0, 'added' => 0, 'updated' => 0, 'ignoredColumns' => []])
        ->and(csvSnapshot())->toBe($before);
});

it('imports an export modified by a translator', function () {
    $rows = csvParse(csvExport());
    array_shift($rows);
    $rows = array_column($rows, null, 0);

    // Key, en-US, fr, fr-CA
    $rows['Translated'][3] = 'Traduit (révisé)';             // updated
    $rows['Untranslated'][1] = 'Now translated';             // added
    $rows['Untranslated'][3] = 'Maintenant traduit';         // added
    $rows['To clear'][1] = '';                               // cleared
    $rows['To clear'][3] = '   ';                            // cleared (blank)
    $rows["'=SUM(A1:A2)"][1] = '@formula EN';                // added, not run as a formula
    $rows["Multi\nline, \"quoted\" 🎉"][3] = '  espaces  ';  // updated, spaces kept
    $rows[] = ['New key', 'New EN', '', 'Nouveau'];          // created, 2 added
    $rows[] = ['new key', '', '', 'Variante minuscule'];     // created (different case), 1 added
    $rows[] = ['Twice', 'First', '', 'Premier'];             // created
    $rows[] = ['Twice', 'First', '', 'Deuxième'];            // … the last row wins: 2 added
    $rows[] = ['', 'No key', '', 'Pas de clé'];              // skipped

    // Columns reordered, without French, and an extra column, like a translator would do in a spreadsheet
    $content = csvContent(array_merge(
        [['Key', 'Notes', 'fr-CA', 'en-US']],
        array_map(fn ($row) => [$row[0], 'note', $row[3], $row[1]], array_values($rows)),
    ));

    expect(csvImport($content))->toBe(['created' => 3, 'added' => 8, 'updated' => 4, 'ignoredColumns' => ['Notes']])
        ->and(csvSnapshot('site', ['en-US', 'fr-CA']))->toBe([
            '=SUM(A1:A2)' => ['en-US' => '@formula EN', 'fr-CA' => '-5 % de rabais'],
            "Multi\nline, \"quoted\" 🎉" => ['en-US' => null, 'fr-CA' => '  espaces  '],
            'New key' => ['en-US' => 'New EN', 'fr-CA' => 'Nouveau'],
            'To clear' => ['en-US' => null, 'fr-CA' => null],
            'Translated' => ['en-US' => 'Translated EN', 'fr-CA' => 'Traduit (révisé)'],
            'Twice' => ['en-US' => 'First', 'fr-CA' => 'Deuxième'],
            'Untranslated' => ['en-US' => 'Now translated', 'fr-CA' => 'Maintenant traduit'],
            'new key' => ['en-US' => null, 'fr-CA' => 'Variante minuscule'],
        ])
        // The language without a column is untouched, and so are the other categories
        ->and(array_filter(array_column(csvSnapshot('site', ['fr']), 'fr')))->toBe([])
        ->and(csvStored('Other category', 'fr-CA', 'emails'))->toBe('Autre');

    // Importing the same file again changes nothing
    expect(csvImport($content))->toBe(['created' => 0, 'added' => 0, 'updated' => 0, 'ignoredColumns' => ['Notes']]);

    // A new export of the result round-trips exactly
    $before = csvSnapshot();
    expect(csvImport(csvExport()))->toBe(['created' => 0, 'added' => 0, 'updated' => 0, 'ignoredColumns' => []])
        ->and(csvSnapshot())->toBe($before);
});

it('escapes the formulas in the export, and imports them back as they were', function (string $value, string $exported) {
    Translate::getInstance()->messages->addMessage($value, 'emails', ['fr-CA' => $value]);

    expect(csvExportedRows('emails')[$exported])->toBe([$exported, '', '', $exported]);

    $before = csvSnapshot('emails');
    $result = csvImport(csvExport('emails'), 'emails');
    expect($result['created'] + $result['added'] + $result['updated'])->toBe(0)
        ->and(csvSnapshot('emails'))->toBe($before)
        ->and(csvStored($value, 'fr-CA', 'emails'))->toBe($value);
})->with([
    'equals' => ['=HYPERLINK("http://example.com","x")', '\'=HYPERLINK("http://example.com","x")'],
    'plus' => ['+1+1', "'+1+1"],
    'minus' => ['-2+3', "'-2+3"],
    'at' => ['@SUM(A1)', "'@SUM(A1)"],
    'tab' => ["\t=1+1", "'\t=1+1"],
    // Read as `'\nText` by the CSV reader
    'carriage return and line feed' => ["\r\nText", "'\r\nText"],
    'carriage return' => ["\rText", "'\rText"],
    'line feed' => ["\nText", "'\nText"],
    'already escaped' => ["'=1+1", "''=1+1"],
    'apostrophe only' => ["'quoted'", "'quoted'"],
    'formula character inside' => ['a=b', 'a=b'],
]);

it('keeps the apostrophe of a value starting with an apostrophe and a line feed', function () {
    Translate::getInstance()->messages->addMessage('Apostrophe', 'emails', ['fr-CA' => "'\nTexte"]);

    csvImport(csvExport('emails'), 'emails');

    expect(csvStored('Apostrophe', 'fr-CA', 'emails'))->toBe("'\nTexte");
});

it('updates a translation of a key starting with a carriage return', function () {
    csvInsertRaw('site', "\r\nLeading line break", ['fr-CA' => "\r\nAncien"]);

    $rows = csvParse(csvExport());
    $header = array_shift($rows);
    $rows = array_column($rows, null, 0);
    expect($rows["'\r\nLeading line break"][3])->toBe("'\r\nAncien");
    $rows["'\r\nLeading line break"][3] = "'\r\nNouveau";

    $result = csvImport(csvContent(array_merge([$header], array_values($rows))));

    expect($result)->toBe(['created' => 0, 'added' => 0, 'updated' => 1, 'ignoredColumns' => []])
        // Without the apostrophe
        ->and(csvStored("\r\nLeading line break", 'fr-CA'))->toBe("\nNouveau")
        // The key isn't added again with the apostrophe
        ->and(csvSourceMessageIds("'\nLeading line break"))->toBe([]);
});

it('removes the apostrophes typed before formulas in spreadsheets', function () {
    // E.g. typed by a translator so the spreadsheet app keeps the value as text
    csvImport(csvContent([['Key', 'fr-CA'], ["'=Key", "'-5 %"], ["'Quoted", "'quoted'"]]));

    expect(csvStored('=Key', 'fr-CA'))->toBe('-5 %')
        // Other apostrophes are kept
        ->and(csvStored("'Quoted", 'fr-CA'))->toBe("'quoted'");
});

it('imports the values as typed, not as formulas or numbers', function () {
    // An invalid formula made the import fail
    csvImport(csvContent([
        ['Key', 'en-US', 'fr-CA'],
        ['=1+1', '=SUM(A1)', '=foo('],
        ['007', '1.50', '1e3'],
    ]));

    expect(csvStored('=1+1', 'en-US'))->toBe('=SUM(A1)')
        ->and(csvStored('=1+1', 'fr-CA'))->toBe('=foo(')
        ->and(csvStored('007', 'en-US'))->toBe('1.50')
        ->and(csvStored('007', 'fr-CA'))->toBe('1e3');
});

it('imports an export in another category', function () {
    csvImport(csvExport(), 'emails');

    expect(csvStored('Translated', 'fr-CA', 'emails'))->toBe('Traduit')
        ->and(DB::table(SourceMessage::TABLE)->where('category', 'emails')->count())->toBe(6)
        ->and(DB::table(SourceMessage::TABLE)->where('category', 'site')->count())->toBe(5);
});

it('reads the formats of the spreadsheet apps', function (string $delimiter, string $encoding, bool $bom, string $lineEnding) {
    $translation = 'Accents éàçÉ « guillemets » €';
    $content = csvContent([['Key', 'en-US', 'fr-CA'], ['Translated', 'Translated EN', $translation]], $delimiter, $lineEnding);
    $content = match ($encoding) {
        'UTF-8' => ($bom ? CSV_BOM : '').$content,
        'UTF-16LE' => "\xFF\xFE".mb_convert_encoding($content, 'UTF-16LE', 'UTF-8'),
        default => mb_convert_encoding($content, $encoding, 'UTF-8'),
    };

    csvImport($content);

    expect(csvStored('Translated', 'fr-CA'))->toBe($translation)
        ->and(csvStored('Translated', 'en-US'))->toBe('Translated EN');
})->with([
    'UTF-8 with BOM, commas (export)' => [',', 'UTF-8', true, "\r\n"],
    'UTF-8 without BOM, LF (Google Sheets, Numbers)' => [',', 'UTF-8', false, "\n"],
    'semicolons (Excel in French)' => [';', 'UTF-8', true, "\r\n"],
    'tabs' => ["\t", 'UTF-8', false, "\n"],
    'Windows-1252 (Excel "CSV (Comma delimited)")' => [',', 'Windows-1252', false, "\r\n"],
    'Windows-1252 with semicolons' => [';', 'Windows-1252', false, "\r\n"],
    'UTF-16 with tabs' => ["\t", 'UTF-16LE', true, "\r\n"],
]);

it('matches the headers to the site languages, and reports the ignored columns', function (array $header, array $expected, array $ignoredColumns) {
    $result = csvImport(csvContent([$header, array_merge(['Header test'], array_fill(0, count($header) - 1, 'value'))]));

    expect($result['ignoredColumns'])->toBe($ignoredColumns);
    foreach (['en-US', 'fr', 'fr-CA'] as $language) {
        expect(csvStored('Header test', $language) ?: false)->toBe($expected[$language] ?? false, $language);
    }
})->with([
    'language IDs' => [['Key', 'fr-CA', 'en-US', 'fr'], ['en-US' => 'value', 'fr' => 'value', 'fr-CA' => 'value'], []],
    'case-insensitive' => [['Key', 'FR-ca', 'EN-us', 'FR'], ['en-US' => 'value', 'fr' => 'value', 'fr-CA' => 'value'], []],
    'native names (exports of previous versions)' => [['Key', 'English (United States)', 'français', 'français (Canada)'], ['en-US' => 'value', 'fr' => 'value', 'fr-CA' => 'value'], []],
    'English names' => [['Key', 'French (Canada)', 'English (United States)', 'French'], ['en-US' => 'value', 'fr' => 'value', 'fr-CA' => 'value'], []],
    'names in the other site languages' => [['Key', 'anglais (États-Unis)'], ['en-US' => 'value'], []],
    'case and spaces' => [['Key', '  FRANÇAIS   (canada) ', "english\u{A0}(united states)"], ['en-US' => 'value', 'fr-CA' => 'value'], []],
    'the first column of a language wins' => [['Key', 'Français', 'French', 'fr', 'Deutsch', 'fr-CA'], ['fr' => 'value', 'fr-CA' => 'value'], ['French', 'fr', 'Deutsch']],
    'only one language' => [['Key', 'fr-CA'], ['fr-CA' => 'value'], []],
    'unknown and empty columns' => [['Key', 'fr-CA', 'Notes', '', 'de'], ['fr-CA' => 'value'], ['Notes', 'de']],
]);

it('doesn’t import a file without a language column', function (array $rows) {
    $before = csvSnapshot();

    expect(fn () => csvImport(csvContent($rows)))->toThrow(function (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain('“English (United States)”')->toContain('“en-US”');
    });

    // Not even the keys: the columns aren't imported by position
    expect(csvSnapshot())->toBe($before)
        ->and(csvSourceMessageIds('New key'))->toBe([]);
})->with([
    'unrecognized headers' => [[['Key', 'English', 'Deutsch'], ['New key', 'In English', 'Auf Deutsch']]],
    'only the key' => [[['Key'], ['New key']]],
    'no header row' => [[['New key', 'In English', 'En français']]],
]);

it('always reads the first column as the key', function () {
    // Like the previous versions, even when its header is a language
    csvImport(csvContent([['English (United States)', 'français (Canada)'], ['Hello', 'Bonjour']]));

    expect(csvStored('Hello', 'fr-CA'))->toBe('Bonjour')
        ->and(csvStored('Hello', 'en-US'))->toBeNull();
});

it('uses the first column of a language', function () {
    $result = csvImport(csvContent([['Key', 'fr-CA', 'français (Canada)'], ['Twice', 'Premier', 'Second']]));

    expect(csvStored('Twice', 'fr-CA'))->toBe('Premier')
        ->and($result['ignoredColumns'])->toBe(['français (Canada)']);
});

it('only imports the given languages, and refuses a file with only other languages', function () {
    $result = csvImport(csvContent([['Key', 'en-US', 'fr', 'Notes'], ['Translated', 'Changed EN', 'Traduit FR', 'x']]), 'site', ['fr']);

    expect(csvStored('Translated', 'fr'))->toBe('Traduit FR')
        ->and(csvStored('Translated', 'en-US'))->toBe('Translated EN')
        // Told like the other ignored columns
        ->and($result['ignoredColumns'])->toBe(['en-US', 'Notes']);

    expect(fn () => csvImport(csvContent([['Key', 'en-US', 'français (Canada)'], ['Translated', 'Changed EN', 'Changé']]), 'site', ['fr']))
        ->toThrow(InvalidArgumentException::class, 'You aren’t allowed to save the translations of the languages of this file (en-US, fr-CA).');
    expect(csvStored('Translated', 'en-US'))->toBe('Translated EN')
        ->and(csvStored('Translated', 'fr-CA'))->toBe('Traduit');
});

it('doesn’t add again the keys with Windows line breaks', function () {
    // E.g. added by a template saved with Windows line breaks, or by the control panel of the previous versions
    csvInsertRaw('site', "Windows\r\nline breaks", ['fr-CA' => 'Ancien']);
    csvInsertRaw('site', "Both\r\nline breaks", ['fr-CA' => 'CRLF']);
    csvInsertRaw('site', "Both\nline breaks", ['fr-CA' => 'LF']);

    // The CSV reader gives the line breaks of the keys as \n
    $result = csvImport(csvContent([
        ['Key', 'fr-CA'],
        ["Windows\r\nline breaks", 'Nouveau'],
        ["Both\nline breaks", 'LF modifié'],
    ]));

    expect($result['created'])->toBe(0)
        ->and(csvStored("Windows\r\nline breaks", 'fr-CA'))->toBe('Nouveau')
        ->and(csvSourceMessageIds("Windows\nline breaks"))->toBe([])
        // The exact key first
        ->and(csvStored("Both\nline breaks", 'fr-CA'))->toBe('LF modifié')
        ->and(csvStored("Both\r\nline breaks", 'fr-CA'))->toBe('CRLF');
});

it('doesn’t update the translations with Windows line breaks from an unmodified export', function () {
    // E.g. saved by the control panel of the previous versions
    csvInsertRaw('site', 'Windows translations', ['en-US' => "Line 1\r\nLine 2", 'fr-CA' => "Ligne 1\r\nLigne 2"]);
    $before = csvSnapshot();

    // The CSV reader gives the line breaks of the values as \n
    expect(csvImport(csvExport()))->toBe(['created' => 0, 'added' => 0, 'updated' => 0, 'ignoredColumns' => []])
        ->and(csvSnapshot())->toBe($before);

    $result = csvImport(csvContent([['Key', 'en-US', 'fr-CA'], ['Windows translations', "Line 1\nLine 2", "Ligne 1\nLigne 2 modifiée"]]));

    expect($result['updated'])->toBe(1)
        ->and(csvStored('Windows translations', 'en-US'))->toBe("Line 1\r\nLine 2")
        // A modified translation is saved
        ->and(csvStored('Windows translations', 'fr-CA'))->toBe("Ligne 1\nLigne 2 modifiée");
});

it('reads a file with code-like content as CSV', function () {
    csvImport(csvContent([['Key', 'en-US', 'fr-CA'], ['#include <stdio.h>', 'int main() {', '}']]));

    expect(csvStored('#include <stdio.h>', 'fr-CA'))->toBe('}');
});

it('refuses the files that aren’t text', function (string $content) {
    csvExpectRefused($content, 'The file isn’t a CSV file.');
})->with([
    'image' => ["\x89PNG\r\n\x1A\n\x00\x00\x00\rIHDR\x00\x00\x00\x01"],
    'Excel file (zip)' => ["PK\x03\x04\x14\x00\x06\x00\x08\x00\x00\x00!\x00[Content_Types].xml"],
    'CSV with a null byte' => ["Key,fr-CA\nHello,Bon\x00jour\n"],
]);

it('gives the same headers in every control panel language', function () {
    $expected = [
        'en-US' => ['English (United States)', 'anglais (États-Unis)', 'en-US'],
        'fr' => ['français', 'French', 'fr'],
        'fr-CA' => ['français (Canada)', 'French (Canada)', 'fr-CA'],
    ];

    foreach (['en-US', 'fr-CA', 'de-DE'] as $controlPanelLanguage) {
        app()->setLocale($controlPanelLanguage);
        expect(Translate::getInstance()->import->getLanguageHeaders())->toBe($expected, $controlPanelLanguage);
    }
});

it('refuses a file with an unclosed quote', function () {
    csvExpectRefused("Key,fr-CA\nQA ok,ok\n\"QA unclosed,x\nQA after,ok\n", 'The quote on line 3 of the file isn’t closed.');
});

it('refuses the unclosed quotes after spaces or other delimiters', function (string $content, int $line) {
    csvExpectRefused($content, "The quote on line {$line} of the file isn’t closed.");
})->with([
    'space after the delimiter' => ["Key,fr-CA\nQA ok,ok\nQA unclosed, \"x\nQA after,ok\n", 3],
    'tab after the delimiter' => ["Key,fr-CA\nQA unclosed,\t\"x\nQA after,ok\n", 2],
    'spaces at the start of a line' => ["Key,fr-CA\nQA ok,ok\n  \"QA unclosed,x\nQA after,ok\n", 3],
    'pipe delimiter' => ["Key|fr-CA\nQA ok|ok\nQA unclosed|\"x\nQA after|ok\nQA last|ok\n", 3],
    'escaped quote without a BOM' => ["Key,fr-CA\nQA ok,ok\n\"QA unclosed\\\",x\nQA after,ok\n", 3],
]);

it('reads the closed quotes after spaces', function () {
    $result = csvImport("Key,fr-CA\nQA spaced, \"Dis \"\"salut\"\"\"\nQA after,ok\n");

    expect($result['created'])->toBe(2)
        ->and(csvStored('QA spaced', 'fr-CA'))->toBe('Dis "salut"')
        ->and(csvStored('QA after', 'fr-CA'))->toBe('ok');
});

it('reads the quotes in values', function () {
    $result = csvImport(CSV_BOM."Key,fr-CA\nScreen,Écran 5\" et 7\"\n\"Say \"\"hi\"\"\",\"Dis \"\"salut\"\"\"\n\"Multi\nline\",x\n");

    expect($result['created'])->toBe(3)
        // The quotes inside a value that isn't quoted are characters
        ->and(csvStored('Screen', 'fr-CA'))->toBe('Écran 5" et 7"')
        ->and(csvStored('Say "hi"', 'fr-CA'))->toBe('Dis "salut"')
        ->and(csvStored("Multi\nline", 'fr-CA'))->toBe('x');
});

it('reads the backslashes of the exports of the previous versions', function () {
    // Written like the exports of 4.2 and before: without a BOM, with PHP's default escape character (a `\"` in a value
    // isn't doubled)
    $fp = fopen('php://memory', 'w+');
    foreach ([
        ['Key', 'fr-CA'],
        ['QA link', '<a href=\"x\">lien</a>'],
        ['QA ends with \"', 'fin\"'],
        ['QA backslash', 'C:\dossier\fichier'],
        ['QA quotes', 'Dis "salut"'],
        ['QA after', 'ok'],
    ] as $row) {
        fputcsv($fp, $row, ',', '"', '\\');
    }
    rewind($fp);

    $result = csvImport(stream_get_contents($fp));

    expect($result['created'])->toBe(5)
        ->and(csvStored('QA link', 'fr-CA'))->toBe('<a href=\"x\">lien</a>')
        ->and(csvStored('QA ends with \"', 'fr-CA'))->toBe('fin\"')
        ->and(csvStored('QA backslash', 'fr-CA'))->toBe('C:\dossier\fichier')
        ->and(csvStored('QA quotes', 'fr-CA'))->toBe('Dis "salut"')
        // Not swallowed by the value before
        ->and(csvStored('QA after', 'fr-CA'))->toBe('ok');
});

it('reads the backslashes as characters in the files with a BOM', function () {
    // Like the exports since 4.3 and the spreadsheet apps: the quotes are doubled, a backslash is a character
    $result = csvImport(CSV_BOM."Key,fr-CA\n\"QA link\",\"<a href=\\\"\"x\\\"\">\"\n\"QA ends with \\\",\"fin\\\"\"\"\nQA after,ok\n");

    expect($result['created'])->toBe(3)
        ->and(csvStored('QA link', 'fr-CA'))->toBe('<a href=\"x\">')
        ->and(csvStored('QA ends with \\', 'fr-CA'))->toBe('fin\"')
        ->and(csvStored('QA after', 'fr-CA'))->toBe('ok');
});

it('refuses a file that can’t be read', function () {
    expect(fn () => Translate::getInstance()->import->importCsv(sys_get_temp_dir().'/does-not-exist.csv', 'site'))
        ->toThrow(InvalidArgumentException::class, 'The file couldn’t be read as a CSV file.');
});

it('exports a large selection posted as JSON, in its order', function () {
    $translated = csvSourceMessageIds('Translated')[0];
    $toClear = csvSourceMessageIds('To clear')[0];
    // More IDs than the `max_input_vars` of a form (1000 by default)
    $ids = [$toClear, ...range(900000, 901500), $translated];

    $response = $this->postJson(actionUrl('export/export'), ['category' => 'site', 'sourceMessageId' => $ids])
        ->assertOk()
        ->assertDownload('translations-site.csv');

    $rows = csvParse($response->streamedContent());
    expect(array_column(array_slice($rows, 1), 0))->toBe(['To clear', 'Translated']);
});

it('exports the whole category without a selection', function () {
    $response = $this->post(actionUrl('export/export'), ['category' => 'site'])->assertOk();

    expect(array_slice(csvParse($response->streamedContent()), 1))->toHaveCount(5);
});

it('refuses a file with a value cut by the CSV reader, instead of saving it cut', function () {
    $long = str_repeat('a', 40000);
    addMessage('Policy', ['fr' => $long], 'emails');
    $csv = csvExport('emails');
    $row = array_search('Policy', array_column(csvParse($csv), 0), true) + 1;
    $count = DB::table(SourceMessage::TABLE)->count();

    // E.g. an export of a translation longer than a spreadsheet cell can be
    expect(fn () => csvImport($csv, 'emails'))
        ->toThrow(InvalidArgumentException::class, "A value on row {$row} of the file is too long");
    expect(csvStored('Policy', 'fr', 'emails'))->toBe($long)
        ->and(DB::table(SourceMessage::TABLE)->count())->toBe($count);
});
