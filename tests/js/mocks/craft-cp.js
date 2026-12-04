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

// The menu of actions (e.g. the filter): the invoker, then a button per action, the selected ones marked
export const ActionMenu = defineComponent({
  name: 'ActionMenu',
  props: { actions: { type: Array, default: () => [] }, label: String },
  setup (props, { slots }) {
    return () => h('div', { class: 'action-menu' }, [
      slots.invoker?.({ attributes: { slot: 'invoker' } }),
      ...props.actions.filter(action => action.type !== 'hr').map(action => h('button', {
        type: 'button',
        class: ['action-item', { 'action-item--selected': action.selected }],
        disabled: action.disabled || undefined,
        'data-variant': action.variant,
        onClick: () => action.onClick?.(),
      }, action.label)),
    ]);
  },
});

// The bar of the selection: the count, "Clear selection", the center slot and the actions
export const BulkActionsBar = defineComponent({
  name: 'BulkActionsBar',
  props: { selectedCount: Number, actions: { type: Array, default: () => [] } },
  emits: ['clear', 'performed'],
  setup (props, { slots, emit }) {
    return () => props.selectedCount > 0
      ? h('div', { class: 'bulk-actions-bar' }, [
        h('span', { class: 'bulk-actions-bar__count' }, `${props.selectedCount} selected`),
        h('button', { type: 'button', class: 'bulk-actions-bar__clear', onClick: () => emit('clear') }, 'Clear selection'),
        slots.center?.(),
        ...props.actions.map(action => h('button', {
          type: 'button',
          class: 'bulk-action',
          disabled: action.disabled || undefined,
          onClick: () => action.onClick?.(),
        }, action.label)),
      ])
      : null;
  },
});

// The pagination of the indexes: the count, the previous and next buttons, and the page size
export const PaginationControls = defineComponent({
  name: 'PaginationControls',
  props: {
    pageIndex: Number,
    pageSize: Number,
    pageCount: Number,
    from: Number,
    to: Number,
    total: Number,
    controlsOnly: Boolean,
    itemLabel: String,
    itemsLabel: String,
    enableAdjustPageSize: Boolean,
    pageSizeOptions: Array,
    pageSizeLabel: String,
  },
  emits: ['page-change', 'page-size-change'],
  setup (props, { emit }) {
    return () => h('div', { class: 'pagination-controls' }, [
      props.controlsOnly ? null : h('span', { class: 'pagination-controls__count' }, `${props.from} – ${props.to} of ${props.total} ${props.total === 1 ? props.itemLabel : props.itemsLabel}`),
      props.pageCount > 1 ? h('button', { type: 'button', class: 'pagination-controls__prev', disabled: props.pageIndex <= 0 || undefined, onClick: () => emit('page-change', props.pageIndex - 1) }, 'Previous page') : null,
      props.pageCount > 1 ? h('span', { class: 'pagination-controls__page' }, `Page ${props.pageIndex + 1} of ${props.pageCount}`) : null,
      props.pageCount > 1 ? h('button', { type: 'button', class: 'pagination-controls__next', disabled: props.pageIndex >= props.pageCount - 1 || undefined, onClick: () => emit('page-change', props.pageIndex + 1) }, 'Next page') : null,
      props.enableAdjustPageSize && !props.controlsOnly
        ? h('select', { class: 'pagination-controls__size', value: props.pageSize, onChange: event => emit('page-size-change', Number(event.target.value)) },
          props.pageSizeOptions.map(size => h('option', { value: size }, size)))
        : null,
    ]);
  },
});

// The dialog: its content while it's active
export const Modal = defineComponent({
  // eslint-disable-next-line vue/multi-word-component-names -- Craft's component name
  name: 'Modal',
  props: { isActive: Boolean, label: String, width: String },
  emits: ['close'],
  setup (props, { slots }) {
    return () => props.isActive ? h('div', { class: 'modal', role: 'dialog', 'aria-label': props.label }, slots.default?.()) : null;
  },
});
