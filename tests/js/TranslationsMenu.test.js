import { describe, expect, it } from 'vitest';
import { router } from '@inertiajs/vue3';
import TranslationsMenu from '../../assets/components/TranslationsMenu.vue';
import { store } from '../../assets/store/TranslationsStore';
import { mountComponent } from './helpers';

describe('the categories menu', () => {
  it('links to the categories and marks the current one', async () => {
    store.commit('setCategory', 'site');
    const { wrapper } = mountComponent(TranslationsMenu, { categories: ['site', 'site.forms', 'forms/contact', 'a b#?'] });
    const links = wrapper.findAll('craft-nav-item');

    // The slashes are kept (Apache refuses %2F by default), the other characters are encoded
    expect(links.map(a => a.attributes('href'))).toEqual([
      '/admin/translations-admin/site',
      '/admin/translations-admin/site.forms',
      '/admin/translations-admin/forms/contact',
      '/admin/translations-admin/a%20b%23%3F',
    ]);
    // The component sets aria-current on its link
    expect(links.map(a => a.attributes('current'))).toEqual(['true', undefined, undefined, undefined]);

    // The page gets the new category from the control panel
    store.commit('setCategory', 'site.forms');
    await wrapper.vm.$nextTick();
    expect(links.map(a => a.attributes('current'))).toEqual([undefined, 'true', undefined, undefined]);
  });

  it('opens a category with a visit of the control panel that keeps the page', async () => {
    store.commit('setCategory', 'site');
    const { wrapper } = mountComponent(TranslationsMenu, { categories: ['site', 'emails'] });

    await wrapper.findAll('craft-nav-item')[1].trigger('click');

    expect(router.visit).toHaveBeenCalledWith('/admin/translations-admin/emails', { preserveState: true, preserveScroll: true });
  });

  it('does nothing for the current category', async () => {
    store.commit('setCategory', 'site');
    const { wrapper } = mountComponent(TranslationsMenu, { categories: ['site', 'emails'] });

    await wrapper.findAll('craft-nav-item')[0].trigger('click');

    expect(router.visit).not.toHaveBeenCalled();
  });

  it('leaves the links opened in a new tab to the browser', async () => {
    store.commit('setCategory', 'site');
    const { wrapper } = mountComponent(TranslationsMenu, { categories: ['site', 'emails'] });

    await wrapper.findAll('craft-nav-item')[1].trigger('click', { ctrlKey: true });

    expect(router.visit).not.toHaveBeenCalled();
  });
});
