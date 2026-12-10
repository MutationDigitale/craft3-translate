// Checks the placeholders of the translations like Craft 5 replaces them (Yii's I18N::format()), so a translation that
// would show its placeholders on the site is told while it's typed:
// - A text with a typed placeholder (e.g. "{count, plural, …}" or "{price, number}") is formatted with ICU: Yii replaces
//   the placeholder names with numbers, then the MessageFormatter of PHP (intl) formats it. An invalid text is shown as it
//   is, with its placeholders.
// - The other texts only have their placeholders replaced, exactly as they're written (e.g. "{name}", not "{ name }"): the
//   rest of the text is shown as it is (e.g. an apostrophe, or an unclosed brace).
// The parameters are given by the templates and the code: the placeholders of the message (the key) are the expected ones.

const SIMPLE_TYPES = ['number', 'date', 'time', 'spellout', 'ordinal', 'duration'];
const BRANCH_TYPES = ['plural', 'select', 'selectordinal'];
// The cases of a plural or selectordinal, besides the exact numbers (e.g. "=1"): ICU accepts the others, but never uses them
const PLURAL_CASES = ['zero', 'one', 'two', 'few', 'many', 'other'];
// Like ICU: the spaces are only the pattern spaces (e.g. not a no-break space), and a case is anything until a pattern
// space or a pattern syntax character (e.g. "-" or "."), so a no-break space can be in it
const SPACE = /\p{Pattern_White_Space}/u;
const IDENTIFIER = /^[^\p{Pattern_Syntax}\p{Pattern_White_Space}]+/u;
// Like Yii: a text is formatted with ICU when it has a typed placeholder (its \w is Unicode, e.g. "{nöm, plural, …}")
const ICU_FORMATTED = /\{\s*[\p{L}\p{N}\p{Mn}\p{Pc}.]+\s*,/u;

class IcuSyntaxError extends Error {
  constructor (problem, detail = '') {
    super(problem);
    this.problem = problem;
    this.detail = detail;
  }
}

/**
 * Returns whether Craft formats a text with ICU (when it has parameters): it has a typed placeholder (e.g. a plural).
 *
 * @param {string} text
 */
export function isIcuFormatted (text) {
  return ICU_FORMATTED.test(text);
}

/**
 * Returns whether Yii can split a text into its placeholders, before ICU formats it: from the first "{", every brace is
 * counted, also the ones an apostrophe quotes (e.g. "'{'"), so they must match.
 *
 * @param {string} text
 * @returns {null|'unclosed'|'unmatched'} null when it can
 */
function yiiBraceProblem (text) {
  const first = text.indexOf('{');
  if (first === -1) {
    return null;
  }
  let depth = 0;
  for (let i = first; i < text.length; i++) {
    if (text[i] === '{') {
      depth++;
    } else if (text[i] === '}') {
      depth--;
      // A "}" after the placeholders are closed (e.g. "{n, number}}"): Yii never closes the next one
      if (depth < 0) {
        return 'unmatched';
      }
    }
  }
  return depth === 0 ? null : 'unclosed';
}

/**
 * Parses a text formatted with ICU (see isIcuFormatted()): its placeholder names, or the error that makes Craft show it
 * as it is.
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
    // Like Yii, which replaces the names with numbers before ICU formats the text: the name is the text until the comma,
    // without the spaces around it (e.g. "{first-name}" or "{ name }")
    const rawName = /^[^,{}]*/.exec(text.slice(i))[0];
    const name = rawName.trim();
    i += rawName.length;
    if (i >= text.length) {
      // E.g. "{count new messages": usually a forgotten "}" after the name
      throw new IcuSyntaxError(name ? 'unclosed-placeholder' : 'unclosed', `{${name.split(/\s/u)[0]}`);
    }
    if (!name || text[i] === '{') {
      throw new IcuSyntaxError('invalid', snippet(start));
    }
    if (text[i] === '}') {
      names.add(name);
      i++;
      return;
    }
    // The comma
    i++;
    skipSpaces();
    const type = (/^\w+/.exec(text.slice(i))?.[0] ?? '').toLowerCase();
    i += type.length;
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
    // Valid for ICU, but Yii, which splits the text first, counts every brace
    const braceProblem = yiiBraceProblem(text);
    if (braceProblem !== null) {
      throw new IcuSyntaxError(braceProblem);
    }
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
 * Parses a text like Craft formats it: with ICU, or only its placeholders replaced as they're written (e.g. "{name}").
 *
 * @param {string} text
 * @returns {{placeholders: string[], error: {problem: string, detail: string}|null}}
 */
export function parseMessage (text) {
  if (isIcuFormatted(text)) {
    return parseIcu(text);
  }
  const names = [...text.matchAll(/\{([^{}]*)\}/g)].map(match => match[1]);
  return { placeholders: [...new Set(names)].sort(), error: null };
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
  const source = parseMessage(key);
  const parsed = parseMessage(translation);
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
  const sourceNames = [...new Set([...source.placeholders, ...(isIcuFormatted(key) ? quotedPlaceholders(key) : [])])];
  return [
    ...parsed.placeholders.filter(name => !sourceNames.includes(name)).map(name => ({ type: 'unknown', detail: name })),
    ...missingProblems(sourceNames, parsed.placeholders, translation),
  ];
}

// Whether an invalid text is meant to have placeholders: complete ones before its error, or an unclosed one (e.g. "{count")
function hasPlaceholders (parsed) {
  return parsed.placeholders.length > 0 || parsed.error?.problem === 'unclosed-placeholder';
}

// The placeholders of the message that the translation doesn't have
function missingProblems (sourcePlaceholders, placeholders, translation) {
  // An apostrophe before a placeholder (e.g. "l'{site}") of a text formatted with ICU: it makes the placeholder a text,
  // usually the missing one
  if (isIcuFormatted(translation) && quotedPlaceholders(translation).length > 0) {
    return [{ type: 'apostrophe' }];
  }
  return sourcePlaceholders.filter(name => !placeholders.includes(name)).map((name) => {
    // Written without its "}" (e.g. "{name nouveaux messages"): it isn't replaced
    if (new RegExp(`\\{\\s*${escapeRegExp(name)}(?![^{}]*\\})`, 'u').test(translation)) {
      return { type: 'unclosed-placeholder', detail: `{${name}` };
    }
    return { type: 'missing', detail: name };
  });
}

function escapeRegExp (text) {
  return text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}

/**
 * Returns the names of the placeholders that a single apostrophe makes a text in a text formatted with ICU (e.g. `site`
 * for "l'{site}", shown as "l{site}"), not the ones quoted on purpose (e.g. "'{site}'").
 *
 * @param {string} text
 * @returns {string[]}
 */
export function quotedPlaceholders (text) {
  return [...text.matchAll(/(?:^|[^'])'\{\s*([\p{L}\p{N}_.-]+)\s*\}(?!')/gu)].map(match => match[1]);
}

/**
 * Returns whether a message (a key) has an error while it has placeholders: it's probably translated with parameters,
 * and would be shown with its placeholders when it has no translation.
 *
 * @param {string} message
 */
export function hasIcuError (message) {
  if (!isIcuFormatted(message)) {
    return false;
  }
  const parsed = parseIcu(message);
  return parsed.error !== null && hasPlaceholders(parsed);
}

/**
 * Returns the text of a problem of {@see icuProblems()}, for the users who don't know the ICU syntax.
 *
 * @param {function(string, object=): string} t Translates a text of the plugin
 * @param {{type: string, detail?: string}} problem
 */
export function icuProblemText (t, { type, detail }, { withConsequence = true } = {}) {
  // What a syntax error does on the site
  const shownAsItIs = withConsequence ? ` ${t('The site would show the text as it is, without the values.')}` : '';
  switch (type) {
    case 'unclosed-placeholder':
      return `${t('“{placeholder}” is missing its “{brace}”.', { placeholder: detail, brace: '}' })}${shownAsItIs}`;
    case 'unclosed':
      return `${t('A “{brace}” isn’t closed.', { brace: '{' })}${shownAsItIs}`;
    case 'unmatched':
      return `${t('A “{brace}” doesn’t close a placeholder.', { brace: '}' })}${shownAsItIs}`;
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

// The problem of a message (a key): an error while it has placeholders, or a placeholder made a text by an apostrophe
function messageProblem (message) {
  if (hasIcuError(message)) {
    const { problem, detail } = parseIcu(message).error;
    return { type: problem, detail };
  }
  return isIcuFormatted(message) && quotedPlaceholders(message).length > 0 ? { type: 'apostrophe' } : null;
}

/**
 * Returns the warning of a listed message (a key) with an error, or null: it comes from the templates, so it's fixed
 * there, but its translations can still be correct.
 *
 * @param {function(string, object=): string} t Translates a text of the plugin
 * @param {string} message
 */
export function keyIcuProblemText (t, message) {
  const problem = messageProblem(message);
  if (!problem) {
    return null;
  }
  return t('This message has an error: {problem} Fix it in the templates. A correct translation still shows the values.', {
    problem: icuProblemText(t, problem, { withConsequence: false }),
  });
}
