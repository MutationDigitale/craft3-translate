import { describe, expect, it } from 'vitest';
import { hasIcuError, icuProblems, icuProblemText, isIcuFormatted, keyIcuProblemText, parseIcu, parseMessage, quotedPlaceholders } from '../../assets/icu';

// Like Craft.t() with simple placeholders
const t = (message, params = {}) => message.replace(/\{(\w+)\}/g, (match, name) => params[name] ?? match);

describe('isIcuFormatted', () => {
  // Like Yii's I18N::format(): only the texts with a typed placeholder are formatted with ICU
  it.each([
    ['Hello {name}', false],
    ["l'{name}", false],
    ['{count, plural, one{# item} other{# items}}', true],
    ['{ n , number}', true],
    ['{user.name, select, a{x} other{y}}', true],
    ['{nöm, plural, other{#}}', true],
    ['{first-name, number}', false],
  ])('%s: %s', (text, formatted) => {
    expect(isIcuFormatted(text)).toBe(formatted);
  });
});

describe('parseIcu', () => {
  it.each([
    ['{n, plural, =0{none} one{# item} other{# items for {name}}}', ['n', 'name'], null],
    ['{n, plural, offset:1 =0{a} other{b}}', ['n'], null],
    ['{n, select, a{x} other{y}}', ['n'], null],
    ['{price, number, currency}', ['price'], null],
    // Like Yii: any name, without the spaces around it
    ['{ user.name }, {n, number}', ['n', 'user.name'], null],
    ['{first-name}: {n, number}', ['first-name', 'n'], null],
    // Quoted until the next apostrophe, here the end: "l{0} {1, number}"
    ["l'{name} {n, number}", [], null],
    ["l''{name} {n, number}", ['n', 'name'], null],
    ['Hello {name {n, number}', [], 'invalid'],
    ['{n, number} and {count new', ['n'], 'unclosed-placeholder'],
    ['{n, plural, one{# x} other{# y}', ['n'], 'unclosed'],
    ['{n, number} {}', ['n'], 'invalid'],
    ['{n, foo}', [], 'invalid'],
    ['{n, plural, one{x} other}', ['n'], 'invalid'],
    ['{n, plural, one{# x}}', ['n'], 'other'],
    ['{n, plural, One{x} other{y}}', ['n'], 'case'],
    ['{n, plural, uno{x} other{y}', ['n'], 'unclosed'],
    // Yii formats the types in any case
    ['{n, Number}', ['n'], null],
    ['{n, Plural, one{x} other{y}}', ['n'], null],
    // Yii counts every brace, also the quoted ones
    ["'{'{n, number}", ['n'], 'unclosed'],
    ['{n, number}} x', ['n'], 'unmatched'],
  ])('%s', (text, placeholders, problem) => {
    const result = parseIcu(text);
    expect(result.placeholders).toEqual(placeholders);
    expect(result.error?.problem ?? null).toBe(problem);
  });
});

describe('parseMessage', () => {
  it('only finds the placeholders as they are written in a text without a typed placeholder', () => {
    expect(parseMessage('Hello {name} and { name } {first-name}')).toEqual({ placeholders: [' name ', 'first-name', 'name'], error: null });
    expect(parseMessage('Hello {name')).toEqual({ placeholders: [], error: null });
  });
});

