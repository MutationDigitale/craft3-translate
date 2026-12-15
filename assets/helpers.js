import { onBeforeUnmount } from 'vue';
import { formatDate as craftFormatDate, getActionUrl, http, t as craftT } from '@craftcms/cp';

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

// Sends an action request with the HTTP client of the control panel (with the CSRF token). The data is sent as JSON: form
// data would send the line breaks of the translations as \r\n.
export function postAction (action, data) {
  return http.post(getActionUrl(action), data);
}

export function getAction (action, params = {}) {
  return http.get(getActionUrl(action, params));
}

// The file name of a Content-Disposition header (the UTF-8 one when there's one)
function dispositionFilename (header) {
  if (!header) {
    return null;
  }
  const utf8 = /filename\*=UTF-8''([^;]+)/i.exec(header);
  if (utf8) {
    return decodeURIComponent(utf8[1]);
  }
  const plain = /filename="?([^";]+)"?/i.exec(header);
  return plain ? plain[1] : null;
}

// The languages the AI translates to by default: the ones the user can translate, except the language of the primary site
// (usually the language of the messages) and the source
export function defaultAiTargets (languages, source = '') {
  return languages.filter(language => language.editable !== false && !language.primary && language.id !== source).map(language => language.id);
}

/**
 * Returns the chosen values of checkboxes, in the order of their options.
 *
 * @param {{value: string}[]} options
 * @param {string[]} chosen
 */
export function inOptionsOrder (options, chosen) {
  return options.map(option => option.value).filter(value => chosen.includes(value));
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

// Returns the error to show for a failed request: the fallback, with the reason the server gave for refusing it (e.g. a
// missing permission, or an expired session). Not the error of a server failure, which is only for the logs.
export function requestError (error, fallback) {
  const status = error?.response?.status;
  const data = error?.response?.data;
  const reason = status >= 400 && status < 500 && data && typeof data === 'object' ? (data.error || data.message) : null;
  if (typeof reason !== 'string' || reason.trim() === '') {
    return fallback;
  }
  return `${fallback}${/[.!?…]$/.test(fallback) ? '' : '.'} ${reason}`;
}

// Posts an action and saves its response as a file, without leaving the page
export async function downloadFile (action, data) {
  let response;
  try {
    response = await http.post(getActionUrl(action), data, { responseType: 'blob' });
  } catch (error) {
    // The JSON of an error, for requestError()
    const body = error?.response?.data;
    if (body instanceof Blob && body.type.includes('json')) {
      try {
        error.response.data = JSON.parse(await body.text());
      } catch {
        // Kept as is
      }
    }
    throw error;
  }
  const headers = response.headers ?? {};
  const disposition = typeof headers.get === 'function' ? headers.get('content-disposition') : headers['content-disposition'];
  const link = document.createElement('a');
  link.href = URL.createObjectURL(response.data);
  link.download = dispositionFilename(disposition) ?? 'download';
  document.body.appendChild(link);
  link.click();
  link.remove();
  setTimeout(() => URL.revokeObjectURL(link.href), 1000);
}

// Formats a date of the database (UTC, e.g. `2026-12-01 19:15:40`) like the dates of the control panel: in the user's time
// zone, with the formatting locale of the control panel (e.g. `Dec 1, 2026, 2:15 PM`)
export function formatDbDate (value) {
  if (!value) {
    return '';
  }
  const iso = String(value).replace(' ', 'T') + (/[zZ]|[+-]\d\d:?\d\d$/.test(value) ? '' : 'Z');
  return craftFormatDate(iso, { dateStyle: 'medium', timeStyle: 'short' }) || String(value);
}

// Translates a message of the plugin
export function translate (message, params = {}) {
  return craftT(message, params, 'translations-admin');
}

// Whether the component is still displayed: a request completing after its page was left (e.g. with Back) mustn't change
// the next page's state
export function useIsMounted () {
  let mounted = true;
  onBeforeUnmount(() => {
    mounted = false;
  });
  return () => mounted;
}
