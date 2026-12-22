import { describe, expect, it, vi } from 'vitest';
import { flushPromises } from '@vue/test-utils';
import TranslationsFooter from '../../assets/components/TranslationsFooter.vue';
import { store } from '../../assets/store/TranslationsStore';
import { items, mountComponent, sendActionRequest, setSourceMessages, sourceMessage } from './helpers';

const permissions = { addPermission: true, deletePermission: true, exportPermission: true };
const button = (wrapper, label) => wrapper.findAll('button').find(b => b.text().includes(label));

describe('the footer', () => {
  it('asks to confirm how many messages are deleted, and deletes them', async () => {
    setSourceMessages(items(3));
    store.commit('setCheckedSourceMessages', [1, 3]);
    sendActionRequest.mockResolvedValue({ data: { success: true, deleted: [1, 3] } });
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(true);
    const { wrapper, craft } = mountComponent(TranslationsFooter, permissions);

    await button(wrapper, 'Delete').trigger('click');
    await flushPromises();

    expect(craft.t).toHaveBeenCalledWith('translations-admin', expect.stringContaining('{count, plural'), { count: 2 });
    expect(confirm).toHaveBeenCalled();
    expect(sendActionRequest).toHaveBeenCalledWith(
      'POST',
      'translations-admin/messages/delete',
      { data: { sourceMessageId: [1, 3] } }
    );
    expect(store.state.sourceMessages.map(s => s.id)).toEqual([2]);
    expect(store.state.checkedSourceMessages).toEqual([]);
    expect(craft.t).toHaveBeenCalledWith('translations-admin', '{count, plural, =1{Translation deleted} other{# translations deleted}}', { count: 2 });
    expect(craft.cp.displaySuccess).toHaveBeenCalled();
  });

  it('deletes nothing when the confirmation is canceled', async () => {
    setSourceMessages(items(3));
    store.commit('setCheckedSourceMessages', [1, 3]);
    vi.spyOn(window, 'confirm').mockReturnValue(false);
    const { wrapper } = mountComponent(TranslationsFooter, permissions);

    await button(wrapper, 'Delete').trigger('click');
    await flushPromises();

    expect(sendActionRequest).not.toHaveBeenCalled();
    expect(store.state.checkedSourceMessages).toEqual([1, 3]);
    expect(store.state.isDeleting).toBe(false);
  });

  it('only has the buttons of the user\'s permissions', () => {
    setSourceMessages(items(1));
    store.commit('setCheckedSourceMessages', [1]);
    const labels = ['Delete', 'Copy translations', 'Paste translations', 'Export'];
    const shown = props => {
      const { wrapper } = mountComponent(TranslationsFooter, props);
      return labels.filter(label => button(wrapper, label));
    };

    expect(shown({})).toEqual([]);
    expect(shown({ deletePermission: true })).toEqual(['Delete']);
    expect(shown({ addPermission: true })).toEqual(['Copy translations', 'Paste translations']);
    expect(shown({ exportPermission: true })).toEqual(['Export']);
  });

  it('removes the deleted messages when some weren\'t deleted, and tells why', async () => {
    setSourceMessages(items(3));
    store.commit('setCheckedSourceMessages', [1, 3]);
    sendActionRequest.mockResolvedValue({ data: { success: false, deleted: [1], error: 'A message wasn’t deleted.' } });
    vi.spyOn(window, 'confirm').mockReturnValue(true);
    const { wrapper, craft } = mountComponent(TranslationsFooter, permissions);

    await button(wrapper, 'Delete').trigger('click');
    await flushPromises();

    expect(store.state.sourceMessages.map(s => s.id)).toEqual([2, 3]);
    expect(store.state.checkedSourceMessages).toEqual([3]);
    expect(craft.cp.displayError).toHaveBeenCalledWith('A message wasn’t deleted.');
    // Also the one deleted
    expect(craft.t).toHaveBeenCalledWith('translations-admin', '{count, plural, =1{Translation deleted} other{# translations deleted}}', { count: 1 });
  });

  it('tells which languages weren\'t pasted', async () => {
    store.commit('setCategory', 'site');
    setSourceMessages(items(1));
    store.commit('setCheckedSourceMessages', [1]);
    sendActionRequest.mockResolvedValue({ data: { success: true, sourceMessages: [sourceMessage(5, 'Item 001')], skippedLanguages: ['en'] } });
    const { wrapper, craft } = mountComponent(TranslationsFooter, permissions);

    await button(wrapper, 'Copy translations').trigger('click');
    store.commit('setCheckedSourceMessages', []);
    store.commit('setCategory', 'other');
    await flushPromises();
    await button(wrapper, 'Paste translations').trigger('click');
    await flushPromises();

    expect(craft.cp.displayNotice).toHaveBeenCalledWith(expect.stringContaining('weren’t pasted'));
  });

  it('copies the saved translations, not the unsaved changes', async () => {
    store.commit('setCategory', 'site');
    setSourceMessages([sourceMessage(1, 'Hello', { fr: 'Bonjour' }), sourceMessage(2, 'Bye')]);
    store.state.sourceMessages[0].languages.fr = 'Unsaved change';
    store.commit('setCheckedSourceMessages', [1]);
    sendActionRequest.mockResolvedValue({ data: { success: true, sourceMessages: [sourceMessage(5, 'Hello', { fr: 'Bonjour' })] } });
    const { wrapper } = mountComponent(TranslationsFooter, permissions);

    await button(wrapper, 'Copy translations').trigger('click');
    store.commit('setCheckedSourceMessages', []);
    store.commit('setCategory', 'other');
    await flushPromises();
    await button(wrapper, 'Paste translations').trigger('click');
    await flushPromises();

    expect(sendActionRequest).toHaveBeenCalledWith(
      'POST',
      'translations-admin/messages/add-multiple',
      { data: { category: 'other', sourceMessages: [{ message: 'Hello', languages: { en: '', fr: 'Bonjour' } }] } }
    );
  });

  it('pastes only once when the button is clicked twice', async () => {
    store.commit('setCategory', 'site');
    setSourceMessages(items(1));
    store.commit('setCheckedSourceMessages', [1]);
    sendActionRequest.mockReturnValue(new Promise(() => {}));
    const { wrapper } = mountComponent(TranslationsFooter, permissions);

    await button(wrapper, 'Copy translations').trigger('click');
    store.commit('setCheckedSourceMessages', []);
    store.commit('setCategory', 'other');
    await flushPromises();
    await button(wrapper, 'Paste translations').trigger('click');
    await flushPromises();

    expect(button(wrapper, 'Paste translations').element.disabled).toBe(true);
    await button(wrapper, 'Paste translations').trigger('click');
    expect(sendActionRequest).toHaveBeenCalledTimes(1);
  });

  it('tells how many messages were already in the category when pasting', async () => {
    store.commit('setCategory', 'site');
    setSourceMessages(items(2));
    store.commit('setCheckedSourceMessages', [1, 2]);
    sendActionRequest.mockResolvedValue({ data: { success: true, sourceMessages: [sourceMessage(5, 'Item 001')] } });
    const { wrapper, craft } = mountComponent(TranslationsFooter, permissions);

    await button(wrapper, 'Copy translations').trigger('click');
    store.commit('setCheckedSourceMessages', []);
    store.commit('setCategory', 'other');
    await flushPromises();
    await button(wrapper, 'Paste translations').trigger('click');
    await flushPromises();

    expect(craft.t).toHaveBeenCalledWith('translations-admin', expect.stringContaining('already in the category'), { count: 1 });
    expect(craft.cp.displaySuccess).toHaveBeenCalledWith(expect.stringContaining('Translations pasted, except'));
  });

  it('shows why the server refused the pasted translations', async () => {
    store.commit('setCategory', 'site');
    setSourceMessages(items(1));
    store.commit('setCheckedSourceMessages', [1]);
    sendActionRequest.mockResolvedValue({ data: { success: false, error: 'HTML not allowed.' } });
    const { wrapper, craft } = mountComponent(TranslationsFooter, permissions);

    await button(wrapper, 'Copy translations').trigger('click');
    store.commit('setCheckedSourceMessages', []);
    store.commit('setCategory', 'other');
    await flushPromises();
    await button(wrapper, 'Paste translations').trigger('click');
    await flushPromises();

    expect(craft.cp.displayError).toHaveBeenCalledWith('HTML not allowed.');
  });

  it('exports the whole category, or the selected messages', async () => {
    store.commit('setCategory', 'site');
    setSourceMessages([sourceMessage(1, 'Item 10'), sourceMessage(2, 'Item 2'), sourceMessage(3, 'Other')]);
    const { wrapper, craft } = mountComponent(TranslationsFooter, permissions);
    const exportedIds = async () => {
      craft.downloadFromUrl.mockClear();
      await button(wrapper, 'Export').trigger('click');
      await flushPromises();
      return craft.downloadFromUrl.mock.calls[0][2].sourceMessageId;
    };

    expect(await exportedIds()).toBeUndefined();
    expect(craft.downloadFromUrl.mock.calls[0][2]).toEqual({ CRAFT_CSRF_TOKEN: 'csrf-token', category: 'site' });

    store.commit('setCheckedSourceMessages', [2, 1]);
    expect(await exportedIds()).toEqual([2, 1]);
  });


  it('shows an error when the export fails', async () => {
    store.commit('setCategory', 'site');
    setSourceMessages(items(1));
    const { wrapper, craft } = mountComponent(TranslationsFooter, permissions);
    craft.downloadFromUrl.mockRejectedValue(new Error('Forbidden'));

    await button(wrapper, 'Export').trigger('click');
    await flushPromises();

    expect(craft.cp.displayError).toHaveBeenCalledWith('Translations could not be exported');
  });

  it('paginates the messages', async () => {
    setSourceMessages(items(160));
    const { wrapper } = mountComponent(TranslationsFooter, permissions);
    const pageNumbers = () => wrapper.findAll('.page-number').map(b => b.text());

    expect(pageNumbers()).toEqual(['1', '2', '3', '4']);
    expect(wrapper.find('.page-first').element.disabled).toBe(true);

    await wrapper.find('.page-last').trigger('click');
    expect(store.state.page).toBe(4);
    expect(pageNumbers()).toEqual(['2', '3', '4']);
    expect(wrapper.find('.page-number.active').attributes('aria-current')).toBe('page');

    // Fewer messages: back to the new last page
    store.commit('setFilteredSourceMessages', store.state.sourceMessages.slice(0, 60));
    await flushPromises();
    expect(store.state.page).toBe(2);
    expect(wrapper.find('.page-info').text()).toContain('51-60');
  });

  it('tells the displayed messages in one translatable text', () => {
    setSourceMessages(items(55));
    const { craft } = mountComponent(TranslationsFooter, permissions);

    expect(craft.t).toHaveBeenCalledWith('translations-admin', '{first}-{last} of {total, plural, =1{# translation} other{# translations}}', { first: 1, last: 50, total: 55 });
  });

  it('keeps the selection of another category when a deletion completes after changing category', async () => {
    store.commit('setCategory', 'site');
    setSourceMessages(items(2));
    store.commit('setCheckedSourceMessages', [1]);
    let respond;
    sendActionRequest.mockReturnValue(new Promise(resolve => { respond = resolve; }));
    vi.spyOn(window, 'confirm').mockReturnValue(true);
    const { wrapper } = mountComponent(TranslationsFooter, permissions);

    await button(wrapper, 'Delete').trigger('click');
    store.commit('setCategory', 'other');
    setSourceMessages([sourceMessage(1, 'Same ID in the store'), sourceMessage(7, 'Other')]);
    store.commit('setCheckedSourceMessages', [7]);
    respond({ data: { success: true, deleted: [1] } });
    await flushPromises();

    expect(store.state.checkedSourceMessages).toEqual([7]);
    expect(store.state.sourceMessages.map(s => s.id)).toEqual([1, 7]);
  });

  it('chooses the number of translations per page, remembered by the browser', async () => {
    setSourceMessages(items(120));
    store.commit('setPage', 2);
    const { wrapper } = mountComponent(TranslationsFooter, permissions);

    await wrapper.find('.per-page select').setValue('100');

    expect(store.state.perPage).toBe(100);
    expect(store.state.page).toBe(1);
    expect(JSON.parse(localStorage.getItem('admin-translations-per-page'))).toBe(100);
    expect(wrapper.findAll('.page-number').map(b => b.text())).toEqual(['1', '2']);
  });

  it('tells how many translations are selected, also on other pages', async () => {
    setSourceMessages(items(60));
    const { wrapper, craft } = mountComponent(TranslationsFooter, permissions);
    expect(wrapper.find('.selection-count').text()).toBe('');

    store.commit('setCheckedSourceMessages', [1, 55]);
    await flushPromises();

    expect(craft.t).toHaveBeenCalledWith('translations-admin', '{count, plural, =1{# translation selected} other{# translations selected}}', { count: 2 });
  });
});
