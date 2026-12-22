import { describe, expect, it, vi } from 'vitest';
import TranslationsMenu from '../../assets/components/TranslationsMenu.vue';
import { store } from '../../assets/store/TranslationsStore';
import { mountComponent } from './helpers';

describe('the categories menu', () => {
  it('links to the categories and marks the current one', async () => {
    store.commit('setCategory', 'site');
    const { wrapper } = mountComponent(TranslationsMenu, { categories: ['site', 'site.forms', 'forms/contact', 'a b#?'] });
    const links = wrapper.findAll('a');

    // The slashes are kept (Apache refuses %2F by default), the other characters are encoded
    expect(links.map(a => a.attributes('href'))).toEqual([
      '/admin/translations-admin/site',
      '/admin/translations-admin/site.forms',
      '/admin/translations-admin/forms/contact',
      '/admin/translations-admin/a%20b%23%3F',
    ]);
    expect(links.map(a => a.attributes('aria-current'))).toEqual(['page', undefined, undefined, undefined]);

    await links[1].trigger('click');
    expect(store.state.category).toBe('site.forms');
    expect(links.map(a => a.attributes('aria-current'))).toEqual([undefined, 'page', undefined, undefined]);
  });

  it('goes back to the current category when a Back is canceled, keeping the next entries', async () => {
    store.commit('setCategory', 'site');
    const { wrapper } = mountComponent(TranslationsMenu, { categories: ['site', 'emails'] });
    const siteIndex = window.history.state.translationsIndex;
    await wrapper.findAll('a')[1].trigger('click');
    expect(window.history.state).toMatchObject({ translationsCategory: 'emails', translationsIndex: siteIndex + 1 });
    await store.dispatch('updateModifiedMessages', { fr: { 1: 'Unsaved' } });
    vi.spyOn(window, 'confirm').mockReturnValue(false);
    const go = vi.spyOn(window.history, 'go').mockImplementation(() => {});
    const pushState = vi.spyOn(window.history, 'pushState');

    // Back to the entry of "site"
    window.dispatchEvent(new PopStateEvent('popstate', { state: { translationsCategory: 'site', translationsIndex: siteIndex } }));

    expect(store.state.category).toBe('emails');
    expect(go).toHaveBeenCalledWith(1);
    expect(pushState).not.toHaveBeenCalled();
  });

  it('asks to confirm leaving the unsaved changes, and keeps the category when it is canceled', async () => {
    store.commit('setCategory', 'site');
    const { wrapper } = mountComponent(TranslationsMenu, { categories: ['site', 'emails'] });
    await store.dispatch('updateModifiedMessages', { fr: { 1: 'Unsaved' } });
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false);

    await wrapper.findAll('a')[1].trigger('click');
    expect(confirm).toHaveBeenCalledTimes(1);
    expect(store.state.category).toBe('site');

    confirm.mockReturnValue(true);
    await wrapper.findAll('a')[1].trigger('click');
    expect(store.state.category).toBe('emails');
  });

  it('does not ask to confirm leaving for the changes being saved', async () => {
    store.commit('setCategory', 'site');
    const { wrapper } = mountComponent(TranslationsMenu, { categories: ['site', 'emails'] });
    await store.dispatch('updateModifiedMessages', { fr: { 1: 'Saving' } });
    store.commit('setSavingMessages', { fr: { 1: 'Saving' } });
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false);

    await wrapper.findAll('a')[1].trigger('click');

    expect(confirm).not.toHaveBeenCalled();
    expect(store.state.category).toBe('emails');
  });

  it('leaves the links opened in a new tab to the browser', async () => {
    store.commit('setCategory', 'site');
    const { wrapper } = mountComponent(TranslationsMenu, { categories: ['site', 'emails'] });

    await wrapper.findAll('a')[1].trigger('click', { ctrlKey: true });
    expect(store.state.category).toBe('site');
  });
});
