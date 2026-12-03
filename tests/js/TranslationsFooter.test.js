import { describe, expect, it, vi } from 'vitest';
import { flushPromises } from '@vue/test-utils';
import { showError, showSuccess, t } from '@craftcms/cp';
import TranslationsFooter from '../../assets/components/TranslationsFooter.vue';
import { store } from '../../assets/store/TranslationsStore';
import { items, mountComponent, sendActionRequest, setSourceMessages, sourceMessage } from './helpers';

const permissions = { addPermission: true, deletePermission: true, exportPermission: true };
const button = (wrapper, label) => wrapper.findAll('craft-button').find(b => b.text().includes(label));

describe('the footer', () => {
  it('asks to confirm how many messages are deleted, and deletes them', async () => {
    setSourceMessages(items(3));
    store.commit('setCheckedSourceMessages', [1, 3]);
    sendActionRequest.mockResolvedValue({ data: { success: true } });
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(true);
    const { wrapper } = mountComponent(TranslationsFooter, permissions);

    await button(wrapper, 'Delete').trigger('click');
    await flushPromises();

    expect(t).toHaveBeenCalledWith(expect.stringContaining('{count, plural'), { count: 2 }, 'translations-admin');
    expect(confirm).toHaveBeenCalled();
    expect(sendActionRequest).toHaveBeenCalledWith(
      'POST',
      'translations-admin/messages/delete',
      { data: { sourceMessageId: [1, 3] } }
    );
    expect(store.state.sourceMessages.map(s => s.id)).toEqual([2]);
    expect(store.state.checkedSourceMessages).toEqual([]);
    expect(t).toHaveBeenCalledWith('{count, plural, =1{Translation deleted} other{# translations deleted}}', { count: 2 }, 'translations-admin');
    expect(showSuccess).toHaveBeenCalled();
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

  it('keeps the copied translations when the page is created again (Back or Forward to another category)', async () => {
    store.commit('setCategory', 'site');
    setSourceMessages(items(1));
    store.commit('setCheckedSourceMessages', [1]);
    const first = mountComponent(TranslationsFooter, permissions);
    await button(first.wrapper, 'Copy translations').trigger('click');
    first.wrapper.unmount();

    // The page of another category
    store.commit('setCheckedSourceMessages', []);
    store.commit('setCategory', 'other');
    const { wrapper } = mountComponent(TranslationsFooter, permissions);
    await flushPromises();

    expect(button(wrapper, 'Paste translations').isVisible()).toBe(true);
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

    expect(button(wrapper, 'Paste translations').attributes('disabled')).toBeDefined();
    await button(wrapper, 'Paste translations').trigger('click');
    expect(sendActionRequest).toHaveBeenCalledTimes(1);
  });

  it('tells how many messages were already in the category when pasting', async () => {
    store.commit('setCategory', 'site');
    setSourceMessages(items(2));
    store.commit('setCheckedSourceMessages', [1, 2]);
    sendActionRequest.mockResolvedValue({ data: { success: true, sourceMessages: [sourceMessage(5, 'Item 001')] } });
    const { wrapper } = mountComponent(TranslationsFooter, permissions);

    await button(wrapper, 'Copy translations').trigger('click');
    store.commit('setCheckedSourceMessages', []);
    store.commit('setCategory', 'other');
    await flushPromises();
    await button(wrapper, 'Paste translations').trigger('click');
    await flushPromises();

    expect(t).toHaveBeenCalledWith(expect.stringContaining('already in the category'), { count: 1 }, 'translations-admin');
    expect(showSuccess).toHaveBeenCalledWith(expect.stringContaining('Translations pasted, except'));
  });

  it('exports the whole category, or the selected messages', async () => {
    store.commit('setCategory', 'site');
    setSourceMessages([sourceMessage(1, 'Item 10'), sourceMessage(2, 'Item 2'), sourceMessage(3, 'Other')]);
    sendActionRequest.mockResolvedValue({ data: new Blob(['Key']), headers: { 'content-disposition': 'attachment; filename=translations-site.csv' } });
    const { wrapper } = mountComponent(TranslationsFooter, permissions);
    const exported = async () => {
      sendActionRequest.mockClear();
      await button(wrapper, 'Export').trigger('click');
      await flushPromises();
      return sendActionRequest.mock.calls[0];
    };

    // Downloaded as a file, without leaving the page
    expect(await exported()).toEqual(['POST', 'translations-admin/export/export', { data: { category: 'site' }, responseType: 'blob' }]);
    expect(URL.createObjectURL).toHaveBeenCalled();

    store.commit('setCheckedSourceMessages', [2, 1]);
    expect((await exported())[2].data.sourceMessageId).toEqual([2, 1]);
  });

  it('shows an error when the export fails', async () => {
    store.commit('setCategory', 'site');
    setSourceMessages(items(1));
    const { wrapper } = mountComponent(TranslationsFooter, permissions);
    sendActionRequest.mockRejectedValue(new Error('Forbidden'));

    await button(wrapper, 'Export').trigger('click');
    await flushPromises();

    expect(showError).toHaveBeenCalledWith('Translations could not be exported');
  });

  it('paginates the messages', async () => {
    setSourceMessages(items(130));
    const { wrapper } = mountComponent(TranslationsFooter, permissions);
    const pageNumbers = () => wrapper.findAll('.page-number').map(b => b.text());

    expect(pageNumbers()).toEqual(['1', '2', '3', '4']);
    expect(wrapper.find('.page-first').attributes('disabled')).toBeDefined();

    await wrapper.find('.page-last').trigger('click');
    expect(store.state.page).toBe(4);
    expect(pageNumbers()).toEqual(['2', '3', '4']);
    expect(wrapper.find('.page-number.active').attributes('aria-current')).toBe('page');

    // Fewer messages: back to the new last page
    store.commit('setFilteredSourceMessages', store.state.sourceMessages.slice(0, 50));
    await flushPromises();
    expect(store.state.page).toBe(2);
    expect(wrapper.find('.page-info').text()).toContain('41-50');

    // A single page: the buttons are disabled
    store.commit('setFilteredSourceMessages', store.state.sourceMessages.slice(0, 5));
    await flushPromises();
    expect(pageNumbers()).toEqual(['1']);
    expect(wrapper.find('.page-last').attributes('disabled')).toBeDefined();
  });

  it('tells the displayed messages in one translatable text', () => {
    setSourceMessages(items(45));
    mountComponent(TranslationsFooter, permissions);

    expect(t).toHaveBeenCalledWith('{first}-{last} of {total, plural, =1{# translation} other{# translations}}', { first: 1, last: 40, total: 45 }, 'translations-admin');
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
    respond({ data: { success: true } });
    await flushPromises();

    expect(store.state.checkedSourceMessages).toEqual([7]);
    expect(store.state.sourceMessages.map(s => s.id)).toEqual([1, 7]);
  });
});
