import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { router, useRemember } from '@inertiajs/vue3';
import { reactive } from 'vue';
import MessagesPage from '../../assets/pages/Messages.vue';
import { store, takeKeptChanges } from '../../assets/store/TranslationsStore';
import { sendActionRequest } from './helpers';

const props = {
  title: 'Messages',
  categories: ['site', 'emails'],
  category: 'site',
  categoriesUrl: '/admin/translations-admin',
  permissions: { save: true, add: true, delete: true, export: true },
};

// The listener of the Inertia visits registered by the page
function beforeVisit (url, options = {}) {
  const listener = router.on.mock.calls.find(([event]) => event === 'before')[1];
  const event = { detail: { visit: { url: new URL(url, window.location.origin), method: 'get', ...options } }, preventDefault: vi.fn() };
  listener(event);
  return event;
}

describe('the messages page', () => {
  beforeEach(() => {
    // The messages aren't loaded
    sendActionRequest.mockReturnValue(new Promise(() => {}));
  });

  it('starts with a new state, and changes category with its props', async () => {
    store.commit('setSearch', 'from another visit');
    const wrapper = mount(MessagesPage, { props, attachTo: document.getElementById('main') });

    expect(store.state.search).toBe('');
    expect(store.state.category).toBe('site');

    await wrapper.setProps({ category: 'emails' });
    expect(store.state.category).toBe('emails');
  });

  it('asks to confirm leaving the unsaved changes, but not the ones being saved for another category', async () => {
    mount(MessagesPage, { props, attachTo: document.getElementById('main') });
    await flushPromises();
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false);

    expect(beforeVisit('/admin/translations-admin/export-messages').preventDefault).not.toHaveBeenCalled();

    await store.dispatch('updateModifiedMessages', { fr: { 1: 'Unsaved' } });
    expect(beforeVisit('/admin/translations-admin/emails').preventDefault).toHaveBeenCalled();
    expect(beforeVisit('/admin/translations-admin/export-messages').preventDefault).toHaveBeenCalled();
    expect(confirm).toHaveBeenCalledTimes(2);

    // Being saved: the request goes on when another category is opened, not when the page is left
    store.commit('setSavingMessages', { fr: { 1: 'Unsaved' } });
    expect(beforeVisit('/admin/translations-admin/emails').preventDefault).not.toHaveBeenCalled();
    expect(beforeVisit('/admin/translations-admin/export-messages').preventDefault).toHaveBeenCalled();
  });

  it('doesn\'t ask to confirm the background reloads of the page', async () => {
    mount(MessagesPage, { props, attachTo: document.getElementById('main') });
    await flushPromises();
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false);
    await store.dispatch('updateModifiedMessages', { fr: { 1: 'Unsaved' } });

    expect(beforeVisit('/admin/translations-admin/site', { only: ['alerts'] }).preventDefault).not.toHaveBeenCalled();
    expect(beforeVisit('/admin/translations-admin/site', { except: ['categories'] }).preventDefault).not.toHaveBeenCalled();
    expect(beforeVisit('/admin/translations-admin/site', { async: true }).preventDefault).not.toHaveBeenCalled();
    expect(confirm).not.toHaveBeenCalled();
  });

  it('keeps the unsaved changes when the page is left without a confirmation (a Back that couldn\'t be canceled)', async () => {
    const wrapper = mount(MessagesPage, { props, attachTo: document.getElementById('main') });
    await flushPromises();
    await store.dispatch('updateModifiedMessages', { fr: { 1: 'Unsaved' } });

    wrapper.unmount();

    expect(takeKeptChanges('site')).toEqual({ fr: { 1: 'Unsaved' } });
  });

  it('doesn\'t keep the unsaved changes the user confirmed leaving', async () => {
    const wrapper = mount(MessagesPage, { props, attachTo: document.getElementById('main') });
    await flushPromises();
    vi.spyOn(window, 'confirm').mockReturnValue(true);
    await store.dispatch('updateModifiedMessages', { fr: { 1: 'Unsaved' } });

    expect(beforeVisit('/admin/translations-admin/export-messages').preventDefault).not.toHaveBeenCalled();
    wrapper.unmount();

    expect(takeKeptChanges('site')).toBeNull();
  });

  it('restores the search and the sort of the history entry (Back and Forward)', async () => {
    useRemember.mockReturnValueOnce(reactive({ search: 'saved', sortProperty: 'dateCreated', sortDirection: 'desc' }));
    mount(MessagesPage, { props, attachTo: document.getElementById('main') });
    await flushPromises();

    expect(store.state.search).toBe('saved');
    expect(store.state.sortProperty).toBe('dateCreated');
    expect(store.state.sortDirection).toBe('desc');
  });

  it('remembers the search and the sort in the history entry', async () => {
    mount(MessagesPage, { props, attachTo: document.getElementById('main') });
    const remembered = useRemember.mock.results.at(-1).value;
    store.commit('setSearch', 'home');
    store.commit('setSortDirection', 'desc');
    await flushPromises();

    expect(remembered).toMatchObject({ search: 'home', sortProperty: 'message', sortDirection: 'desc' });
  });

  it('stops listening to the visits once left', () => {
    const removeListener = vi.fn();
    router.on.mockReturnValueOnce(removeListener);
    const wrapper = mount(MessagesPage, { props, attachTo: document.getElementById('main') });

    wrapper.unmount();

    expect(removeListener).toHaveBeenCalled();
  });
});
