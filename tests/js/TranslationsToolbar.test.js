import { describe, expect, it } from 'vitest';
import { flushPromises } from '@vue/test-utils';
import { showError, showSuccess } from '@craftcms/cp';
import TranslationsToolbar from '../../assets/components/TranslationsToolbar.vue';
import { store } from '../../assets/store/TranslationsStore';
import { useRemember } from '@inertiajs/vue3';
import { reactive } from 'vue';
import { mountComponent, sendActionRequest, setSourceMessages, sourceMessage } from './helpers';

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

  it('has an Empty filter for the displayed languages and for each language', async () => {
    setSourceMessages([]);
    const { wrapper } = mountComponent(TranslationsToolbar, { addPermission: true });
    const select = () => wrapper.find('select.filter-select');

    expect(select().findAll('option').map(option => option.text())).toEqual(['All', 'Empty in any displayed language', 'Empty in English', 'Empty in French']);
    await select().setValue('*');
    expect(store.state.emptyMessages).toBe(true);

    await select().setValue('fr');
    expect(store.state.emptyMessages).toBe('fr');
    expect(select().element.value).toBe('fr');
    // The accessible name tells the chosen filter
    expect(select().attributes('aria-label')).toBe('Filter: Empty in French');

    await select().setValue('');
    expect(store.state.emptyMessages).toBe(false);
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
