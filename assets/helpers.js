import { getCurrentInstance } from 'vue';

// Deep copies a JSON value (not structuredClone(), which fails on the reactive proxies of Vue)
export function clone (value) {
  return JSON.parse(JSON.stringify(value));
}

// Returns a JSON value saved in the local storage, or null if there's none or it's invalid
export function readLocalStorage (key) {
  try {
    return JSON.parse(localStorage.getItem(key));
  } catch {
    return null;
  }
}

// Saves a JSON value in the local storage. It's only a preference: it's skipped when the storage can't be used (e.g. the site
// data blocked by the browser, or the storage full)
export function writeLocalStorage (key, value) {
  try {
    localStorage.setItem(key, JSON.stringify(value));
  } catch {
    // Not saved
  }
}

// The texts returned by searchable(), indexed by the original text: the search is run on every message for each typed
// character. Indexed by the text itself, so an edited translation is never matched with a previous value.
const searchableTexts = new Map();
const maxSearchableTexts = 200000;

// Returns a text to search in, or to search for: without case nor accents (e.g. "Café" becomes "cafe")
export function searchable (value) {
  const text = value ?? '';
  let result = searchableTexts.get(text);
  if (result === undefined) {
    result = text.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase();
    // Emptied when full, so the memory used stays limited (e.g. after visiting many categories)
    if (searchableTexts.size >= maxSearchableTexts) {
      searchableTexts.clear();
    }
    searchableTexts.set(text, result);
  }
  return result;
}

// Sends an action request with Craft (with the CSRF token). The data is sent as JSON: form data would send the line breaks
// of the translations as \r\n.
export function postAction (craft, action, data) {
  return craft.sendActionRequest('POST', action, { data });
}

// The globals of the app (see main.js), for the components: Craft, Garnish, jQuery and the events emitter
export function useCraft () {
  const globals = getCurrentInstance().appContext.config.globalProperties;

  return {
    craft: globals.$craft,
    garnish: globals.$garnish,
    jquery: globals.$jquery,
    emitter: globals.emitter,
    // Translates a text of the plugin
    t: (message, params = {}) => globals.$craft.t('translations-admin', message, params),
  };
}

// Whether a translation is blank like for the server (PHP's trim()): not with other spaces (e.g. a non-breaking space,
// which is a translation)
const TRIMMED_CHARACTERS = new Set([' ', '\t', '\n', '\r', '\0', '\x0B']);
export function isBlank (value) {
  for (const character of value ?? '') {
    if (!TRIMMED_CHARACTERS.has(character)) {
      return false;
    }
  }
  return true;
}

// Formats a date of the database (UTC, e.g. "2026-01-01 10:00:00") in the time zone and language of the user, like the
// dates of the control panel
export function formatDbDate (craft, value) {
  if (!value) {
    return '';
  }
  const date = new Date(String(value).replace(' ', 'T') + (/[zZ]|[+-]\d\d:?\d\d$/.test(value) ? '' : 'Z'));
  if (Number.isNaN(date.getTime())) {
    return String(value);
  }
  const options = { dateStyle: 'medium', timeStyle: 'short' };
  try {
    return new Intl.DateTimeFormat(craft.language || undefined, { ...options, timeZone: craft.timezone || undefined }).format(date);
  } catch {
    // An unknown language or time zone
    return new Intl.DateTimeFormat(undefined, options).format(date);
  }
}
