import { describe, expect, it } from 'vitest';
import { flushPromises } from '@vue/test-utils';
import { showError, showSuccess } from '@craftcms/cp';
import TranslationsToolbar from '../../assets/components/TranslationsToolbar.vue';
import { store } from '../../assets/store/TranslationsStore';
import { useRemember } from '@inertiajs/vue3';
import { reactive } from 'vue';
import { items, mountComponent, sendActionRequest, setSourceMessages, sourceMessage } from './helpers';

async function add (wrapper, message) {
  await wrapper.find('textarea').setValue(message);
  await wrapper.find('.add-button').trigger('click');
  await flushPromises();
}

describe('adding a message', () => {
  it('sends the message as JSON and adds it to the list', async () => {
    store.commit('setCategory', 'site');
    sendActionRequest.mockResolvedValue({ data: { success: true, sourceMessage: sourceMessage(1, 'Line 1\nLine 2') } });
    const { wrapper } = mountComponent(TranslationsToolbar, { addPermission: true });

    await add(wrapper, 'Line 1\nLine 2');

    expect(sendActionRequest).toHaveBeenCalledWith(
      'POST',
      'translations-admin/messages/add',
      { data: { message: 'Line 1\nLine 2', category: 'site' } }
    );
    expect(store.state.sourceMessages.map(s => s.message)).toEqual(['Line 1\nLine 2']);
    expect(wrapper.find('textarea').element.value).toBe('');
    expect(showSuccess).toHaveBeenCalledWith('Translation added');
  });

  it('keeps the message when it is not added, and shows why', async () => {
    store.commit('setCategory', 'site');
    sendActionRequest.mockResolvedValue({ data: { success: false, error: 'This message already exists in the category.' } });
    const { wrapper } = mountComponent(TranslationsToolbar, { addPermission: true });

    await add(wrapper, 'Existing');

    expect(showError).toHaveBeenCalledWith('This message already exists in the category.');
    expect(wrapper.find('textarea').element.value).toBe('Existing');

    sendActionRequest.mockRejectedValue(new Error('Network Error'));
    await add(wrapper, 'Offline');
    expect(wrapper.find('textarea').element.value).toBe('Offline');
    expect(store.state.isAdding).toBe(false);
  });
});

describe('the filter', () => {
  it('restores the message being added from the history entry (Back or Forward)', () => {
    useRemember.mockReturnValueOnce(reactive({ messageToAdd: 'Typed before leaving' }));
    const { wrapper } = mountComponent(TranslationsToolbar, { addPermission: true, savePermission: true });

    expect(useRemember).toHaveBeenCalledWith(expect.anything(), 'translations-admin:add');
    expect(wrapper.find('.translations-toolbar textarea').element.value).toBe('Typed before leaving');
  });

  it('searches without submitting the form of the control panel on Enter', async () => {
    const { wrapper } = mountComponent(TranslationsToolbar, { addPermission: true, savePermission: true });
    const input = wrapper.find('.translations-toolbar__search input');

    await input.setValue('home');
    const event = new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true });
    input.element.dispatchEvent(event);

    expect(store.state.search).toBe('home');
    expect(event.defaultPrevented).toBe(true);
  });

  it('has an Empty filter for the displayed languages and for each language, like the status filter of the indexes', async () => {
    setSourceMessages([]);
    const { wrapper } = mountComponent(TranslationsToolbar, { addPermission: true });
    const select = wrapper.find('craft-select-rich');
    // Like Craft's rich select: its value is the one of the chosen option
    const choose = async (value) => {
      select.element.value = value;
      await select.trigger('change');
    };

    expect(wrapper.findAll('craft-option').map(option => option.text())).toEqual(['All', 'Empty in any displayed language', 'Empty in English', 'Empty in French']);
    expect(wrapper.findAll('craft-option').map(option => option.element.value)).toEqual(['', '*', 'en', 'fr']);
    expect(select.attributes('label')).toBe('Filter');

    await choose('*');
    expect(store.state.emptyMessages).toBe(true);

    await choose('fr');
    expect(store.state.emptyMessages).toBe('fr');
    expect(select.element.value).toBe('fr');

    await choose('');
    expect(store.state.emptyMessages).toBe(false);
  });

  it('sorts from the View menu', async () => {
    setSourceMessages([]);
    store.commit('setPage', 3);
    const { wrapper } = mountComponent(TranslationsToolbar, { addPermission: true });

    await wrapper.find('select.sort-select').setValue('dateCreated');
    expect(store.state.sortProperty).toBe('dateCreated');
    expect(store.state.page).toBe(1);

    await wrapper.find('.sort-desc').trigger('click');
    expect(store.state.sortDirection).toBe('desc');
    expect(wrapper.find('.sort-desc').attributes('aria-pressed')).toBe('true');
  });
});

describe('the columns menu', () => {
  it('shows or hides a language or the date column, and remembers it', async () => {
    setSourceMessages([]);
    const languagesBefore = store.state.languages;
    const { wrapper } = mountComponent(TranslationsToolbar, { addPermission: true });

    await wrapper.find('#language-checkbox-fr').setValue(false);
    await wrapper.find('#column-checkbox-dateCreated').setValue(false);

    expect(store.state.languages.map(language => language.checked)).toEqual([true, false]);
    expect(languagesBefore[1].checked).toBe(true);
    expect(store.state.columns.dateCreated.checked).toBe(false);
    expect(JSON.parse(localStorage.getItem('admin-translations-languages'))[1].checked).toBe(false);
    expect(JSON.parse(localStorage.getItem('admin-translations-columns')).dateCreated.checked).toBe(false);
  });
});

describe('the export button', () => {
  it('exports the whole category, or the selected messages', async () => {
    store.commit('setCategory', 'site');
    setSourceMessages([sourceMessage(1, 'Item 10'), sourceMessage(2, 'Item 2'), sourceMessage(3, 'Other')]);
    sendActionRequest.mockResolvedValue({ data: new Blob(['Key']), headers: { 'content-disposition': 'attachment; filename=translations-site.csv' } });
    const { wrapper } = mountComponent(TranslationsToolbar, { exportPermission: true });
    const exported = async () => {
      sendActionRequest.mockClear();
      await wrapper.find('.export-btn').trigger('click');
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
    const { wrapper } = mountComponent(TranslationsToolbar, { exportPermission: true });
    sendActionRequest.mockRejectedValue(new Error('Forbidden'));

    await wrapper.find('.export-btn').trigger('click');
    await flushPromises();

    expect(showError).toHaveBeenCalledWith('Translations could not be exported');
  });
});
