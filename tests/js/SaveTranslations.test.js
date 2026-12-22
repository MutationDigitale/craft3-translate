import { describe, expect, it } from 'vitest';
import { flushPromises } from '@vue/test-utils';
import { showError, showSuccess, useShortcut } from '@craftcms/cp';
import SaveTranslations from '../../assets/components/SaveTranslations.vue';
import { store } from '../../assets/store/TranslationsStore';
import { mountComponent, sendActionRequest, setSourceMessages, sourceMessage } from './helpers';

// Ctrl+S on the page
function pressSave () {
  const event = new KeyboardEvent('keydown', { key: 's', ctrlKey: true, bubbles: true, cancelable: true });
  document.body.dispatchEvent(event);
  return event;
}

async function mountSave (modifiedMessages) {
  const mounted = mountComponent(SaveTranslations);
  store.commit('setModifiedMessages', modifiedMessages);
  await flushPromises();

  return mounted;
}

describe('the save button', () => {
  it('sends the translations as JSON, which keeps their line breaks', async () => {
    sendActionRequest.mockResolvedValue({ data: { success: true, conflicts: [], deleted: [] } });
    const { wrapper } = await mountSave({ fr: { 1: 'Ligne 1\nLigne 2' } });

    await wrapper.find('.save-button').trigger('click');
    await flushPromises();

    expect(sendActionRequest).toHaveBeenCalledWith(
      'POST',
      'translations-admin/messages/save',
      { data: { translations: { fr: { 1: 'Ligne 1\nLigne 2' } }, originals: {} } }
    );
    expect(store.state.lastSave).toEqual({ messages: { fr: { 1: 'Ligne 1\nLigne 2' } } });
    // The success style of the notifications of Craft
    expect(showSuccess).toHaveBeenCalledWith('Translations saved');
  });

  it('saves with the Ctrl+S shortcut', async () => {
    sendActionRequest.mockReturnValue(new Promise(() => {}));
    await mountSave({ fr: { 1: 'x' } });

    // The "Save page as" dialog of the browser isn't opened
    expect(pressSave().defaultPrevented).toBe(true);
    expect(sendActionRequest).toHaveBeenCalledTimes(1);

    // Not again while saving
    pressSave();
    expect(sendActionRequest).toHaveBeenCalledTimes(1);
  });

  it('registers Ctrl+S with the shortcuts of the control panel, also in the fields', async () => {
    await mountSave({ fr: { 1: 'x' } });

    expect(useShortcut).toHaveBeenCalledWith('Control+S', expect.any(Function), expect.objectContaining({
      description: 'Save',
      ignoreInputs: false,
      preventDefault: 'always',
    }));
  });

  it('marks the translations as being saved during the request', async () => {
    let respond;
    sendActionRequest.mockReturnValue(new Promise(resolve => { respond = resolve; }));
    const { wrapper } = await mountSave({ fr: { 1: 'x' } });

    await wrapper.find('.save-button').trigger('click');
    expect(store.state.savingMessages).toEqual({ fr: { 1: 'x' } });
    expect(store.getters.isModified, 'Still modified until the response').toBe(true);

    respond({ data: { success: true, conflicts: [], deleted: [] } });
    await flushPromises();
    expect(store.state.savingMessages).toEqual({});
  });

  it('does not save without changes, and removes the shortcut when it is unmounted', async () => {
    const { wrapper } = await mountSave({});

    pressSave();
    expect(sendActionRequest).not.toHaveBeenCalled();

    store.commit('setModifiedMessages', { fr: { 1: 'x' } });
    wrapper.unmount();
    expect(pressSave().defaultPrevented).toBe(false);
    expect(sendActionRequest).not.toHaveBeenCalled();
  });

  it('shows why the translations are not saved', async () => {
    sendActionRequest.mockResolvedValue({ data: { success: false, error: 'Translations not saved: the syntax of “{” is invalid.' } });
    const { wrapper } = await mountSave({ fr: { 1: '{' } });

    await wrapper.find('.save-button').trigger('click');
    await flushPromises();

    expect(showError).toHaveBeenCalledWith('Translations not saved: the syntax of “{” is invalid.');
    expect(store.state.modifiedMessages).toEqual({ fr: { 1: '{' } });
  });

  it('leaves the state of the next page alone when the save completes after the page was left', async () => {
    let respond;
    sendActionRequest.mockReturnValue(new Promise((resolve) => {
      respond = resolve;
    }));
    const { wrapper } = await mountSave({ fr: { 1: 'x' } });
    await wrapper.find('.save-button').trigger('click');
    wrapper.unmount();

    // The next page saves its own translations meanwhile
    store.commit('setSavingMessages', { fr: { 2: 'y' } });
    respond({ data: { success: true, conflicts: [], deleted: [] } });
    await flushPromises();

    expect(store.state.savingMessages).toEqual({ fr: { 2: 'y' } });
  });

  it('keeps the changes when the translations are not saved', async () => {
    sendActionRequest.mockRejectedValue(new Error('Network Error'));
    const { wrapper } = await mountSave({ fr: { 1: 'x' } });

    await wrapper.find('.save-button').trigger('click');
    await flushPromises();

    expect(showError).toHaveBeenCalledWith('Translations not saved');
    expect(store.state.modifiedMessages).toEqual({ fr: { 1: 'x' } });
    expect(wrapper.find('.save-button').attributes('disabled')).toBeUndefined();
  });

  it('does not replace a translation someone else changed meanwhile: theirs is kept, or replaced by the user\'s', async () => {
    setSourceMessages([sourceMessage(1, 'Hello', { fr: 'Bonjour' }), sourceMessage(2, 'Bye', { fr: '' })]);
    sendActionRequest.mockResolvedValue({ data: { success: true, conflicts: [{ id: 1, language: 'fr', translation: 'Salut' }], deleted: [] } });
    const { wrapper } = await mountSave({ fr: { 1: 'Allô', 2: 'Au revoir' } });

    await wrapper.find('.save-button').trigger('click');
    await flushPromises();

    // The values the changes were made from
    expect(sendActionRequest).toHaveBeenLastCalledWith('POST', 'translations-admin/messages/save', {
      data: { translations: { fr: { 1: 'Allô', 2: 'Au revoir' } }, originals: { fr: { 1: 'Bonjour', 2: '' } } },
    });
    // Only the other one is saved
    expect(store.state.lastSave.messages).toEqual({ fr: { 2: 'Au revoir' } });
    expect(showSuccess).toHaveBeenCalledWith('Translations saved');
    expect(wrapper.find('.conflict-theirs').text()).toBe('Salut');
    expect(wrapper.find('.conflict-yours').text()).toBe('Allô');

    // Saved again, replacing theirs
    sendActionRequest.mockResolvedValue({ data: { success: true, conflicts: [], deleted: [] } });
    store.commit('setModifiedMessages', { fr: { 1: 'Allô' } });
    await wrapper.find('.overwrite-btn').trigger('click');
    await flushPromises();
    expect(sendActionRequest).toHaveBeenLastCalledWith('POST', 'translations-admin/messages/save', {
      data: { translations: { fr: { 1: 'Allô' } }, originals: { fr: { 1: 'Bonjour' } }, overwrite: true },
    });
    expect(wrapper.find('.conflicts-modal').exists()).toBe(false);
  });

  it('shows the translation "Save mine" saves: the one changed again during the save', async () => {
    setSourceMessages([sourceMessage(1, 'Hello', { fr: 'Bonjour' })]);
    let answer;
    sendActionRequest.mockReturnValueOnce(new Promise((resolve) => {
      answer = resolve;
    }));
    const { wrapper } = await mountSave({ fr: { 1: 'Allô' } });

    await wrapper.find('.save-button').trigger('click');
    store.commit('setModifiedMessages', { fr: { 1: 'Allô toi' } });
    answer({ data: { success: true, conflicts: [{ id: 1, language: 'fr', translation: 'Salut' }], deleted: [] } });
    await flushPromises();

    expect(wrapper.find('.conflict-yours').text()).toBe('Allô toi');

    // Closed without choosing (e.g. with Escape): the change stays unsaved
    await wrapper.findComponent({ name: 'Modal' }).vm.$emit('close');
    expect(wrapper.find('.conflicts-modal').exists()).toBe(false);
    expect(store.state.modifiedMessages).toEqual({ fr: { 1: 'Allô toi' } });
  });

  it('removes the messages someone else deleted meanwhile, and says their changes aren\'t saved', async () => {
    setSourceMessages([sourceMessage(1, 'Hello'), sourceMessage(2, 'Deleted')]);
    sendActionRequest.mockResolvedValue({ data: { success: true, conflicts: [], deleted: [2] } });
    const { wrapper } = await mountSave({ fr: { 1: 'Bonjour', 2: 'Supprimé' } });

    await wrapper.find('.save-button').trigger('click');
    await flushPromises();

    expect(store.state.lastSave.messages).toEqual({ fr: { 1: 'Bonjour' } });
    expect(store.state.sourceMessages.map(s => s.id)).toEqual([1]);
    expect(showError).toHaveBeenCalledWith(expect.stringContaining('deleted by someone else'));
  });

  it('keeps their translation, without the change', async () => {
    setSourceMessages([sourceMessage(1, 'Hello', { fr: 'Bonjour' })]);
    store.state.sourceMessages[0].languages.fr = 'Allô';
    sendActionRequest.mockResolvedValue({ data: { success: true, conflicts: [{ id: 1, language: 'fr', translation: 'Salut' }], deleted: [] } });
    const { wrapper } = await mountSave({ fr: { 1: 'Allô' } });

    await wrapper.find('.save-button').trigger('click');
    await flushPromises();
    expect(showSuccess).not.toHaveBeenCalled();

    await wrapper.find('.keep-theirs-btn').trigger('click');
    expect(store.state.sourceMessages[0].languages.fr).toBe('Salut');
    expect(store.state.originalSourceMessages[0].languages.fr).toBe('Salut');
    expect(store.state.modifiedMessages).toEqual({});
    expect(wrapper.find('.conflicts-modal').exists()).toBe(false);
  });
});
