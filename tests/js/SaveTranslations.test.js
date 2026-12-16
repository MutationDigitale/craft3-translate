import { describe, expect, it, vi } from 'vitest';
import { flushPromises } from '@vue/test-utils';
import SaveTranslations from '../../assets/components/SaveTranslations.vue';
import { store } from '../../assets/store/TranslationsStore';
import { mountComponent, sendActionRequest, setSourceMessages, sourceMessage } from './helpers';

async function mountSave (modifiedMessages) {
  const mounted = mountComponent(SaveTranslations);
  await store.dispatch('updateModifiedMessages', modifiedMessages);
  await flushPromises();

  return mounted;
}

describe('the save button', () => {
  it('sends the translations as JSON, which keeps their line breaks', async () => {
    sendActionRequest.mockResolvedValue({ data: { success: true, conflicts: [], deleted: [] } });
    const { wrapper, craft, emitter } = await mountSave({ fr: { 1: 'Ligne 1\nLigne 2' } });
    const saved = vi.fn();
    emitter.on('translations-saved', saved);

    await wrapper.find('button.submit').trigger('click');
    await flushPromises();

    expect(sendActionRequest).toHaveBeenCalledWith(
      'POST',
      'translations-admin/messages/save',
      { data: { translations: { fr: { 1: 'Ligne 1\nLigne 2' } }, originals: {} } }
    );
    expect(saved).toHaveBeenCalledWith({ messages: { fr: { 1: 'Ligne 1\nLigne 2' } }, loadCount: 0 });
    // The success style of the notifications of Craft
    expect(craft.cp.displaySuccess).toHaveBeenCalledWith('Translations saved');
  });

  it('shows why the server refused the translations', async () => {
    sendActionRequest.mockResolvedValue({ data: { success: false, error: 'Not allowed in en.' } });
    const { wrapper, craft } = await mountSave({ en: { 1: 'x' } });

    await wrapper.find('button.submit').trigger('click');
    await flushPromises();

    expect(craft.cp.displayError).toHaveBeenCalledWith('Not allowed in en.');
  });

  it('saves with the Ctrl+S shortcut of Craft, but not with Shift', async () => {
    sendActionRequest.mockReturnValue(new Promise(() => {}));
    const { garnish } = await mountSave({ fr: { 1: 'x' } });

    expect(garnish.uiLayerManager.registerShortcut).toHaveBeenCalledWith({ keyCode: 83, ctrl: true }, expect.any(Function), 0);

    garnish.uiLayerManager.press({ keyCode: 83, ctrl: true, shift: true });
    expect(sendActionRequest).not.toHaveBeenCalled();

    garnish.uiLayerManager.press({ keyCode: 83, ctrl: true });
    expect(sendActionRequest).toHaveBeenCalledTimes(1);

    // Not again while saving
    garnish.uiLayerManager.press({ keyCode: 83, ctrl: true });
    expect(sendActionRequest).toHaveBeenCalledTimes(1);
  });

  it('saves with Ctrl+S while the Filter or Columns menu is open, but not another layer', async () => {
    sendActionRequest.mockReturnValue(new Promise(() => {}));
    const { garnish } = await mountSave({ fr: { 1: 'x' } });
    const menu = document.createElement('div');
    menu.className = 'menu translations-menu';

    garnish.uiLayerManager.addLayer(document.createElement('div'));
    garnish.uiLayerManager.press({ keyCode: 83, ctrl: true });
    expect(sendActionRequest, 'A modal of Craft').not.toHaveBeenCalled();
    garnish.uiLayerManager.removeLayer();

    garnish.uiLayerManager.addLayer(menu);
    garnish.uiLayerManager.press({ keyCode: 83, ctrl: true });
    expect(sendActionRequest).toHaveBeenCalledTimes(1);

    // Removed with the menu's layer
    garnish.uiLayerManager.removeLayer();
    expect(garnish.uiLayerManager.shortcuts).toHaveLength(1);
  });

  it('marks the translations as being saved during the request: changing category doesn\'t lose them', async () => {
    let respond;
    sendActionRequest.mockReturnValue(new Promise(resolve => { respond = resolve; }));
    const { wrapper } = await mountSave({ fr: { 1: 'x' } });

    expect(store.getters.hasUnsavedChanges).toBe(true);
    await wrapper.find('button.submit').trigger('click');
    expect(store.getters.hasUnsavedChanges).toBe(false);
    expect(store.getters.isModified, 'Still modified until the response').toBe(true);

    // Changed again during the request
    await store.dispatch('updateModifiedMessages', { fr: { 1: 'y' } });
    expect(store.getters.hasUnsavedChanges).toBe(true);

    respond({ data: { success: true, conflicts: [], deleted: [] } });
    await flushPromises();
    expect(store.state.savingMessages).toEqual({});
  });

  it('does not save without changes, and removes the shortcut when it is unmounted', async () => {
    const { wrapper, garnish } = await mountSave({});

    garnish.uiLayerManager.press({ keyCode: 83, ctrl: true });
    expect(sendActionRequest).not.toHaveBeenCalled();

    wrapper.unmount();
    expect(garnish.uiLayerManager.shortcuts).toEqual([]);
    expect(garnish.uiLayerManager.off).toHaveBeenCalledWith('addLayer', expect.any(Function));
  });


  it('keeps the changes when the translations are not saved', async () => {
    sendActionRequest.mockRejectedValue(new Error('Network Error'));
    const { wrapper, craft } = await mountSave({ fr: { 1: 'x' } });

    await wrapper.find('button.submit').trigger('click');
    await flushPromises();

    expect(craft.cp.displayError).toHaveBeenCalledWith('Translations not saved');
    expect(store.state.modifiedMessages).toEqual({ fr: { 1: 'x' } });
    expect(wrapper.find('button.submit').element.disabled).toBe(false);
  });

  it('does not replace a translation someone else changed meanwhile: theirs is kept, or replaced by the user\'s', async () => {
    setSourceMessages([sourceMessage(1, 'Hello', { fr: 'Bonjour' }), sourceMessage(2, 'Bye', { fr: '' })]);
    sendActionRequest.mockResolvedValue({ data: { success: true, conflicts: [{ id: 1, language: 'fr', translation: 'Salut' }], deleted: [] } });
    const { wrapper, craft, garnish, emitter } = await mountSave({ fr: { 1: 'Allô', 2: 'Au revoir' } });
    const saved = vi.fn();
    emitter.on('translations-saved', saved);

    await wrapper.find('button.submit').trigger('click');
    await flushPromises();

    // The values the changes were made from
    expect(sendActionRequest).toHaveBeenLastCalledWith('POST', 'translations-admin/messages/save', {
      data: { translations: { fr: { 1: 'Allô', 2: 'Au revoir' } }, originals: { fr: { 1: 'Bonjour', 2: '' } } },
    });
    // Only the other one is saved
    expect(saved).toHaveBeenCalledWith({ messages: { fr: { 2: 'Au revoir' } }, loadCount: 0 });
    expect(craft.cp.displaySuccess).toHaveBeenCalledWith('Translations saved');
    expect(document.querySelector('.conflict-theirs').textContent).toBe('Salut');
    expect(document.querySelector('.conflict-yours').textContent).toBe('Allô');
    expect(document.querySelector('.conflicts-modal').style.display).toBe('');

    // Ctrl+S doesn't save under the modal
    garnish.uiLayerManager.press({ keyCode: 83, ctrl: true });
    expect(sendActionRequest).toHaveBeenCalledTimes(1);

    // Saved again, replacing theirs
    sendActionRequest.mockResolvedValue({ data: { success: true, conflicts: [], deleted: [] } });
    await store.dispatch('updateModifiedMessages', { fr: { 1: 'Allô' } });
    document.querySelector('.overwrite-btn').click();
    await flushPromises();
    expect(sendActionRequest).toHaveBeenLastCalledWith('POST', 'translations-admin/messages/save', {
      data: { translations: { fr: { 1: 'Allô' } }, originals: { fr: { 1: 'Bonjour' } }, overwrite: true },
    });
    expect(document.querySelector('.conflicts-modal').style.display).toBe('none');
    expect(document.querySelector('.conflict-theirs')).toBeNull();
  });

  it('shows the translation "Save mine" saves: the one changed again during the save', async () => {
    setSourceMessages([sourceMessage(1, 'Hello', { fr: 'Bonjour' })]);
    let answer;
    sendActionRequest.mockReturnValueOnce(new Promise((resolve) => {
      answer = resolve;
    }));
    const { wrapper } = await mountSave({ fr: { 1: 'Allô' } });

    await wrapper.find('button.submit').trigger('click');
    await store.dispatch('updateModifiedMessages', { fr: { 1: 'Allô toi' } });
    answer({ data: { success: true, conflicts: [{ id: 1, language: 'fr', translation: 'Salut' }], deleted: [] } });
    await flushPromises();

    expect(document.querySelector('.conflict-yours').textContent).toBe('Allô toi');
  });

  it('keeps their translation, without the change', async () => {
    setSourceMessages([sourceMessage(1, 'Hello', { fr: 'Bonjour' })]);
    store.state.sourceMessages[0].languages.fr = 'Allô';
    sendActionRequest.mockResolvedValue({ data: { success: true, conflicts: [{ id: 1, language: 'fr', translation: 'Salut' }], deleted: [] } });
    const { wrapper, craft } = await mountSave({ fr: { 1: 'Allô' } });

    await wrapper.find('button.submit').trigger('click');
    await flushPromises();
    expect(craft.cp.displaySuccess).not.toHaveBeenCalled();

    document.querySelector('.keep-theirs-btn').click();
    await flushPromises();
    expect(store.state.sourceMessages[0].languages.fr).toBe('Salut');
    expect(store.state.originalSourceMessages[0].languages.fr).toBe('Salut');
    expect(store.state.modifiedMessages).toEqual({});
    expect(document.querySelector('.conflicts-modal').style.display).toBe('none');
  });

  it('keeps the changes when the dialog is closed (e.g. with Esc)', async () => {
    setSourceMessages([sourceMessage(1, 'Hello', { fr: 'Bonjour' })]);
    sendActionRequest.mockResolvedValue({ data: { success: true, conflicts: [{ id: 1, language: 'fr', translation: 'Salut' }], deleted: [] } });
    const { wrapper, garnish } = await mountSave({ fr: { 1: 'Allô' } });

    await wrapper.find('button.submit').trigger('click');
    await flushPromises();
    garnish.Modal.mock.instances[0].hide();
    await flushPromises();

    expect(store.state.modifiedMessages).toEqual({ fr: { 1: 'Allô' } });
    expect(document.querySelector('.conflict-theirs')).toBeNull();
    // The page's layer again: Ctrl+S saves
    garnish.uiLayerManager.press({ keyCode: 83, ctrl: true });
    expect(sendActionRequest).toHaveBeenCalledTimes(2);
  });

  it('tells which changes were not saved because someone else deleted their messages', async () => {
    setSourceMessages([sourceMessage(1, 'Hello', { fr: 'Bonjour' }), sourceMessage(2, 'Bye', { fr: '' })]);
    sendActionRequest.mockResolvedValue({ data: { success: true, conflicts: [], deleted: [2] } });
    const { wrapper, craft, emitter } = await mountSave({ fr: { 1: 'Allô', 2: 'Au revoir' } });
    const saved = vi.fn();
    emitter.on('translations-saved', saved);

    await wrapper.find('button.submit').trigger('click');
    await flushPromises();

    expect(saved).toHaveBeenCalledWith({ messages: { fr: { 1: 'Allô' } }, loadCount: 0 });
    expect(craft.cp.displayError).toHaveBeenCalledWith(expect.stringContaining('deleted by someone else'));
    expect(store.state.sourceMessages.map(sourceMessage => sourceMessage.id)).toEqual([1]);
    expect(store.state.modifiedMessages).toEqual({ fr: { 1: 'Allô' } });
  });
});
