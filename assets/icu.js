import { translate as t } from './helpers';

// Checks the ICU syntax of the translations, like the MessageFormatter of PHP (intl) that formats them when the message
// has parameters: an invalid translation would be shown as it is, with its placeholders.

const SIMPLE_TYPES = ['number', 'date', 'time', 'spellout', 'ordinal', 'duration'];
const BRANCH_TYPES = ['plural', 'select', 'selectordinal'];
// The cases of a plural or selectordinal, besides the exact numbers (e.g. "=1"): ICU accepts the others, but never uses them
const PLURAL_CASES = ['zero', 'one', 'two', 'few', 'many', 'other'];
// Like ICU: the spaces are only the pattern spaces (e.g. not a no-break space), and a name or a case is anything until a
// pattern space or a pattern syntax character (e.g. "-" or "."), so a no-break space can be in it
const SPACE = /\p{Pattern_White_Space}/u;
const IDENTIFIER = /^[^\p{Pattern_Syntax}\p{Pattern_White_Space}]+/u;

class IcuSyntaxError extends Error {
  constructor (problem, detail = '') {
    super(problem);
    this.problem = problem;
    this.detail = detail;
  }
}

/**
 * Parses an ICU message: its placeholder names, or the syntax error that MessageFormatter would throw.
 *
 * @param {string} text
 * @returns {{placeholders: string[], error: {problem: string, detail: string}|null}}
 */
export function parseIcu (text) {
  const names = new Set();
  // The first case of a plural that isn't one (e.g. "One"): told only when the rest is valid, since a syntax error after it
  // (e.g. no "other" case) makes the whole translation shown as it is
  let unknownCase = null;
  let i = 0;

  const skipSpaces = () => {
    while (i < text.length && SPACE.test(text[i])) {
      i++;
    }
  };

  // A text, until the end (top level) or the "}" closing a branch
  function message (inBranch, inPlural) {
    while (i < text.length) {
      const char = text[i];
      if (char === "'") {
        const next = text[i + 1] ?? '';
        if (next === "'") {
          i += 2;
        } else if ('{}'.includes(next) || (inPlural && next === '#')) {
          // Quoted until the next single apostrophe (or the end): two apostrophes are one in the quoted text
          i = quotedEnd(i + 1);
        } else {
          i++;
        }
      } else if (char === '{') {
        argument();
      } else if (char === '}' && inBranch) {
        return;
      } else {
        // A "}" of the top level is a text, like in PHP
        i++;
      }
    }
    if (inBranch) {
      throw new IcuSyntaxError('unclosed');
    }
  }

  // The index after the apostrophe closing a quoted text that starts at an index
  function quotedEnd (start) {
    let index = start;
    for (;;) {
      const end = text.indexOf("'", index);
      if (end === -1) {
        return text.length;
      }
      if (text[end + 1] !== "'") {
        return end + 1;
      }
      index = end + 2;
    }
  }

  function argument () {
    const start = i;
    i++;
    skipSpaces();
    // Like ICU: not a pattern syntax character (e.g. "{user.name}" or "{first-name}" are errors), and a number without a
    // leading zero (e.g. "{01}")
    const name = IDENTIFIER.exec(text.slice(i))?.[0];
    if (!name || /^0\d/.test(name)) {
      throw new IcuSyntaxError(i >= text.length ? 'unclosed' : 'invalid', snippet(start));
    }
    i += name.length;
    // A placeholder once it's complete (e.g. not "{count" without its "}"), or a plural or select once its branches start
    skipSpaces();
    if (text[i] === '}') {
      names.add(name);
      i++;
      return;
    }
    // E.g. "{count new messages": usually a forgotten "}" after the name
    if (text[i] !== ',') {
      throw new IcuSyntaxError('unclosed-placeholder', `{${name}`);
    }
    i++;
    skipSpaces();
    const typeName = /^\w+/.exec(text.slice(i))?.[0] ?? '';
    i += typeName.length;
    // Like ICU: the plural and select types in any case (e.g. "Plural"), the others only in lowercase (e.g. "Number" can't
    // be formatted, so the translation is shown as it is)
    const type = typeName.toLowerCase();
    if (SIMPLE_TYPES.includes(type) && typeName !== type) {
      throw new IcuSyntaxError('invalid', snippet(start));
    }
    skipSpaces();
    if (SIMPLE_TYPES.includes(type)) {
      if (text[i] === '}') {
        names.add(name);
        i++;
        return;
      }
      if (text[i] !== ',') {
        throw new IcuSyntaxError(i >= text.length ? 'unclosed' : 'invalid', snippet(start));
      }
      // A style (e.g. currency): until the closing brace
      const end = text.indexOf('}', i);
      if (end === -1) {
        throw new IcuSyntaxError('unclosed');
      }
      names.add(name);
      i = end + 1;
      return;
    }
    if (!BRANCH_TYPES.includes(type) || text[i] !== ',') {
      throw new IcuSyntaxError(i >= text.length ? 'unclosed' : 'invalid', snippet(start));
    }
    names.add(name);
    i++;
    branches(name, type !== 'select', start);
  }

  // The branches of a plural or select (e.g. "one{# item} other{# items}"), until the closing brace
  function branches (name, isPlural, start) {
    let hasOther = false;
    let hasBranch = false;
    let hasOffset = false;
    for (;;) {
      skipSpaces();
      if (i >= text.length) {
        throw new IcuSyntaxError('unclosed');
      }
      if (text[i] === '}') {
        if (!hasBranch || !hasOther) {
          throw new IcuSyntaxError('other', name);
        }
        i++;
        return;
      }
      const selector = text[i] === '=' ? /^=-?\d+(?:\.\d+)?/.exec(text.slice(i))?.[0] : IDENTIFIER.exec(text.slice(i))?.[0];
      // An exact number is only for a plural
      if (!selector || (!isPlural && selector.startsWith('='))) {
        throw new IcuSyntaxError('invalid', snippet(start));
      }
      i += selector.length;
      // The offset of a plural, before its cases (e.g. "offset:1")
      if (isPlural && selector === 'offset' && text[i] === ':') {
        i++;
        skipSpaces();
        const offset = /^\d+/.exec(text.slice(i))?.[0];
        if (hasBranch || hasOffset || !offset) {
          throw new IcuSyntaxError('invalid', snippet(start));
        }
        i += offset.length;
        hasOffset = true;
        continue;
      }
      skipSpaces();
      if (text[i] !== '{') {
        throw new IcuSyntaxError(i >= text.length ? 'unclosed' : 'invalid', snippet(start));
      }
      if (isPlural && !selector.startsWith('=') && !PLURAL_CASES.includes(selector)) {
        unknownCase ??= selector;
      }
      i++;
      message(true, isPlural);
      // The "}" closing the branch
      i++;
      hasBranch = true;
      hasOther ||= selector === 'other';
    }
  }

  // The start of an invalid placeholder, to show it
  function snippet (start) {
    const part = text.slice(start, start + 24);
    return part.length < text.length - start ? `${part}…` : part;
  }

  try {
    message(false, false);
    if (unknownCase !== null) {
      throw new IcuSyntaxError('case', unknownCase);
    }
    return { placeholders: [...names].sort(), error: null };
  } catch (error) {
    if (!(error instanceof IcuSyntaxError)) {
      throw error;
    }
    return { placeholders: [...names].sort(), error: { problem: error.problem, detail: error.detail } };
  }
}

