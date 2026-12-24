import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { router, useRemember } from '@inertiajs/vue3';
import { reactive } from 'vue';
import MessagesPage from '../../assets/pages/Messages.vue';
import { store } from '../../assets/store/TranslationsStore';
import TranslationsFooter from '../../assets/components/TranslationsFooter.vue';
import TranslationsList from '../../assets/components/TranslationsList.vue';
import TranslationsToolbar from '../../assets/components/TranslationsToolbar.vue';
import { sendActionRequest } from './helpers';

const props = {
  title: 'Messages',
  categories: ['site', 'emails'],
  category: 'site',
  permissions: { save: true, add: true, delete: true, export: true, translateWithAi: true },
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
  afterEach(() => vi.unstubAllGlobals());

  it('starts with a new state, for the category of its props', () => {
    store.commit('setSearch', 'from another visit');
    mount(MessagesPage, { props, attachTo: document.getElementById('main') });

    expect(store.state.search).toBe('');
    expect(store.state.category).toBe('site');
  });

  it('gives the permissions to its parts, and starts with the "Empty in" filter of the widget\'s links', () => {
    const wrapper = mount(MessagesPage, { props: { ...props, empty: 'fr' }, attachTo: document.getElementById('main') });

    expect(wrapper.findComponent(TranslationsToolbar).props()).toEqual({ addPermission: true, savePermission: true, exportPermission: true });
    expect(wrapper.findComponent(TranslationsList).props('savePermission')).toBe(true);
    expect(wrapper.findComponent(TranslationsFooter).props()).toEqual({ addPermission: true, deletePermission: true, aiPermission: true });
    expect(store.state.emptyMessages).toBe('fr');
  });

  it('asks to confirm leaving the unsaved changes, also the ones being saved for another category', async () => {
    mount(MessagesPage, { props, attachTo: document.getElementById('main') });
    await flushPromises();
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false);

    expect(beforeVisit('/admin/translations-admin/export-messages').preventDefault).not.toHaveBeenCalled();

    store.commit('setModifiedMessages', { fr: { 1: 'Unsaved' } });
    expect(beforeVisit('/admin/translations-admin/emails').preventDefault).toHaveBeenCalled();
    expect(beforeVisit('/admin/translations-admin/export-messages').preventDefault).toHaveBeenCalled();
    expect(confirm).toHaveBeenCalledTimes(2);

    // Being saved: they'd be lost if the save failed
    store.commit('setModifiedMessages', {});
    store.commit('setSavingMessages', { fr: { 1: 'Unsaved' } });
    expect(beforeVisit('/admin/translations-admin/emails').preventDefault).toHaveBeenCalled();
    expect(beforeVisit('/admin/translations-admin/export-messages').preventDefault).toHaveBeenCalled();

    // Left anyway
    confirm.mockReturnValue(true);
    expect(beforeVisit('/admin/translations-admin/emails').preventDefault).not.toHaveBeenCalled();
  });

  it('asks to confirm leaving the unsaved changes with Back or Forward, or by closing the tab', async () => {
    // Not in jsdom
    vi.stubGlobal('navigation', new EventTarget());
    mount(MessagesPage, { props, attachTo: document.getElementById('main') });
    await flushPromises();
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false);
    // Whether the page stays
    const stays = (target, type, data = {}) => !target.dispatchEvent(Object.assign(new Event(type, { cancelable: true }), data));
    const back = () => stays(window.navigation, 'navigate', { navigationType: 'traverse' });
    const close = () => stays(window, 'beforeunload');

    expect([back(), close()]).toEqual([false, false]);

    store.commit('setModifiedMessages', { fr: { 1: 'Unsaved' } });
    expect([back(), close()]).toEqual([true, true]);

    // The browser asks itself when the tab is closed
    confirm.mockReturnValue(true);
    expect([back(), close()]).toEqual([false, true]);
  });

  it('doesn\'t ask to confirm the background reloads of the page', async () => {
    mount(MessagesPage, { props, attachTo: document.getElementById('main') });
    await flushPromises();
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false);
    store.commit('setModifiedMessages', { fr: { 1: 'Unsaved' } });

    expect(beforeVisit('/admin/translations-admin/site', { only: ['alerts'] }).preventDefault).not.toHaveBeenCalled();
    expect(beforeVisit('/admin/translations-admin/site', { except: ['categories'] }).preventDefault).not.toHaveBeenCalled();
    expect(beforeVisit('/admin/translations-admin/site', { async: true }).preventDefault).not.toHaveBeenCalled();
    expect(confirm).not.toHaveBeenCalled();
  });

  it('asks to confirm with the message of Craft\'s own pages', async () => {
    mount(MessagesPage, { props, attachTo: document.getElementById('main') });
    await flushPromises();
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false);
    store.commit('setModifiedMessages', { fr: { 1: 'Unsaved' } });

    beforeVisit('/admin/translations-admin/export-messages');

    expect(confirm).toHaveBeenCalledWith('Any changes will be lost if you leave this page.');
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
    const remembered = useRemember.mock.results[useRemember.mock.calls.findIndex(([, key]) => key === 'translations-admin:messages')].value;
    store.commit('setSearch', 'home');
    store.commit('setSort', { property: store.state.sortProperty, direction: 'desc' });
    await flushPromises();

    expect(remembered).toMatchObject({ search: 'home', sortProperty: 'message', sortDirection: 'desc' });
  });

  it('keeps the search and the sort when choosing another category, not when coming back from another page', async () => {
    const main = document.getElementById('main');
    const wrapper = mount(MessagesPage, { props, attachTo: main });
    store.commit('setSearch', 'home');
    store.commit('setSort', { property: 'dateCreated', direction: 'desc' });
    await flushPromises();
    // The page of the other category is created right after this one is removed
    wrapper.unmount();
    const emails = mount(MessagesPage, { props: { ...props, category: 'emails' }, attachTo: main });
    expect(store.state).toMatchObject({ category: 'emails', search: 'home', sortProperty: 'dateCreated', sortDirection: 'desc' });

    emails.unmount();
    await flushPromises();
    mount(MessagesPage, { props, attachTo: main });
    expect(store.state).toMatchObject({ search: '', sortProperty: 'message', sortDirection: 'asc' });
  });

  it('keeps the search and the sort when choosing another category, not when coming back from another page', async () => {
    const main = document.getElementById('main');
    const wrapper = mount(MessagesPage, { props, attachTo: main });
    store.commit('setSearch', 'home');
    store.commit('setSort', { property: 'dateCreated', direction: 'desc' });
    await flushPromises();
    // The page of the other category is created right after this one is removed
    wrapper.unmount();
    const emails = mount(MessagesPage, { props: { ...props, category: 'emails' }, attachTo: main });
    expect(store.state).toMatchObject({ category: 'emails', search: 'home', sortProperty: 'dateCreated', sortDirection: 'desc' });

    emails.unmount();
    await flushPromises();
    mount(MessagesPage, { props, attachTo: main });
    expect(store.state).toMatchObject({ search: '', sortProperty: 'message', sortDirection: 'asc' });
  });

  it('stops listening to the visits once left', () => {
    const removeListener = vi.fn();
    router.on.mockReturnValueOnce(removeListener);
    const wrapper = mount(MessagesPage, { props, attachTo: document.getElementById('main') });

    wrapper.unmount();

    expect(removeListener).toHaveBeenCalled();
  });
});
