import { getCurrentInstance, inject } from 'vue';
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

// Posts an action and saves its response as a file, without leaving the page
export async function downloadFile (action, data) {
  const response = await http.post(getActionUrl(action), data, { responseType: 'blob' });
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

// Formats a date of the database (UTC, e.g. `2026-12-01 19:15:40`) like the element indexes, with the formatting locale of
// the control panel: the short date, or the full date and time (e.g. for a title)
export function formatDbDate (value, full = false) {
  if (!value) {
    return '';
  }
  const iso = String(value).replace(' ', 'T') + (/[zZ]|[+-]\d\d:?\d\d$/.test(value) ? '' : 'Z');
  return craftFormatDate(iso, full ? { dateStyle: 'medium', timeStyle: 'short' } : { year: 'numeric', month: 'numeric', day: 'numeric' }) || String(value);
}

// The key of the globals provided by the pages (see pages/Messages.vue)
export const GLOBALS_KEY = 'translationsAdmin';

// The events emitter of the page, and the translation of the plugin's messages (with Craft's `t()`, which formats the ICU
// plurals). The emitter is provided by the page, or set in the app config (e.g. in the tests).
export function useCraft () {
  const globals = inject(GLOBALS_KEY, null) ?? getCurrentInstance().appContext.config.globalProperties;

  return {
    emitter: globals.emitter,
    t: translate,
  };
}

// Translates a message of the plugin
export function translate (message, params = {}) {
  return craftT(message, params, 'translations-admin');
}
