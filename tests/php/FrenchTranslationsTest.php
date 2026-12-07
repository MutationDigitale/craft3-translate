<?php

/**
 * Every text of the plugin has a French translation, and the translations are valid messages.
 */

use function CraftCms\Cms\t;

function frenchTranslations(): array
{
    return require dirname(__DIR__, 2).'/lang/fr/translations-admin.php';
}

/**
 * Returns the texts of a PHP file translated in the plugin category: the `t()` calls with `translations-admin` (or `$c`, its
 * variable in Translate.php), the `I18N::prep()` ones, and the errors of MessagesController::translationErrorResponse()
 *
 * @return array{0: string[], 1: string[]} The texts, and the places of the calls without a literal text
 */
function frenchPhpTexts(string $file): array
{
    $tokens = array_values(array_filter(token_get_all(file_get_contents($file)), fn ($token) => ! is_array($token) || ! in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
    $literal = fn ($token) => is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING ? eval("return {$token[1]};") : null;
    $texts = [];
    $dynamic = [];

    foreach ($tokens as $i => $token) {
        if (! is_array($token) || $token[0] !== T_STRING || ($tokens[$i + 1] ?? null) !== '(') {
            continue;
        }
        $previous = $tokens[$i - 1] ?? null;
        $previousType = is_array($previous) ? $previous[0] : $previous;
        $isFunction = $token[1] === 't' && ! in_array($previousType, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_USE], true);
        $isPrep = $token[1] === 'prep' && $previousType === T_DOUBLE_COLON;
        $isErrorResponse = $token[1] === 'translationErrorResponse' && $previousType === T_OBJECT_OPERATOR;
        if (! $isFunction && ! $isPrep && ! $isErrorResponse) {
            continue;
        }

        // The arguments of the call (their tokens at its first level)
        $depth = 0;
        $args = [[]];
        for ($j = $i + 1; $j < count($tokens); $j++) {
            $current = $tokens[$j];
            if (in_array($current, ['(', '[', '{'], true) || (is_array($current) && in_array($current[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                if (++$depth === 1) {
                    continue;
                }
            } elseif (in_array($current, [')', ']', '}'], true) && --$depth === 0) {
                break;
            }
            if ($depth === 1 && $current === ',') {
                $args[] = [];

                continue;
            }
            $args[count($args) - 1][] = $current;
        }

        if ($isErrorResponse) {
            $text = count($args[1] ?? []) === 1 ? $literal($args[1][0]) : null;
            if ($text !== null) {
                $texts[] = $text;
            } else {
                $dynamic[] = basename($file).':'.$token[2];
            }

            continue;
        }

        $inPluginCategory = false;
        foreach (array_slice($args, 1) as $arg) {
            foreach ($arg as $argToken) {
                if ($literal($argToken) === 'translations-admin' || (is_array($argToken) && $argToken[0] === T_VARIABLE && $argToken[1] === '$c')) {
                    $inPluginCategory = true;
                }
            }
        }
        if (! $inPluginCategory) {
            continue;
        }

        $text = count($args[0]) === 1 ? $literal($args[0][0]) : null;
        if ($text !== null) {
            $texts[] = $text;
        } else {
            $dynamic[] = basename($file).':'.$token[2];
        }
    }

    return [$texts, $dynamic];
}

/**
 * The texts of the PHP sources and of the Vue and JavaScript ones (`t('…')`, the `translate` helper imported as `t`)
 *
 * @return string[]
 */
function frenchSourceTexts(): array
{
    $root = dirname(__DIR__, 2);
    $texts = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/src", FilesystemIterator::SKIP_DOTS)) as $file) {
        if (str_ends_with($file, '.php')) {
            [$fileTexts, $dynamic] = frenchPhpTexts((string) $file);
            // translationErrorResponse() translates its argument: its texts are found at its calls
            expect(array_filter($dynamic, fn ($place) => ! str_starts_with($place, 'MessagesController.php')))->toBe([], 'Calls without a literal text');
            array_push($texts, ...$fileTexts);
        }
    }

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/assets", FilesystemIterator::SKIP_DOTS)) as $file) {
        if (! preg_match('/\.(vue|js)$/', $file)) {
            continue;
        }
        preg_match_all('/(?<![\w.$])t\(\s*(\'(?:\\\\.|[^\'\\\\])*\'|"(?:\\\\.|[^"\\\\])*"|`(?:\\\\.|[^`\\\\$])*`)\s*[,)]/s', file_get_contents($file), $matches);
        foreach ($matches[1] as $quoted) {
            $texts[] = stripcslashes(substr($quoted, 1, -1));
        }
    }

    // The names of the columns of the messages page, translated with `t(column.name)`
    preg_match_all("/name: '([^']+)'/", file_get_contents("{$root}/assets/store/TranslationsStore.js"), $matches);
    array_push($texts, ...$matches[1]);

    $texts = array_values(array_unique($texts));
    sort($texts);

    return $texts;
}

it('has a French translation for every text', function () {
    $texts = frenchSourceTexts();

    // The texts are found in the sources
    expect(count($texts))->toBeGreaterThan(150)
        ->and($texts)->toContain('Date Created', 'Translating the “{category}” messages with AI', 'Translations not pasted: you aren’t allowed to save HTML in the translations (“{translation}”).')
        ->and(array_values(array_diff($texts, array_keys(frenchTranslations()))))->toBe([]);
});

it('has no translation of a text that isn’t used anymore', function () {
    expect(array_values(array_diff(array_keys(frenchTranslations()), frenchSourceTexts())))->toBe([]);
});

it('has valid ICU translations with the same placeholders', function () {
    foreach (frenchTranslations() as $text => $translation) {
        expect(trim($translation))->not->toBe('', $text);

        // The arguments, not the texts of the plural cases (e.g. `other{…}`)
        preg_match_all('/(?<!\w)\{\s*(\w+)\s*[,}]/', $text, $textParams);
        preg_match_all('/(?<!\w)\{\s*(\w+)\s*[,}]/', $translation, $translationParams);
        $params = array_values(array_unique($textParams[1]));
        expect(array_values(array_unique($translationParams[1])))->toEqualCanonicalizing($params, $text);

        $formatted = MessageFormatter::formatMessage('fr', $translation, array_fill_keys($params, 2));
        expect($formatted)->toBeString($text)
            ->and($formatted)->not->toContain('{', $text);
    }

    // Used for the French sites, like fr-CA
    expect(t('{added, plural, =1{# translation} other{# translations}} added. {updated, plural, =1{# translation} other{# translations}} updated.', ['added' => 1, 'updated' => 0], 'translations-admin', 'fr-CA'))
        ->toBe('1 traduction ajoutée. 0 traduction mise à jour.');
});
