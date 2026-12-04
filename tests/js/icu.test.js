import { describe, expect, it } from 'vitest';
import { hasIcuError, icuProblems, keyIcuProblemText, parseIcu, quotedPlaceholders } from '../../assets/icu';

describe('parseIcu', () => {
  // The results of PHP's MessageFormatter (intl), which formats the translations
  it.each([
    ['Hello {name}', ['name'], null],
    ['Hello name} and a } b', [], null],
    ['{ name }', ['name'], null],
    ['{n, plural, =0{none} one{# item} other{# items for {name}}}', ['n', 'name'], null],
    ['{n, plural, offset:1 =0{a} other{b}}', ['n'], null],
    ['{n, select, a{x} other{y}}', ['n'], null],
    ['{price, number, currency}', ['price'], null],
    ["l'{name}", [], null],
    ["l''{name}", ['name'], null],
    ['a # b', [], null],
    ['Hello {name', [], 'unclosed-placeholder'],
    ['Hello {name} and {count new', ['name'], 'unclosed-placeholder'],
    ['{n, plural, one{# x} other{# y}', ['n'], 'unclosed'],
    ['{na me}', [], 'unclosed-placeholder'],
    ['{}', [], 'invalid'],
    ['{n, foo}', [], 'invalid'],
    ['{n, plural, one{x} other}', ['n'], 'invalid'],
    ['{n, plural, one{# x}}', ['n'], 'other'],
  ])('%s', (text, placeholders, problem) => {
    const result = parseIcu(text);
    expect(result.placeholders).toEqual(placeholders);
    expect(result.error?.problem ?? null).toBe(problem);
  });
});

describe('icuProblems', () => {
  it('has none without braces, or for a valid translation with the same placeholders', () => {
    expect(icuProblems('Hello', 'Bonjour')).toEqual([]);
    expect(icuProblems('Hello {name}', 'Bonjour {name}')).toEqual([]);
    expect(icuProblems('Hello {name}', '')).toEqual([]);
    expect(icuProblems('Hello {name}', null)).toEqual([]);
  });

  it('reports a syntax error only when the message has placeholders (otherwise it is not formatted)', () => {
    expect(icuProblems('Hello {name}', 'Bonjour {name')).toEqual([{ type: 'unclosed-placeholder', detail: '{name' }]);
    expect(icuProblems('Hello', 'Bonjour {')).toEqual([]);
    // But its placeholders are shown as they are
    expect(icuProblems('Account title', 'Bonjour {name}, vous avez {count nouveaux messages')).toEqual([{ type: 'unknown', detail: 'name' }]);
  });

  it('reports the unknown and missing placeholders', () => {
    expect(icuProblems('Hello {name}', 'Bonjour')).toEqual([{ type: 'missing', detail: 'name' }]);
    expect(icuProblems('Hello {name}', 'Bonjour {nom}')).toEqual([{ type: 'unknown', detail: 'nom' }, { type: 'missing', detail: 'name' }]);
    expect(icuProblems('Hello', 'Bonjour {name}')).toEqual([{ type: 'unknown', detail: 'name' }]);
  });

  it('explains an apostrophe that quotes a placeholder', () => {
    expect(icuProblems('The {name} page', "La page de l'{name}")).toEqual([{ type: 'apostrophe' }]);
    expect(icuProblems('The {name} page', "La page de l''{name}")).toEqual([]);
  });

  it('ignores a message that is not valid ICU, but not a translation as broken as it when it has placeholders', () => {
    expect(icuProblems('Hello {', 'Bonjour {nom}')).toEqual([]);
    const broken = 'Bonjour {name}, vous avez {count nouveaux messages';
    expect(icuProblems(broken, broken)).toEqual([{ type: 'unclosed-placeholder', detail: '{count' }]);
    // Its complete placeholders before the error are expected, the others aren't known
    expect(icuProblems(broken, 'Bonjour {name}, vous avez {count} nouveaux messages')).toEqual([]);
    expect(icuProblems(broken, 'Bonjour, vous avez {count} nouveaux messages')).toEqual([{ type: 'missing', detail: 'name' }]);
    const onlyBroken = 'Vous avez {count nouveaux messages';
    expect(icuProblems(onlyBroken, onlyBroken)).toEqual([{ type: 'unclosed-placeholder', detail: '{count' }]);
    expect(icuProblems(onlyBroken, 'Vous avez {total} messages')).toEqual([]);
    // Not "{count", it isn't closed in the message
    expect(icuProblems(broken, 'Bonjour {name}, {total} messages')).toEqual([]);
  });

  it('hasIcuError: a message with placeholders and a syntax error', () => {
    expect(hasIcuError('Bonjour {name}, vous avez {count nouveaux messages')).toBe(true);
    expect(hasIcuError('You have {count new messages')).toBe(true);
    expect(hasIcuError('Hello {name}')).toBe(false);
    expect(hasIcuError('Hello {')).toBe(false);
    expect(hasIcuError('Hello')).toBe(false);
  });
});

describe('an apostrophe before a placeholder', () => {
  it('finds the placeholders it makes a text, not the ones quoted on purpose', () => {
    expect(quotedPlaceholders("l'{site}")).toEqual(['site']);
    expect(quotedPlaceholders("Bienvenue sur l'{site} et l'{page}")).toEqual(['site', 'page']);
    expect(quotedPlaceholders("l''{site}")).toEqual([]);
    expect(quotedPlaceholders("Write '{name}' to show the name")).toEqual([]);
    expect(quotedPlaceholders('l’{site}')).toEqual([]);
  });

  it('warns about it in a message (it comes from the templates), and in its translations', () => {
    expect(keyIcuProblemText("l'{site}")).toBe('This message has an error: An apostrophe before “{” makes the placeholder a text: write two apostrophes to show one. Fix it in the templates. A correct translation still shows the values.');
    expect(keyIcuProblemText("l''{site}")).toBeNull();
    expect(icuProblems("l'{site}", "l'{site}")).toEqual([{ type: 'apostrophe' }]);
    // The placeholder is meant to be one
    expect(icuProblems("l'{site}", "le {site}")).toEqual([]);
    expect(icuProblems("l'{site}", 'le site')).toEqual([{ type: 'missing', detail: 'site' }]);
    // Even when the message has no placeholder
    expect(icuProblems('Account title', "l'{site}")).toEqual([{ type: 'apostrophe' }]);
  });
});

// The results of PHP's MessageFormatter (intl) for the same patterns
describe('the ICU syntax, like PHP intl', () => {
  it.each([
    ['Hi {user.name}', false],
    ['{a-b}', false],
    ['{n, Plural, one{x} other{y}}', true],
    ['{n, Number}', true],
    ["{n, plural, one{'{a''b}' x} other{y}}", true],
    ["a '| b {n}", true],
    ["l''{site}", true],
    ['{count, plural, =0{none} one{# item} other{# items}}', true],
    ['{g, select, male{he} female{she} other{they}}', true],
    ['Bonjour {name}, {count nouveaux', false],
    ['{n, number, currency}', true],
    ['{n, plural, offset:1 one{x} other{y}}', true],
    ["it''s {n}", true],
    ["'{literal}' {n}", true],
    ['{0} and {1}', true],
  ])('%s is valid: %s', (pattern, valid) => {
    expect(parseIcu(pattern).error === null).toBe(valid);
  });
});
