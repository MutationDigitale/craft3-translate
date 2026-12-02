import { describe, expect, it, vi } from 'vitest';
import { flushPromises } from '@vue/test-utils';
import { showError, showNotice, showSuccess, useShortcut } from '@craftcms/cp';
import SaveTranslations from '../../assets/components/SaveTranslations.vue';
import { store, takeKeptChanges } from '../../assets/store/TranslationsStore';
import { mountComponent, sendActionRequest } from './helpers';

// Ctrl+S on the page
function pressSave (options = {}) {
  const event = new KeyboardEvent('keydown', { key: 's', ctrlKey: true, bubbles: true, cancelable: true, ...options });
  document.body.dispatchEvent(event);
  return event;
}

async function mountSave (modifiedMessages) {
  const mounted = mountComponent(SaveTranslations);
  await store.dispatch('updateModifiedMessages', modifiedMessages);
  await flushPromises();

  return mounted;
}

describe('the save button', () => {
  it('sends the translations as JSON, which keeps their line breaks', async () => {
    sendActionRequest.mockResolvedValue({ data: { success: true, deletedIds: [] } });
    const { wrapper, emitter } = await mountSave({ fr: { 1: 'Ligne 1\nLigne 2' } });
    const saved = vi.fn();
    emitter.on('translations-saved', saved);

    await wrapper.find('.save-button').trigger('click');
    await flushPromises();

    expect(sendActionRequest).toHaveBeenCalledWith(
      'POST',
      'translations-admin/messages/save',
      { data: { translations: { fr: { 1: 'Ligne 1\nLigne 2' } } } }
    );
    expect(saved).toHaveBeenCalledWith({ messages: { fr: { 1: 'Ligne 1\nLigne 2' } }, loadCount: 0 });
    // The success style of the notifications of Craft
    expect(showSuccess).toHaveBeenCalledWith('Translations saved');
  });

  it('saves with the Ctrl+S shortcut, but not with Shift', async () => {
    sendActionRequest.mockReturnValue(new Promise(() => {}));
    await mountSave({ fr: { 1: 'x' } });

    expect(pressSave({ shiftKey: true }).defaultPrevented).toBe(false);
    expect(sendActionRequest).not.toHaveBeenCalled();

    // The "Save page as" dialog of the browser isn't opened
    expect(pressSave().defaultPrevented).toBe(true);
    expect(sendActionRequest).toHaveBeenCalledTimes(1);

    // Cmd+S on a Mac, not again while saving
    pressSave({ ctrlKey: false, metaKey: true });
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

  it('marks the translations as being saved during the request: changing category doesn\'t lose them', async () => {
    let respond;
    sendActionRequest.mockReturnValue(new Promise(resolve => { respond = resolve; }));
    const { wrapper } = await mountSave({ fr: { 1: 'x' } });

    expect(store.getters.hasUnsavedChanges).toBe(true);
    await wrapper.find('.save-button').trigger('click');
    expect(store.getters.hasUnsavedChanges).toBe(false);
    expect(store.getters.isModified, 'Still modified until the response').toBe(true);

    // Changed again during the request
    await store.dispatch('updateModifiedMessages', { fr: { 1: 'y' } });
    expect(store.getters.hasUnsavedChanges).toBe(true);

    respond({ data: { success: true } });
    await flushPromises();
    expect(store.state.savingMessages).toEqual({});
  });

  it('does not save without changes, and removes the shortcut when it is unmounted', async () => {
    const { wrapper } = await mountSave({});

    pressSave();
    expect(sendActionRequest).not.toHaveBeenCalled();

    await store.dispatch('updateModifiedMessages', { fr: { 1: 'x' } });
    wrapper.unmount();
    expect(pressSave().defaultPrevented).toBe(false);
    expect(sendActionRequest).not.toHaveBeenCalled();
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
    respond({ data: { success: true } });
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

  it('keeps the changes for their category when the save is refused after changing category', async () => {
    let respond;
    sendActionRequest.mockReturnValue(new Promise((resolve) => {
      respond = resolve;
    }));
    store.commit('setCategory', 'site');
    const { wrapper } = await mountSave({ fr: { 1: 'Bonjour {name' } });
    await wrapper.find('.save-button').trigger('click');

    // Another category: its changes are cleared
    store.commit('setCategory', 'emails');
    await store.dispatch('updateModifiedMessages', {});
    respond({ data: { success: false, error: 'Translations not saved' } });
    await flushPromises();

    expect(showNotice).toHaveBeenCalledWith(expect.stringContaining('“site”'));
    expect(takeKeptChanges('site')).toEqual({ fr: { 1: 'Bonjour {name' } });
    expect(takeKeptChanges('emails')).toBeNull();
  });

  it('doesn\'t keep the changes still in the list when the save is refused', async () => {
    sendActionRequest.mockResolvedValue({ data: { success: false, error: 'Translations not saved' } });
    store.commit('setCategory', 'site');
    const { wrapper } = await mountSave({ fr: { 1: 'x' } });

    await wrapper.find('.save-button').trigger('click');
    await flushPromises();

    expect(takeKeptChanges('site')).toBeNull();
    expect(showNotice).not.toHaveBeenCalled();
  });
});