/**
 * Returns the problems of a translation's placeholders, compared with those of its message (the key), or [] when there's
 * none: a syntax error (only when the message has placeholders: otherwise it's not formatted), a placeholder the message
 * doesn't have, or one it's missing.
 *
 * @param {string|null} key The message (null for some messages of previous versions)
 * @param {string|null} translation
 * @returns {{type: string, detail?: string}[]}
 */
export function icuProblems (key, translation) {
  key ??= '';
  if (!translation || (!key.includes('{') && !translation.includes('{'))) {
    return [];
  }
  const source = parseIcu(key);
  const parsed = parseIcu(translation);
  // An invalid message: only its placeholders before the error are known. With some, it's probably translated with
  // parameters: the syntax of the translation still matters (e.g. the same text as the message), and the known
  // placeholders are expected (the others can't be told apart from a placeholder it doesn't have).
  if (source.error) {
    if (!hasPlaceholders(source)) {
      return [];
    }
    return parsed.error ? [{ type: parsed.error.problem, detail: parsed.error.detail }] : missingProblems(source.placeholders, parsed.placeholders, translation);
  }
  if (parsed.error && source.placeholders.length > 0) {
    return [{ type: parsed.error.problem, detail: parsed.error.detail }];
  }
  // Without placeholders in the message, the translation isn't formatted: its syntax doesn't matter, but its placeholders
  // (the ones found before the error) are shown as they are
  if (parsed.error) {
    return parsed.placeholders.map(name => ({ type: 'unknown', detail: name }));
  }

  // The placeholders of the message, with the ones an apostrophe makes a text (e.g. "l'{site}"): they're meant to be ones
  const sourceNames = [...new Set([...source.placeholders, ...quotedPlaceholders(key)])];
  return [
    ...parsed.placeholders.filter(name => !sourceNames.includes(name)).map(name => ({ type: 'unknown', detail: name })),
    ...missingProblems(sourceNames, parsed.placeholders, translation),
  ];
}

