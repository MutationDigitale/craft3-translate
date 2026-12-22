import { describe, expect, it, vi } from 'vitest';
import { flushPromises } from '@vue/test-utils';
import { showError, showNotice, showSuccess, t } from '@craftcms/cp';
import TranslationsFooter from '../../assets/components/TranslationsFooter.vue';
import { store } from '../../assets/store/TranslationsStore';
import { items, mountComponent, sendActionRequest, setSourceMessages, sourceMessage } from './helpers';

const permissions = { addPermission: true, deletePermission: true };
// The buttons of the footer and of Craft's selection bar
const button = (wrapper, label) => wrapper.findAll('craft-button, button').find(b => b.text().includes(label));

describe('the footer', () => {
  it('offers to paste with the permission to add messages only', async () => {
    store.commit('setCategory', 'site');
    setSourceMessages([sourceMessage(1, 'Hello', { fr: 'Bonjour' })]);
    store.commit('setCheckedSourceMessages', [1]);
    const { wrapper } = mountComponent(TranslationsFooter, { addPermission: true });
    expect(wrapper.findAll('.bulk-action').map(b => b.text())).toEqual(['Copy translations']);

    await button(wrapper, 'Copy translations').trigger('click');
    store.commit('setCheckedSourceMessages', []);
    await flushPromises();
    expect(wrapper.find('.paste-btn').exists(), 'In the category they come from').toBe(false);
    store.commit('setCategory', 'other');
    await flushPromises();
    expect(wrapper.find('.paste-btn').exists()).toBe(true);
    await wrapper.setProps({ addPermission: false });
    expect(wrapper.find('.paste-btn').exists()).toBe(false);
  });

  it('doesn\'t translate with AI the selected messages with unsaved changes', async () => {
    store.commit('setCategory', 'site');
    store.commit('setLanguages', [{ id: 'en', displayName: 'English' }, { id: 'fr', displayName: 'French' }]);
    setSourceMessages(items(3));
    store.commit('setCheckedSourceMessages', [1, 3]);
    store.commit('setModifiedMessages', { fr: { 3: 'Unsaved' } });
    const { wrapper } = mountComponent(TranslationsFooter, { ...permissions, aiPermission: true });

    await wrapper.findAll('.bulk-action').find(b => b.text() === 'Translate with AI…').trigger('click');
    expect(showError).toHaveBeenCalledWith('Save the changes of the selected messages before translating them with AI.');
    expect(wrapper.findComponent({ name: 'AiTranslateModal' }).props('open')).toBe(false);
  });

  it('asks to confirm how many messages are deleted, and deletes them', async () => {
    setSourceMessages(items(3));
    store.commit('setCheckedSourceMessages', [1, 3]);
    sendActionRequest.mockResolvedValue({ data: { success: true, deleted: [1, 3], error: null } });
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(true);
    const { wrapper } = mountComponent(TranslationsFooter, permissions);

    await button(wrapper, 'Delete').trigger('click');
    await flushPromises();

    expect(t).toHaveBeenCalledWith(expect.stringContaining('Are you sure you want to delete'), { count: 2 }, 'translations-admin');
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
    expect(store.state.isDeleting).toBe(false);
  });

  it('doesn\'t delete the messages when it isn\'t confirmed', async () => {
    setSourceMessages(items(3));
    store.commit('setCheckedSourceMessages', [1, 3]);
    vi.spyOn(window, 'confirm').mockReturnValue(false);
    const { wrapper } = mountComponent(TranslationsFooter, permissions);

    await button(wrapper, 'Delete').trigger('click');
    await flushPromises();

    expect(sendActionRequest).not.toHaveBeenCalled();
    expect(store.state.checkedSourceMessages).toEqual([1, 3]);
  });

  it('removes the messages that were deleted, and says why the others weren\'t', async () => {
    setSourceMessages(items(3));
    store.commit('setCheckedSourceMessages', [1, 3]);
    sendActionRequest.mockResolvedValue({ data: { success: false, deleted: [1], error: 'A message wasn’t deleted' } });
    vi.spyOn(window, 'confirm').mockReturnValue(true);
    const { wrapper } = mountComponent(TranslationsFooter, permissions);

    await button(wrapper, 'Delete').trigger('click');
    await flushPromises();

    expect(showError).toHaveBeenCalledWith('A message wasn’t deleted');
    // Also the one deleted
    expect(t).toHaveBeenCalledWith('{count, plural, =1{Translation deleted} other{# translations deleted}}', { count: 1 }, 'translations-admin');
    expect(store.state.sourceMessages.map(s => s.id)).toEqual([2, 3]);
    expect(store.state.checkedSourceMessages).toEqual([3]);
  });

  it('copies the saved translations, not the unsaved changes, and lists the pasted messages', async () => {
    store.commit('setCategory', 'site');
    setSourceMessages([sourceMessage(1, 'Hello', { fr: 'Bonjour' }), sourceMessage(2, 'Bye')]);
    store.state.sourceMessages[0].languages.fr = 'Unsaved change';
    store.commit('setCheckedSourceMessages', [1]);
    sendActionRequest.mockResolvedValue({ data: { success: true, sourceMessages: [sourceMessage(5, 'Hello', { fr: 'Bonjour' })], skippedLanguages: [] } });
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
    expect(store.state.sourceMessages.map(s => s.id)).toEqual([1, 2, 5]);
    expect(store.state.isAdding).toBe(false);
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
    sendActionRequest.mockResolvedValue({ data: { success: true, sourceMessages: [sourceMessage(5, 'Item 001')], skippedLanguages: [] } });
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

  it('tells which languages weren\'t pasted, without the permission to save them', async () => {
    store.commit('setCategory', 'site');
    store.commit('setLanguages', [{ id: 'en', displayName: 'English' }, { id: 'fr', displayName: 'French' }]);
    setSourceMessages(items(1));
    store.commit('setCheckedSourceMessages', [1]);
    sendActionRequest.mockResolvedValue({ data: { success: true, sourceMessages: [sourceMessage(5, 'Item 001')], skippedLanguages: ['fr', 'de'] } });
    const { wrapper } = mountComponent(TranslationsFooter, permissions);

    await button(wrapper, 'Copy translations').trigger('click');
    store.commit('setCheckedSourceMessages', []);
    store.commit('setCategory', 'other');
    await flushPromises();
    await button(wrapper, 'Paste translations').trigger('click');
    await flushPromises();

    expect(showSuccess).toHaveBeenCalledWith('Translations pasted');
    expect(showNotice).toHaveBeenCalledWith('The translations in French, de weren’t pasted: you aren’t allowed to save them.');
  });

  it('shows why the server refused to paste', async () => {
    store.commit('setCategory', 'site');
    setSourceMessages(items(1));
    store.commit('setCheckedSourceMessages', [1]);
    sendActionRequest.mockRejectedValue({ response: { status: 403, data: { message: 'This action is unauthorized.' } } });
    const { wrapper } = mountComponent(TranslationsFooter, permissions);

    await button(wrapper, 'Copy translations').trigger('click');
    store.commit('setCheckedSourceMessages', []);
    store.commit('setCategory', 'other');
    await flushPromises();
    await button(wrapper, 'Paste translations').trigger('click');
    await flushPromises();

    expect(showError).toHaveBeenCalledWith('Translations not pasted. This action is unauthorized.');
  });

  it('paginates the messages with Craft\'s pagination, with the count and the number per page', async () => {
    setSourceMessages(items(130));
    const { wrapper } = mountComponent(TranslationsFooter, permissions);

    expect(wrapper.find('.pagination-controls__count').text()).toBe('1 – 50 of 130 translations');
    expect(wrapper.find('.pagination-controls__page').text()).toBe('Page 1 of 3');

    await wrapper.find('.pagination-controls__next').trigger('click');
    expect(store.state.page).toBe(2);

    // Fewer messages: back to the new last page
    store.commit('setPage', 3);
    store.commit('setFilteredSourceMessages', store.state.sourceMessages.slice(0, 60));
    await flushPromises();
    expect(store.state.page).toBe(2);
    expect(wrapper.find('.pagination-controls__count').text()).toBe('51 – 60 of 60 translations');

    // More per page, remembered
    await wrapper.find('.pagination-controls__size').setValue('100');
    expect(store.state.perPage).toBe(100);
    expect(store.state.page).toBe(1);
    expect(JSON.parse(localStorage.getItem('admin-translations-per-page'))).toBe(100);
  });

  it('shows the selection bar with its actions instead of the count, and clears the selection', async () => {
    setSourceMessages(items(45));
    store.commit('setCheckedSourceMessages', [1, 2]);
    const { wrapper } = mountComponent(TranslationsFooter, permissions);

    expect(wrapper.find('.bulk-actions-bar__count').text()).toBe('2 selected');
    expect(wrapper.findAll('.bulk-action').map(b => b.text())).toEqual(['Copy translations', 'Delete']);
    expect(wrapper.find('.pagination-controls__count').exists()).toBe(false);

    await wrapper.find('.bulk-actions-bar__clear').trigger('click');
    expect(store.state.checkedSourceMessages).toEqual([]);
  });

  it('queues the translation of the selection with AI, from the languages chosen in its dialog', async () => {
    store.commit('setCategory', 'site');
    setSourceMessages(items(3));
    // Sorted by ID: the primary site's language isn't always the first one
    store.commit('setLanguages', [{ id: 'de', displayName: 'German' }, { id: 'en', displayName: 'English', primary: true }, { id: 'fr', displayName: 'French' }]);
    store.commit('setCheckedSourceMessages', [1, 3]);
    sendActionRequest.mockResolvedValue({ data: { success: true, message: 'Queued' } });
    const { wrapper } = mountComponent(TranslationsFooter, { ...permissions, aiPermission: true });

    await wrapper.findAll('.bulk-action').find(b => b.text() === 'Translate with AI…').trigger('click');
    // From the messages themselves by default, to the languages other than the primary site's
    expect(wrapper.find('select.ai-source-select').element.value).toBe('');
    expect(wrapper.findAll('input.ai-target-checkbox').map(input => [input.element.value, input.element.checked])).toEqual([['de', true], ['en', false], ['fr', true]]);
    await wrapper.find('input.ai-target-checkbox[value=de]').setValue(false);

    await wrapper.find('input.ai-overwrite-checkbox').setValue(true);
    await wrapper.find('form.ai-modal').trigger('submit');
    await flushPromises();

    expect(sendActionRequest).toHaveBeenCalledWith('POST', 'translations-admin/messages/translate-with-ai', {
      data: { category: 'site', sourceMessageId: [1, 3], sourceLanguage: '', targetLanguages: ['fr'], overwrite: true },
    });
    expect(showNotice).toHaveBeenCalledWith('Queued');
    expect(wrapper.find('.ai-modal').exists()).toBe(false);

    // Only the empty translations are filled the next time, whatever was chosen for these messages
    await wrapper.findAll('.bulk-action').find(b => b.text() === 'Translate with AI…').trigger('click');
    expect(wrapper.find('input.ai-overwrite-checkbox').element.checked).toBe(false);
    // E.g. with Escape
    await wrapper.findComponent({ name: 'Modal' }).vm.$emit('close');
    expect(wrapper.find('.ai-modal').exists()).toBe(false);
  });

  it('keeps the AI dialog open and tells why when nothing can be translated', async () => {
    store.commit('setCategory', 'site');
    store.commit('setLanguages', [{ id: 'en', displayName: 'English' }, { id: 'fr', displayName: 'French' }]);
    setSourceMessages(items(2));
    store.commit('setCheckedSourceMessages', [1, 2]);
    sendActionRequest.mockResolvedValue({ data: { success: false, error: 'Nothing to translate' } });
    const { wrapper } = mountComponent(TranslationsFooter, { ...permissions, aiPermission: true });

    await wrapper.findAll('.bulk-action').find(b => b.text() === 'Translate with AI…').trigger('click');
    await wrapper.find('form.ai-modal').trigger('submit');
    await flushPromises();

    expect(showError).toHaveBeenCalledWith('Nothing to translate');
    expect(wrapper.find('.ai-modal').exists()).toBe(true);
    await wrapper.find('.ai-cancel').trigger('click');
    expect(wrapper.find('.ai-modal').exists()).toBe(false);
  });

  it('only offers to translate with AI with the permission and an AI provider', () => {
    setSourceMessages(items(1));
    store.commit('setCheckedSourceMessages', [1]);
    const { wrapper } = mountComponent(TranslationsFooter, permissions);

    expect(wrapper.findAll('.bulk-action').map(b => b.text())).not.toContain('Translate with AI…');
  });
});

describe('the translations with AI being watched', () => {
  it('loads the translations again when the job isn\'t tracked (e.g. the sync queue)', async () => {
    store.commit('setCategory', 'site');
    store.commit('setLanguages', [{ id: 'en', displayName: 'English' }, { id: 'fr', displayName: 'French' }]);
    setSourceMessages(items(2));
    store.commit('setCheckedSourceMessages', [1]);
    sendActionRequest.mockResolvedValue({ data: { success: true, message: 'Queued', jobId: null } });
    const { wrapper } = mountComponent(TranslationsFooter, { ...permissions, aiPermission: true });
    const refreshRequest = store.state.refreshRequest;

    await wrapper.findAll('.bulk-action').find(b => b.text() === 'Translate with AI…').trigger('click');
    await wrapper.find('form.ai-modal').trigger('submit');
    await flushPromises();

    expect(store.state.refreshRequest).toBe(refreshRequest + 1);
    expect(wrapper.find('.ai-jobs-status').exists()).toBe(false);
  });

  it('keeps a job queued from a page left before the answer, under its category, for the next pages', async () => {
    sessionStorage.clear();
    store.commit('setCategory', 'site');
    store.commit('setLanguages', [{ id: 'en', displayName: 'English' }, { id: 'fr', displayName: 'French' }]);
    setSourceMessages(items(2));
    store.commit('setCheckedSourceMessages', [1]);
    let answer;
    sendActionRequest.mockReturnValueOnce(new Promise((resolve) => { answer = resolve; }));
    const { wrapper } = mountComponent(TranslationsFooter, { ...permissions, aiPermission: true });
    await wrapper.findAll('.bulk-action').find(b => b.text() === 'Translate with AI…').trigger('click');
    await wrapper.find('form.ai-modal').trigger('submit');

    // Another page shown before the server answers
    wrapper.unmount();
    answer({ data: { success: true, message: 'Queued', jobId: 'job-site' } });
    await flushPromises();

    expect(JSON.parse(sessionStorage.getItem('translations-admin:ai-jobs'))).toEqual([expect.objectContaining({ uid: 'job-site', category: 'site' })]);
    // Watched by the next page
    store.commit('setCategory', 'emails');
    sendActionRequest.mockResolvedValue({ data: { jobs: {} } });
    const { wrapper: emailsFooter } = mountComponent(TranslationsFooter, { ...permissions, aiPermission: true });
    expect(emailsFooter.find('.ai-jobs-status').exists()).toBe(true);
    emailsFooter.unmount();
    sessionStorage.clear();
  });

  it('keeps watching the jobs after a network error, but not the ones the user can\'t check anymore', async () => {
    vi.useFakeTimers();
    try {
      sessionStorage.setItem('translations-admin:ai-jobs', JSON.stringify([{ uid: 'job-3', category: 'site', queuedAt: Date.now() }]));
      store.commit('setCategory', 'site');
      sendActionRequest.mockRejectedValue(new Error('Network Error'));
      const { wrapper } = mountComponent(TranslationsFooter, { ...permissions, aiPermission: true });

      await vi.advanceTimersByTimeAsync(3000);
      expect(sendActionRequest).toHaveBeenCalledTimes(1);
      expect(wrapper.find('.ai-jobs-status').exists()).toBe(true);

      sendActionRequest.mockRejectedValue({ response: { status: 403, data: { message: 'This action is unauthorized.' } } });
      await vi.advanceTimersByTimeAsync(3000);
      expect(sendActionRequest).toHaveBeenCalledTimes(2);
      await vi.advanceTimersByTimeAsync(9000);

      expect(sendActionRequest).toHaveBeenCalledTimes(2);
      expect(wrapper.find('.ai-jobs-status').exists()).toBe(false);
      expect(sessionStorage.getItem('translations-admin:ai-jobs')).toBeNull();
    } finally {
      vi.useRealTimers();
    }
  });

  it('shows their progress, then loads the translations again once done', async () => {
    vi.useFakeTimers();
    try {
      store.commit('setCategory', 'site');
      store.commit('setLanguages', [{ id: 'en', displayName: 'English' }, { id: 'fr', displayName: 'French' }]);
      setSourceMessages(items(2));
      store.commit('setCheckedSourceMessages', [1]);
      sendActionRequest.mockResolvedValue({ data: { success: true, message: 'Queued', jobId: 'job-1' } });
      const { wrapper } = mountComponent(TranslationsFooter, { ...permissions, aiPermission: true });

      await wrapper.findAll('.bulk-action').find(b => b.text() === 'Translate with AI…').trigger('click');
      await wrapper.find('form.ai-modal').trigger('submit');
      await flushPromises();
      expect(wrapper.find('.ai-jobs-status').text()).toBe('The translation with AI is queued.');
      // Kept for the session: still watched after a reload
      expect(JSON.parse(sessionStorage.getItem('translations-admin:ai-jobs'))).toEqual([expect.objectContaining({ uid: 'job-1', category: 'site' })]);

      sendActionRequest.mockResolvedValue({ data: { jobs: { 'job-1': { status: 'running', progress: 50, label: '1 of 2 translations', error: null } } } });
      await vi.advanceTimersByTimeAsync(3000);
      expect(sendActionRequest).toHaveBeenLastCalledWith('GET', 'translations-admin/messages/ai-jobs', expect.objectContaining({ params: { uids: 'job-1' } }));
      expect(wrapper.find('.ai-jobs-status').text()).toBe('Translating with AI: 1 of 2 translations');
      // Announced without the progress, which changes at each check
      expect(wrapper.find('.ai-jobs [role=status]').text()).toBe('Translating with AI…');
      expect(wrapper.find('.ai-jobs-status').attributes('role')).toBeUndefined();

      // Not checked while the tab is hidden, and checked as soon as it's shown again
      const calls = sendActionRequest.mock.calls.length;
      Object.defineProperty(document, 'hidden', { configurable: true, get: () => true });
      await vi.advanceTimersByTimeAsync(9000);
      expect(sendActionRequest.mock.calls.length).toBe(calls);
      Object.defineProperty(document, 'hidden', { configurable: true, get: () => false });
      document.dispatchEvent(new Event('visibilitychange'));
      await flushPromises();
      expect(sendActionRequest.mock.calls.length).toBe(calls + 1);

      const refreshRequest = store.state.refreshRequest;
      sendActionRequest.mockResolvedValue({ data: { jobs: { 'job-1': { status: 'done', progress: 100, label: null, error: null } } } });
      await vi.advanceTimersByTimeAsync(3000);
      expect(showSuccess).toHaveBeenCalledWith('The translation with AI is done.');
      expect(store.state.refreshRequest).toBe(refreshRequest + 1);
      expect(wrapper.find('.ai-jobs-status').exists()).toBe(false);
      expect(sessionStorage.getItem('translations-admin:ai-jobs')).toBeNull();
    } finally {
      vi.useRealTimers();
    }
  });

  it('says when a job waits for the queue, and shows why it failed', async () => {
    vi.useFakeTimers();
    try {
      sessionStorage.setItem('translations-admin:ai-jobs', JSON.stringify([{ uid: 'job-2', category: 'emails', queuedAt: Date.now() }]));
      store.commit('setCategory', 'site');
      sendActionRequest.mockResolvedValue({ data: { jobs: { 'job-2': { status: 'pending', progress: 0, label: null, error: null } } } });
      const { wrapper } = mountComponent(TranslationsFooter, { ...permissions, aiPermission: true });

      await vi.advanceTimersByTimeAsync(33000);
      expect(wrapper.find('.ai-jobs-status').text()).toContain('The translation with AI is waiting for the queue to run.');
      expect(wrapper.find('.ai-jobs-status a').attributes('href')).toBe('/admin/utilities/queue-manager');

      const refreshRequest = store.state.refreshRequest;
      sendActionRequest.mockResolvedValue({ data: { jobs: { 'job-2': { status: 'failed', progress: 0, label: null, error: 'Timeout' } } } });
      await vi.advanceTimersByTimeAsync(3000);
      expect(showError).toHaveBeenCalledWith('The translation with AI failed: Timeout');
      // Another category: its list isn't loaded again
      expect(store.state.refreshRequest).toBe(refreshRequest);
    } finally {
      vi.useRealTimers();
    }
  });
});
