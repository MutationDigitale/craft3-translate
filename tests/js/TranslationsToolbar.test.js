import { describe, expect, it, vi } from 'vitest';
import { flushPromises } from '@vue/test-utils';
import { showError, showSuccess } from '@craftcms/cp';
import TranslationsToolbar from '../../assets/components/TranslationsToolbar.vue';
import { store } from '../../assets/store/TranslationsStore';
import { useRemember } from '@inertiajs/vue3';
import { reactive } from 'vue';
import { items, mountComponent, sendActionRequest, setSourceMessages, sourceMessage } from './helpers';

async function openDialog (wrapper) {
  if (!wrapper.find('.new-message-modal').exists()) {
    await wrapper.find('.new-message-btn').trigger('click');
  }
}

async function add (wrapper, message) {
  await openDialog(wrapper);
  await wrapper.find('.new-message-input').setValue(message);
  await wrapper.find('.new-message-modal').trigger('submit');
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
    // The dialog closes, and the next message starts empty
    expect(wrapper.find('.new-message-modal').exists()).toBe(false);
    await openDialog(wrapper);
    expect(wrapper.find('.new-message-input').element.value).toBe('');
    expect(showSuccess).toHaveBeenCalledWith('Translation added');
  });

  it('keeps the message when it is not added, and shows why', async () => {
    store.commit('setCategory', 'site');
    sendActionRequest.mockResolvedValue({ data: { success: false, error: 'This message already exists in the category.' } });
    const { wrapper } = mountComponent(TranslationsToolbar, { addPermission: true });

    await add(wrapper, 'Existing');

    expect(showError).toHaveBeenCalledWith('This message already exists in the category.');
    // The dialog stays open with the message, to change it
    expect(wrapper.find('.new-message-input').element.value).toBe('Existing');

    sendActionRequest.mockRejectedValue(new Error('Network Error'));
    await add(wrapper, 'Offline');
    expect(wrapper.find('.new-message-input').element.value).toBe('Offline');
    expect(store.state.isAdding).toBe(false);
  });
});

describe('the filter', () => {
  it('restores the message being added from the history entry (Back or Forward)', async () => {
    useRemember.mockReturnValueOnce(reactive({ messageToAdd: 'Typed before leaving' }));
    const { wrapper } = mountComponent(TranslationsToolbar, { addPermission: true, savePermission: true });

    expect(useRemember).toHaveBeenCalledWith(expect.anything(), 'translations-admin:add');
    await openDialog(wrapper);
    expect(wrapper.find('.new-message-input').element.value).toBe('Typed before leaving');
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

  it('offers "Use defaults" once the view is changed, which restores the default sort and columns', async () => {
    setSourceMessages([]);
    const { wrapper } = mountComponent(TranslationsToolbar, { addPermission: true });
    expect(wrapper.find('.use-defaults-btn').exists()).toBe(false);

    await wrapper.find('.sort-desc').trigger('click');
    await wrapper.find('#language-checkbox-fr').setValue(false);
    await wrapper.find('#column-checkbox-dateUpdated').setValue(true);
    expect(wrapper.find('.use-defaults-btn').exists()).toBe(true);

    await wrapper.find('.use-defaults-btn').trigger('click');

    expect([store.state.sortProperty, store.state.sortDirection]).toEqual(['message', 'asc']);
    expect(store.state.languages.map(language => language.checked)).toEqual([true, true]);
    expect([store.state.columns.dateCreated.checked, store.state.columns.dateUpdated.checked]).toEqual([true, false]);
    expect(JSON.parse(localStorage.getItem('admin-translations-columns')).dateUpdated.checked).toBe(false);
    expect(wrapper.find('.use-defaults-btn').exists()).toBe(false);
  });

  it('closes the View menu with its Close button', async () => {
    setSourceMessages([]);
    const { wrapper } = mountComponent(TranslationsToolbar, { addPermission: true });
    const menu = wrapper.find('craft-popover.view-menu').element;
    // Like Craft's craft-popover
    menu.hide = vi.fn();

    await wrapper.find('.view-close-btn').trigger('click');

    expect(menu.hide).toHaveBeenCalled();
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

    // In the order of the list, not of the clicks
    store.commit('setCheckedSourceMessages', [2, 1]);
    expect((await exported())[2].data.sourceMessageId).toEqual([1, 2]);
    store.commit('setSort', { property: store.state.sortProperty, direction: 'desc' });
    expect((await exported())[2].data.sourceMessageId).toEqual([2, 1]);
    store.commit('setSort', { property: store.state.sortProperty, direction: 'asc' });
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

describe('the New message dialog', () => {
  it('adds with Ctrl/Cmd + Enter, not with an empty message, and closes with Cancel or Escape', async () => {
    store.commit('setCategory', 'site');
    sendActionRequest.mockResolvedValue({ data: { success: true, sourceMessage: sourceMessage(1, 'Hello') } });
    const { wrapper } = mountComponent(TranslationsToolbar, { addPermission: true });

    expect(wrapper.find('textarea').exists()).toBe(false);
    await openDialog(wrapper);
    expect(wrapper.text()).toContain('site');

    await wrapper.find('.new-message-input').setValue('   ');
    await wrapper.find('.new-message-input').trigger('keydown', { key: 'Enter', ctrlKey: true });
    expect(sendActionRequest).not.toHaveBeenCalled();

    for (const modifier of ['ctrlKey', 'metaKey']) {
      sendActionRequest.mockClear();
      await openDialog(wrapper);
      await wrapper.find('.new-message-input').setValue('Hello');
      await wrapper.find('.new-message-input').trigger('keydown', { key: 'Enter', [modifier]: true });
      await flushPromises();
      expect(sendActionRequest, modifier).toHaveBeenCalledTimes(1);
    }

    await openDialog(wrapper);
    await wrapper.find('.new-message-cancel').trigger('click');
    expect(wrapper.find('.new-message-modal').exists()).toBe(false);
    await openDialog(wrapper);
    await wrapper.findComponent({ name: 'Modal' }).vm.$emit('close');
    expect(wrapper.find('.new-message-modal').exists()).toBe(false);
  });

  it('warns about a message whose placeholders have a syntax error, but still adds it', async () => {
    const { wrapper } = mountComponent(TranslationsToolbar, { addPermission: true });
    await openDialog(wrapper);

    await wrapper.find('.new-message-input').setValue('Hello {name}, you have {count new messages');
    expect(wrapper.find('.new-message-modal__warning').text()).toBe('“{count” is missing its “}”. The site would show the text as it is, without the values.');
    expect(wrapper.find('.new-message-input').attributes('aria-describedby')).toBe('new-message-icu-warning');
    expect(wrapper.find('.new-message-submit').attributes('disabled')).toBeUndefined();

    await wrapper.find('.new-message-input').setValue('Hello {name}');
    expect(wrapper.find('.new-message-modal__warning').exists()).toBe(false);
  });
});

describe('the buttons', () => {
  it.each([['addPermission', '.new-message-btn'], ['savePermission', '.save-button'], ['exportPermission', '.export-btn']])('are only shown with their permission: %s', (permission, button) => {
    const { wrapper } = mountComponent(TranslationsToolbar, { [permission]: true });
    expect(['.new-message-btn', '.save-button', '.export-btn'].filter(selector => wrapper.find(selector).exists())).toEqual([button]);
  });
});