// The results of Craft 5 (Yii's I18N::format() and PHP's intl) for these translations, with the parameters of the message
describe('like Craft 5 formats the translations', () => {
  const plural = '{count, plural, one{# item} other{# items}}';
  it.each([
    ['Hello {name}', 'Bonjour {name}', []],
    // Not formatted with ICU: the apostrophe is shown
    ['Hello {name}', "L'{name}", []],
    ['Hello {name}', "Bonjour '{name}'", []],
    ['Hello {first-name}', 'Bonjour {first-name}', []],
    ['Hello {name}', 'Bonjour {nom}', ['unknown', 'missing']],
    ['Hello {name}', 'Bonjour { name }', ['unknown', 'missing']],
    ['Hello {name}', 'Bonjour {name', ['unclosed-placeholder']],
    ['Hello {name}', 'Bonjour {name nouveaux messages', ['unclosed-placeholder']],
    ['Account', 'Compte {x}', ['unknown']],
    [plural, '{count, plural, one{# élément} other{# éléments}}', []],
    [plural, '{count} éléments', []],
    [plural, "{count, plural, one{l'élément} other{les éléments}}", []],
    [plural, '{count, plural, one{# élément}}', ['other']],
    [plural, '{count, plural, One{# élément} other{# éléments}}', ['case']],
    [plural, "{count, plural, one{l'# x} other{y}}", ['unclosed']],
    [plural, '{count, plural, one{# élément} other{# éléments}', ['unclosed']],
    // Formatted with ICU: the apostrophe quotes the placeholder ("l{0}")
    ['{n, number} of {total}', "l'{total} {n, number}", ['apostrophe']],
    ['{n, number} of {total}', "l''{total} {n, number}", []],
    ['{n, number} of {total}', '{n, number} sur {total}}', ['unmatched']],
    ['{n, number} of {total}', "'{'{n, number} {total}", ['unclosed']],
    ['{n, Number}', '{n, Number}', []],
    ['{user.name} posted', '{user.name} a publié', []],
    ['{user.name}, {n, plural, one{#} other{#}}', '{ user.name }, {n, plural, one{#} other{#}}', []],
    ['{nöm, plural, other{#}}', '{nöm, plural, other{#}}', []],
    ['{n, plural, other{# for {name}}}', '{n, plural, other{# pour {nom}}}', ['unknown', 'missing']],
    ['{n, plural, one{#} other{#}} {name}', "{n, plural, one{#} other{#}} l'{name}", ['apostrophe']],
  ])('%s → %s', (key, translation, problems) => {
    expect(icuProblems(key, translation).map(problem => problem.type)).toEqual(problems);
  });
});

describe('icuProblems', () => {
  it('has none without braces, or for an empty translation', () => {
    expect(icuProblems('Hello', 'Bonjour')).toEqual([]);
    expect(icuProblems('Hello {name}', '')).toEqual([]);
    expect(icuProblems('Hello {name}', null)).toEqual([]);
  });

  it('accepts a null message (from a previous version)', () => {
    expect(icuProblems(null, 'Bonjour')).toEqual([]);
    expect(icuProblems(null, 'Bonjour {name}')).toEqual([{ type: 'unknown', detail: 'name' }]);
  });

  it('reports a syntax error only when the message has placeholders (otherwise it is not formatted)', () => {
    expect(icuProblems('{n, number}', '{n, number').map(problem => problem.type)).toEqual(['unclosed']);
    expect(icuProblems('Hello', '{n, number')).toEqual([]);
  });

  it('ignores a message that is not valid, but not a translation as broken as it when it has placeholders', () => {
    expect(icuProblems('Hello {n, number', 'Bonjour {nom}')).toEqual([]);
    const broken = '{name}, {n, number} and {count new messages';
    expect(icuProblems(broken, broken)).toEqual([{ type: 'unclosed-placeholder', detail: '{count' }]);
    expect(icuProblems(broken, '{name}, {n, number} et {count} nouveaux messages')).toEqual([]);
    expect(icuProblems(broken, '{n, number} et {count} nouveaux messages')).toEqual([{ type: 'missing', detail: 'name' }]);
  });

  it('hasIcuError: a message formatted with ICU, with placeholders and an error', () => {
    expect(hasIcuError('{name}, {n, number} and {count new')).toBe(true);
    expect(hasIcuError('You have {count new messages')).toBe(false);
    expect(hasIcuError('{n, number}')).toBe(false);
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

  it('warns about it in a message formatted with ICU (it comes from the templates)', () => {
    expect(keyIcuProblemText(t, "l'{site} {n, number}")).toBe('This message has an error: An apostrophe before “{” makes the placeholder a text: write two apostrophes to show one. Fix it in the templates. A correct translation still shows the values.');
    expect(keyIcuProblemText(t, "l'{site}")).toBeNull();
    expect(keyIcuProblemText(t, "l''{site} {n, number}")).toBeNull();
    // The placeholder is meant to be one
    expect(icuProblems("{n, number} l'{site}", '{n, number} le {site}')).toEqual([]);
  });

  it('has a text for each problem', () => {
    for (const type of ['unclosed-placeholder', 'unclosed', 'unmatched', 'invalid', 'other', 'case', 'unknown', 'missing', 'apostrophe']) {
      expect(icuProblemText(t, { type, detail: 'x' })).not.toBe('');
    }
    expect(icuProblemText(t, { type: 'unmatched' })).toBe('A “}” doesn’t close a placeholder. The site would show the text as it is, without the values.');
  });
});
