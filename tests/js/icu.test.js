import { describe, expect, it } from 'vitest';
import { hasIcuError, icuProblems, icuProblemText, keyIcuProblemText, parseIcu, quotedPlaceholders } from '../../assets/icu';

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
    // The pattern spaces only: not a no-break space or an ideographic space, which are part of a name or a case
    ['{n,\tplural,\none{x}\r\nother{y}}', ['n'], null],
    ['{n, plural,\u2028one{x} other{y}}', ['n'], null],
    ['{n\u00A0}', ['n\u00A0'], null],
    ['{\u00A0n}', ['\u00A0n'], null],
    ['{n,\u00A0plural, one{x} other{y}}', [], 'invalid'],
    ['{n, plural,\u00A0one{x} other{y}}', ['n'], 'case'],
    // "\u00A0other" isn't the other case: none
    ['{n, plural, one{x}\u00A0other{y}}', ['n'], 'other'],
    ['{n, plural, one{x} \u3000other{y}}', ['n'], 'other'],
    ['{n, select, one{x}\u00A0other{y}}', ['n'], 'other'],
    // The cases
    ['{n, plural, One{x} other{y}}', ['n'], 'case'],
    // Told only when the rest is valid: a syntax error after it shows the whole translation as it is
    ['{n, plural, One{x} Other{y}}', ['n'], 'other'],
    ['{n, plural, uno{x} other{y}', ['n'], 'unclosed'],
    ['{n, plural, uno{x} other{y}} {', ['n'], 'unclosed'],
    // The types other than plural and select only in lowercase: ICU can't format them otherwise
    ['{n, Number}', [], 'invalid'],
    ['{d, Date, short}', [], 'invalid'],
    ['{n, Plural, one{x} other{y}}', ['n'], null],
    ['{n, plural, =-1{x} =1.5{y} other{z}}', ['n'], null],
    ['{g, select, a_b{x} féminin{y} other{z}}', ['g'], null],
    ['{g, select, =1{x} other{y}}', ['g'], 'invalid'],
    ['{g, select, a-b{x} other{y}}', ['g'], 'invalid'],
    // The offset: once, before the cases
    ['{n, plural, offset: 1 other{y}}', ['n'], null],
    ['{n, plural, offset:1 offset:2 other{y}}', ['n'], 'invalid'],
    ['{n, plural, one{x} offset:1 other{y}}', ['n'], 'invalid'],
    ['{n, plural, offset :1 other{y}}', ['n'], 'invalid'],
    // The numbered arguments
    ['{0} {1}', ['0', '1'], null],
    ['{01}', [], 'invalid'],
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

  it('explains a case a plural never uses (e.g. after a no-break space)', () => {
    const [problem] = icuProblems('{n, plural, one{# item} other{# items}}', '{n, plural,\u00A0one{# élément} other{# éléments}}');
    expect(problem).toEqual({ type: 'case', detail: '\u00A0one' });
    expect(icuProblemText(problem)).toContain('isn’t a case of a plural');
  });

  it('accepts a null message (from a previous version)', () => {
    expect(icuProblems(null, 'Bonjour')).toEqual([]);
    expect(icuProblems(null, 'Bonjour {name}')).toEqual([{ type: 'unknown', detail: 'name' }]);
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
    // Built, but not formatted ("unsupported argument type"): shown as it is
    ['{n, Number}', false],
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