// The placeholders of the message that the translation doesn't have
function missingProblems (sourcePlaceholders, placeholders, translation) {
  // An apostrophe before a placeholder (e.g. "l'{site}"): it makes the placeholder a text, usually the missing one
  if (quotedPlaceholders(translation).length > 0) {
    return [{ type: 'apostrophe' }];
  }
  const missing = sourcePlaceholders.filter(name => !placeholders.includes(name));
  return missing.map(name => ({ type: 'missing', detail: name }));
}

/**
 * Returns the names of the placeholders that a single apostrophe makes a text (e.g. `site` for "l'{site}", shown as
 * "l{site}"), not the ones quoted on purpose (e.g. "'{site}'").
 *
 * @param {string} text
 * @returns {string[]}
 */
export function quotedPlaceholders (text) {
  return [...text.matchAll(/(?:^|[^'])'\{\s*([\p{L}\p{N}_]+)\s*\}(?!')/gu)].map(match => match[1]);
}

/**
 * Returns whether a message (a key) has an ICU syntax error while it has placeholders: it's probably translated with
 * parameters, and would be shown with its placeholders when it has no translation.
 *
 * @param {string} message
 */
export function hasIcuError (message) {
  if (!message.includes('{')) {
    return false;
  }
  const parsed = parseIcu(message);
  return parsed.error !== null && hasPlaceholders(parsed);
}

// Whether an invalid text is meant to have placeholders: complete ones before its error, or an unclosed one (e.g. "{count")
function hasPlaceholders (parsed) {
  return parsed.placeholders.length > 0 || parsed.error?.problem === 'unclosed-placeholder';
}

/**
 * Returns the text of a problem of {@see icuProblems()}, for the users who don't know the ICU syntax.
 *
 * @param {{type: string, detail?: string}} problem
 */
export function icuProblemText ({ type, detail }, { withConsequence = true } = {}) {
  // What a syntax error does on the site
  const shownAsItIs = withConsequence ? ` ${t('The site would show the text as it is, without the values.')}` : '';
  switch (type) {
    case 'unclosed-placeholder':
      return `${t('“{placeholder}” is missing its “{brace}”.', { placeholder: detail, brace: '}' })}${shownAsItIs}`;
    case 'unclosed':
      return `${t('A “{brace}” isn’t closed.', { brace: '{' })}${shownAsItIs}`;
    case 'invalid':
      return `${t('“{placeholder}” isn’t a valid placeholder.', { placeholder: detail })}${shownAsItIs}`;
    case 'other':
      return `${t('The “{placeholder}” placeholder needs an “other” case.', { placeholder: detail })}${shownAsItIs}`;
    case 'case':
      // Not a syntax error: the site would show the "other" case instead
      return t('“{case}” isn’t a case of a plural: the site would never show it. The cases are zero, one, two, few, many, other and the exact numbers (e.g. =1).', { case: detail });
    case 'unknown':
      return t('“{placeholder}” isn’t a placeholder of the message: the site would show it as it is.', { placeholder: `{${detail}}` });
    case 'missing':
      return t('The “{placeholder}” placeholder of the message is missing.', { placeholder: `{${detail}}` });
    default:
      // An apostrophe before a placeholder
      return t('An apostrophe before “{brace}” makes the placeholder a text: write two apostrophes to show one.', { brace: '{' });
  }
}

/**
 * Returns the text of the syntax error of a message (a key) that has placeholders, or null (see {@see hasIcuError()}).
 *
 * @param {string} message
 */
export function messageIcuProblemText (message) {
  const problem = messageProblem(message);
  return problem ? icuProblemText(problem) : null;
}

// The problem of a message (a key): a syntax error while it has placeholders, or a placeholder made a text by an apostrophe
function messageProblem (message) {
  if (hasIcuError(message)) {
    const { problem, detail } = parseIcu(message).error;
    return { type: problem, detail };
  }
  return quotedPlaceholders(message).length > 0 ? { type: 'apostrophe' } : null;
}

/**
 * Returns the warning of a listed message (a key) with a syntax error, or null: it comes from the templates, so it's fixed
 * there, but its translations can still be correct.
 *
 * @param {string} message
 */
export function keyIcuProblemText (message) {
  const problem = messageProblem(message);
  if (!problem) {
    return null;
  }
  return t('This message has an error: {problem} Fix it in the templates. A correct translation still shows the values.', {
    problem: icuProblemText(problem, { withConsequence: false }),
  });
}
