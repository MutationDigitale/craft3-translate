import { defineComponent, getCurrentScope, h, onScopeDispose } from 'vue';
import { vi } from 'vitest';

// The parts of `@craftcms/cp` (from the control panel's import map) used by the plugin

// The action requests sent with `http`, as (method, action, options), so the tests can set their response
export const sendActionRequest = vi.fn();

const ACTION_PREFIX = '/actions/';

export const getActionUrl = vi.fn((action, params = {}) => {
  const query = new URLSearchParams(params).toString();
  return ACTION_PREFIX + action + (query ? '?' + query : '');
});

export const getCpUrl = vi.fn(path => `/admin/${path}`);

function actionOf (url) {
  return url.slice(ACTION_PREFIX.length).split('?')[0];
}

export const http = {
  get: vi.fn(url => sendActionRequest('GET', actionOf(url), { params: Object.fromEntries(new URL(url, 'http://localhost').searchParams) })),
  post: vi.fn((url, data, config = {}) => sendActionRequest('POST', actionOf(url), config.responseType ? { data, responseType: config.responseType } : { data })),
};

// With the simple params (e.g. "{language}"), not the plural ones
export const t = vi.fn((message, params = {}) => message.replace(/\{(\w+)\}/g, (match, name) => params[name] ?? match));

export const showSuccess = vi.fn();
export const showError = vi.fn();
export const showNotice = vi.fn();

export const formatDate = vi.fn(value => value);

export const CpContainer = defineComponent({
  name: 'CpContainer',
  setup (props, { slots }) {
    return () => h('div', { class: 'cp-container' }, slots.default?.());
  },
});

export function useAppLayout () {}

export const commandShortcut = vi.fn((key, { shift = false } = {}) => ['Control', ...(shift ? ['Shift'] : []), key].join('+'));

// Like the shortcuts registry of the control panel: the shortcut runs its callback when it's available, and is removed with
// the component (Ctrl is Cmd on a Mac)
export const useShortcut = vi.fn((shortcut, callback, options = {}) => {
  const keys = shortcut.split('+');
  const key = keys.pop().toLowerCase();
  const shift = keys.includes('Shift');
  const handler = (event) => {
    if (event.key?.toLowerCase() !== key || !(event.ctrlKey || event.metaKey) || event.shiftKey !== shift || event.altKey) {
      return;
    }
    if (options.isAvailable?.() === false) {
      if (options.preventDefault === 'always') {
        event.preventDefault();
      }
      return;
    }
    if (callback(event) !== false) {
      event.preventDefault();
    }
  };
  document.addEventListener('keydown', handler);
  if (getCurrentScope()) {
    onScopeDispose(() => document.removeEventListener('keydown', handler));
  }
});

export function registerPage () {}
