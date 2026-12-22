import { describe, expect, it, vi } from 'vitest';
import { flushPromises } from '@vue/test-utils';
import TranslationsList from '../../assets/components/TranslationsList.vue';
import { clone } from '../../assets/helpers';
import { store } from '../../assets/store/TranslationsStore';
import { items, languages, mountComponent, sendActionRequest, sourceMessage } from './helpers';

async function mountList (sourceMessages, { savePermission = true, loadedLanguages = languages } = {}) {
  sendActionRequest.mockResolvedValue({ data: { languages: structuredClone(loadedLanguages), sourceMessages } });
  const mounted = mountComponent(TranslationsList, { currentCategory: 'site', savePermission });
  await flushPromises();

  return mounted;
}

// The textarea of a message's translation in the displayed page
function textarea (wrapper, key, languageId) {
  const row = wrapper.findAll('tbody tr').find(tr => tr.find('pre').text() === key);
  return row.find(`td:nth-child(${languageId === 'en' ? 3 : 4}) textarea`);
}

// Like a paste with the mouse or a correction of the spell checker: only an input event, no keyup nor change until the focus leaves
async function input (textarea, value) {
  textarea.element.value = value;
  await textarea.trigger('input');
}

const displayedKeys = wrapper => wrapper.findAll('tbody pre').map(pre => pre.text());
const checkedIds = () => [...store.state.checkedSourceMessages].sort((a, b) => a - b);

// The accessible name of an element named by aria-labelledby
const labelledBy = (wrapper, element) => element.attributes('aria-labelledby').split(' ')
  .map(id => wrapper.find(`#${id}`).text().replace(/\s+/g, ' ').trim()).join(' ');

describe('the translations list', () => {
  it('gives an accessible name to the fields and checkboxes', async () => {
    const { wrapper } = await mountList([sourceMessage(1, 'Hello')]);

    expect(labelledBy(wrapper, textarea(wrapper, 'Hello', 'fr'))).toBe('French – français Hello');
    expect(labelledBy(wrapper, wrapper.find('tbody input[type=checkbox]'))).toBe('Select Hello');
    expect(wrapper.find('th.checkbox-cell').attributes('aria-label')).toBe('Select all');
  });

  it('filters the messages empty in one language, even when its column is hidden', async () => {
    const { wrapper } = await mountList([
      sourceMessage(1, 'Both', { en: 'Both', fr: 'Les deux' }),
      sourceMessage(2, 'No French', { en: 'No French' }),
      sourceMessage(3, 'No English', { fr: 'Pas anglais' }),
      sourceMessage(4, 'Blank French', { en: 'Blank', fr: '  ' }),
      // A translation for the server, which only trims the ASCII spaces
      sourceMessage(5, 'Non-breaking space', { en: 'Space', fr: '\u00a0' }),
    ]);

    store.commit('setEmptyMessages', 'fr');
    await flushPromises();
    expect(displayedKeys(wrapper)).toEqual(['Blank French', 'No French']);

    store.commit('setEmptyMessages', 'en');
    await flushPromises();
    expect(displayedKeys(wrapper)).toEqual(['No English']);

    store.commit('setEmptyMessages', true);
    await flushPromises();
    expect(displayedKeys(wrapper)).toEqual(['Blank French', 'No English', 'No French']);

    // The French column hidden
    store.commit('setEmptyMessages', 'fr');
    await store.dispatch('updateLanguages', store.state.languages.map(language => ({ ...language, checked: language.id !== 'fr' })));
    await flushPromises();
    expect(displayedKeys(wrapper)).toEqual(['Blank French', 'No French']);
    // "Any displayed language": not the hidden ones
    store.commit('setEmptyMessages', true);
    await flushPromises();
    expect(displayedKeys(wrapper)).toEqual(['No English']);
  });

  it('handles the empty translations, which are null in the response of the server', async () => {
    const { wrapper } = await mountList([sourceMessage(1, 'Untranslated', { en: null, fr: null }), sourceMessage(2, 'Translated', { en: 'x', fr: 'x' })]);
    const field = textarea(wrapper, 'Untranslated', 'fr');
    expect(field.element.value).toBe('');

    await input(field, 'Traduit');
    expect(store.state.modifiedMessages).toEqual({ fr: { 1: 'Traduit' } });
    await input(field, '');
    expect(store.state.modifiedMessages).toEqual({});

    store.commit('setEmptyMessages', 'fr');
    await flushPromises();
    expect(displayedKeys(wrapper)).toEqual(['Untranslated']);
  });

  it('announces the sorted column', async () => {
    const { wrapper } = await mountList(items(2));
    const keyHeader = wrapper.findAll('th.orderable')[0];

    expect(keyHeader.attributes('aria-sort')).toBe('ascending');
    await keyHeader.find('button').trigger('click');
    expect(keyHeader.attributes('aria-sort')).toBe('descending');
  });

  it('loads the messages of the category', async () => {
    const { wrapper } = await mountList(items(3, i => ({ fr: `Élément ${i}` })));

    expect(sendActionRequest).toHaveBeenCalledWith('GET', 'translations-admin/messages/get-translations', { params: { category: 'site' } });
    expect(displayedKeys(wrapper)).toEqual(['Item 001', 'Item 002', 'Item 003']);
    expect(textarea(wrapper, 'Item 002', 'fr').element.value).toBe('Élément 2');
  });

  it('only shows the messages of the last category chosen, whatever the order of the responses', async () => {
    const { wrapper } = await mountList(items(1));
    // The loads of two quick category changes, answered when the test resolves them
    const responses = {};
    sendActionRequest.mockImplementation((method, action, { params }) => new Promise(resolve => {
      responses[params.category] = sourceMessages => resolve({ data: { languages: structuredClone(languages), sourceMessages } });
    }));
    store.commit('setCategory', 'other');
    await flushPromises();
    store.commit('setCategory', 'emails');
    await flushPromises();

    // The previous category answers first: ignored, still loading
    responses.other([sourceMessage(10, 'Other message')]);
    await flushPromises();
    expect(displayedKeys(wrapper)).toEqual([]);
    expect(store.state.isLoading).toBe(true);

    responses.emails([sourceMessage(20, 'Email message')]);
    await flushPromises();
    expect(displayedKeys(wrapper)).toEqual(['Email message']);
    expect(store.state.isLoading).toBe(false);

    // Also when it answers last
    store.commit('setCategory', 'other');
    await flushPromises();
    store.commit('setCategory', 'emails');
    await flushPromises();
    responses.emails([sourceMessage(20, 'Email message')]);
    await flushPromises();
    responses.other([sourceMessage(10, 'Other message')]);
    await flushPromises();
    expect(displayedKeys(wrapper)).toEqual(['Email message']);
    expect(store.state.isLoading).toBe(false);
  });

  it('detects the changes made without typing (e.g. pasted with the mouse or corrected by the spell checker)', async () => {
    const { wrapper } = await mountList(items(2));

    await input(textarea(wrapper, 'Item 001', 'fr'), 'Collé');

    expect(store.state.modifiedMessages).toEqual({ fr: { 1: 'Collé' } });
    expect(textarea(wrapper, 'Item 001', 'fr').element.closest('td').classList).toContain('modified');

    await input(textarea(wrapper, 'Item 001', 'fr'), '');
    expect(store.state.modifiedMessages, 'Back to the saved value').toEqual({});
  });

  it('compares the line breaks saved as \\r\\n with the ones of the textareas', async () => {
    const { wrapper } = await mountList([sourceMessage(1, 'Multi-line', { fr: 'Ligne 1\r\nLigne 2' })]);

    // The browser gives the value of a textarea with \n
    await textarea(wrapper, 'Multi-line', 'fr').setValue('Ligne 1\nLigne 2');
    expect(store.state.modifiedMessages).toEqual({});

    await textarea(wrapper, 'Multi-line', 'fr').setValue('Ligne 1\nLigne 2 modifiée');
    expect(store.state.modifiedMessages).toEqual({ fr: { 1: 'Ligne 1\nLigne 2 modifiée' } });
  });

  it('keeps the changes made while the translations were being saved', async () => {
    const { wrapper, emitter } = await mountList(items(1));
    await textarea(wrapper, 'Item 001', 'fr').setValue('Sent');
    const sent = clone(store.state.modifiedMessages);
    await textarea(wrapper, 'Item 001', 'fr').setValue('Sent, then changed');

    emitter.emit('translations-saved', { messages: sent, loadCount: store.state.loadCount });

    expect(store.state.originalSourceMessages[0].languages.fr).toBe('Sent');
    expect(store.state.modifiedMessages).toEqual({ fr: { 1: 'Sent, then changed' } });
  });

  it('marks the saved translations by message, after other messages were removed', async () => {
    const { wrapper, emitter } = await mountList(items(3));
    await textarea(wrapper, 'Item 003', 'fr').setValue('Trois');
    await store.dispatch('removeSourceMessages', [1]);

    emitter.emit('translations-saved', { messages: { fr: { 3: 'Trois' } }, loadCount: store.state.loadCount });

    expect(store.state.originalSourceMessages.find(s => s.id === 3).languages.fr).toBe('Trois');
    expect(store.state.modifiedMessages).toEqual({});
  });

  it('shows the saved translations when the category was loaded again before the save was complete', async () => {
    const { wrapper, emitter } = await mountList(items(2));
    const loadCount = store.state.loadCount;
    await textarea(wrapper, 'Item 001', 'fr').setValue('Saved');
    await textarea(wrapper, 'Item 002', 'fr').setValue('Saved too');
    const sent = clone(store.state.modifiedMessages);

    // Left and back: loaded with the values before the save
    sendActionRequest.mockResolvedValue({ data: { languages: structuredClone(languages), sourceMessages: items(2) } });
    store.commit('setCategory', 'other');
    store.commit('setCategory', 'site');
    await flushPromises();
    // Changed after the load
    await textarea(wrapper, 'Item 002', 'fr').setValue('Changed after');

    emitter.emit('translations-saved', { messages: sent, loadCount });
    await flushPromises();

    expect(textarea(wrapper, 'Item 001', 'fr').element.value).toBe('Saved');
    expect(textarea(wrapper, 'Item 002', 'fr').element.value, 'The change made after the load is kept').toBe('Changed after');
    expect(store.state.modifiedMessages).toEqual({ fr: { 2: 'Changed after' } });
  });

  it('keeps the messages added or pasted while the category was loading', async () => {
    const { wrapper } = await mountList(items(1));
    let respond;
    sendActionRequest.mockReturnValue(new Promise(resolve => { respond = resolve; }));
    store.commit('setCategory', 'other');
    await flushPromises();

    // Added before the response, which doesn't have it (the request was handled before the message was added)
    await store.dispatch('addSourceMessages', [sourceMessage(5, 'Pasted', { fr: 'Collé' })]);
    respond({ data: { languages: structuredClone(languages), sourceMessages: [sourceMessage(4, 'Other')] } });
    await flushPromises();

    expect(displayedKeys(wrapper)).toEqual(['Other', 'Pasted']);
    expect(store.state.originalSourceMessages.map(s => s.id)).toEqual([4, 5]);
    await input(textarea(wrapper, 'Pasted', 'fr'), 'Collé');
    expect(store.state.modifiedMessages).toEqual({});
  });

  it('detects the changes of the spaces around a translation, but a blank translation is empty', async () => {
    const { wrapper } = await mountList([sourceMessage(1, 'Hello', { fr: 'Bonjour' })]);

    await input(textarea(wrapper, 'Hello', 'fr'), 'Bonjour ');
    expect(store.state.modifiedMessages, 'A space added').toEqual({ fr: { 1: 'Bonjour ' } });

    await input(textarea(wrapper, 'Hello', 'fr'), 'Bonjour');
    expect(store.state.modifiedMessages, 'Back to the saved value').toEqual({});

    await input(textarea(wrapper, 'Hello', 'fr'), '   ');
    expect(Object.keys(store.state.modifiedMessages.fr), 'Cleared with spaces').toEqual(['1']);

    await input(textarea(wrapper, 'Hello', 'en'), '  ');
    expect(store.state.modifiedMessages.en, 'Spaces in an empty translation').toBeUndefined();
  });

  it('keeps the unsaved changes when messages are added or deleted', async () => {
    const { wrapper } = await mountList(items(2));
    await input(textarea(wrapper, 'Item 001', 'fr'), 'Modifié');

    await store.dispatch('addSourceMessages', [sourceMessage(3, 'Added')]);
    await store.dispatch('removeSourceMessages', [2]);
    await flushPromises();
    // Checked again, like when the field is edited
    await input(textarea(wrapper, 'Item 001', 'fr'), 'Modifié');

    expect(store.state.originalSourceMessages.find(s => s.id === 1).languages.fr).toBe('');
    expect(store.state.modifiedMessages).toEqual({ fr: { 1: 'Modifié' } });
    expect(textarea(wrapper, 'Item 001', 'fr').element.closest('td').classList).toContain('modified');
  });

  it('makes the translations read-only without the save permission', async () => {
    const { wrapper } = await mountList(items(1), { savePermission: false });

    expect(textarea(wrapper, 'Item 001', 'fr').attributes()).toHaveProperty('readonly');
  });

  it('makes the translations read-only in the languages the user can\'t translate', async () => {
    const { wrapper } = await mountList(items(1), { loadedLanguages: languages.map(l => ({ ...l, editable: l.id === 'fr' })) });

    expect(textarea(wrapper, 'Item 001', 'en').attributes()).toHaveProperty('readonly');
    expect(textarea(wrapper, 'Item 001', 'fr').attributes()).not.toHaveProperty('readonly');
  });

  it('adds the range to the selection with Shift, or removes it when unchecking', async () => {
    const { wrapper } = await mountList(items(6));
    const label = id => wrapper.find(`label[for="source-message-${id}"]`);
    const click = async (id, shiftKey = false) => {
      await label(id).trigger('click', { shiftKey });
      vi.runAllTimers();
      await flushPromises();
    };
    vi.useFakeTimers();
    try {
      await click(5);
      await click(1);
      await click(3, true);
      expect([...store.state.checkedSourceMessages].sort()).toEqual([1, 2, 3, 5]);

      // From the last one clicked without Shift
      await click(2, true);
      expect([...store.state.checkedSourceMessages].sort()).toEqual([3, 5]);
    } finally {
      vi.useRealTimers();
    }
  });

  it('goes back to the first page when the search, filters, sort or category change', async () => {
    const { wrapper } = await mountList(items(100));
    const page = () => store.state.page;

    store.commit('setPage', 3);
    store.commit('setSearch', 'Item 0');
    await flushPromises();
    expect(page()).toBe(1);
    expect(displayedKeys(wrapper)[0]).toBe('Item 001');

    store.commit('setPage', 2);
    store.commit('setEmptyMessages', 'fr');
    await flushPromises();
    expect(page()).toBe(1);

    store.commit('setPage', 2);
    await wrapper.find('th.orderable button').trigger('click');
    expect(page()).toBe(1);

    store.commit('setPage', 2);
    store.commit('setCategory', 'other');
    await flushPromises();
    expect(page()).toBe(1);
  });

  it('ignores the case in the search, which also looks in the translations', async () => {
    const { wrapper } = await mountList([
      sourceMessage(1, 'Element key'),
      sourceMessage(2, 'Other', { fr: 'element traduit' }),
      sourceMessage(3, 'Unrelated'),
    ]);

    store.commit('setSearch', ' ELEMENT ');
    await flushPromises();
    expect(displayedKeys(wrapper)).toEqual(['Element key', 'Other']);
  });

  it('searches the edited translations, not their previous values', async () => {
    const { wrapper } = await mountList([
      sourceMessage(1, 'Coffee', { fr: 'Café noir' }),
      sourceMessage(2, 'Tea', { fr: 'Thé' }),
    ]);

    store.commit('setSearch', 'noir');
    await flushPromises();
    expect(displayedKeys(wrapper)).toEqual(['Coffee']);

    // Edited like the textarea does
    store.state.sourceMessages[1].languages.fr = 'Thé noir';
    store.commit('setSearch', 'cafe');
    await flushPromises();
    store.commit('setSearch', 'noir');
    await flushPromises();
    expect(displayedKeys(wrapper)).toEqual(['Coffee', 'Tea']);

    store.state.sourceMessages[0].languages.fr = 'Espresso';
    store.commit('setSearch', 'cafe');
    await flushPromises();
    expect(displayedKeys(wrapper)).toEqual([]);
  });

  it('ignores the accents in the search, in both directions', async () => {
    const { wrapper } = await mountList([
      sourceMessage(1, 'Café'),
      sourceMessage(2, 'Coffee', { fr: 'CAFÉ noir' }),
      sourceMessage(3, 'Cafe without accent'),
      sourceMessage(4, 'Crème brûlée'),
    ]);

    store.commit('setSearch', 'cafe');
    await flushPromises();
    expect(displayedKeys(wrapper)).toEqual(['Café', 'Cafe without accent', 'Coffee']);

    store.commit('setSearch', 'café');
    await flushPromises();
    expect(displayedKeys(wrapper)).toEqual(['Café', 'Cafe without accent', 'Coffee']);

    // Also when the accents are typed as combining characters
    store.commit('setSearch', 'bru\u0302le\u0301e');
    await flushPromises();
    expect(displayedKeys(wrapper)).toEqual(['Crème brûlée']);
  });

  it('keeps the selection across pages, offers to select every result, and drops the messages a search hides', async () => {
    const { wrapper, craft } = await mountList(items(60));
    const header = wrapper.find('th.checkbox-cell');

    await header.trigger('click');
    expect(store.state.checkedSourceMessages).toHaveLength(50);
    expect(header.attributes('aria-checked')).toBe('true');
    // The results of the other pages can be selected too
    expect(wrapper.find('.select-all-banner').exists()).toBe(true);
    expect(craft.t).toHaveBeenCalledWith('translations-admin', expect.stringContaining('on this page'), { count: 50 });
    await wrapper.find('.select-all-results-btn').trigger('click');
    expect(store.state.checkedSourceMessages).toHaveLength(60);
    expect(craft.t).toHaveBeenCalledWith('translations-admin', expect.stringContaining('selected.'), { total: 60 });
    await wrapper.find('.clear-all-btn').trigger('click');
    expect(store.state.checkedSourceMessages).toEqual([]);
    await header.trigger('click');
    await wrapper.find('.select-all-results-btn').trigger('click');

    // Still selected on the second page
    store.commit('setPage', 2);
    await flushPromises();
    expect(store.state.checkedSourceMessages).toHaveLength(60);
    expect(header.attributes('aria-checked')).toBe('true');

    // Unchecking "Select all" clears the whole selection, and checking it again selects the page
    await header.trigger('click');
    expect(store.state.checkedSourceMessages).toEqual([]);
    await header.trigger('click');
    expect(store.state.checkedSourceMessages).toHaveLength(10);

    // Not the ones a search hides
    store.commit('setPage', 1);
    await flushPromises();
    // None of this page is selected: it's added to the selection of the second page
    expect(header.attributes('aria-checked')).toBe('false');
    await header.trigger('click');
    expect(store.state.checkedSourceMessages).toHaveLength(60);
    store.commit('setSearch', 'Item 00');
    await flushPromises();
    expect(checkedIds()).toEqual([1, 2, 3, 4, 5, 6, 7, 8, 9]);
    expect(header.attributes('aria-checked')).toBe('true');
  });

  it('warns under a translation whose placeholders would not be replaced, while it is typed', async () => {
    const { wrapper } = await mountList([sourceMessage(1, 'Hello {name}', { en: 'Hello {name}', fr: 'Bonjour {name}' })]);
    expect(wrapper.find('.icu-warning').exists()).toBe(false);

    const field = textarea(wrapper, 'Hello {name}', 'fr');
    await input(field, 'Bonjour {nom}');

    const warning = wrapper.find('.icu-warning');
    expect(warning.text()).toContain('“{nom}” isn’t a placeholder of the message');
    expect(warning.text()).toContain('The “{name}” placeholder of the message is missing.');
    expect(field.attributes('aria-describedby')).toBe(warning.attributes('id'));

    // Not formatted with ICU on Craft 5: the apostrophe is shown as it is
    await input(field, "L'{name}");
    expect(wrapper.find('.icu-warning').exists()).toBe(false);
    expect(field.attributes('aria-describedby')).toBeUndefined();
  });

  it('warns about a message with an error', async () => {
    const { wrapper } = await mountList([sourceMessage(1, "{n, number} l'{site}"), sourceMessage(2, 'Fine {name}')]);

    expect(wrapper.findAll('.icu-warning--key')).toHaveLength(1);
    expect(wrapper.find('.icu-warning--key').text()).toContain('This message has an error');
  });

  it('shows the Date Updated column only when it is chosen, and sorts by it', async () => {
    const messages = [
      { ...sourceMessage(1, 'Old'), dateUpdated: '2026-01-02 00:00:00' },
      { ...sourceMessage(2, 'New'), dateUpdated: '2026-03-01 00:00:00' },
    ];
    const { wrapper } = await mountList(messages);
    const headers = () => wrapper.findAll('thead th.date-column').map(th => th.text().trim());

    expect(headers()).toEqual(['Date Created']);
    await store.dispatch('updateColumns', { ...store.state.columns, dateUpdated: { ...store.state.columns.dateUpdated, checked: true } });
    expect(headers()).toEqual(['Date Created', 'Date Updated']);
    // Sorted by key: New, then Old
    expect(wrapper.findAll('tbody tr')[0].findAll('time')[1].attributes('datetime')).toBe('2026-03-01 00:00:00');

    await wrapper.findAll('thead th.date-column')[1].find('button').trigger('click');
    expect(store.state.sortProperty).toBe('dateUpdated');
    await flushPromises();
    expect(displayedKeys(wrapper)).toEqual(['Old', 'New']);
  });

  it('shows the dates in the time zone and language of the user', async () => {
    const { wrapper, craft } = await mountList([sourceMessage(1, 'Hello', {}, '2026-01-01 03:30:00')]);
    craft.language = 'fr-CA';
    craft.timezone = 'America/Toronto';
    await wrapper.vm.$forceUpdate();
    await flushPromises();

    const time = wrapper.find('tbody time');
    expect(time.attributes('datetime')).toBe('2026-01-01 03:30:00');
    // 03:30 UTC is 22:30 the day before in Toronto
    expect(time.text()).toContain('31 déc. 2025');
    expect(time.text()).toContain('22 h 30');
  });

  it('keeps the Date Updated column hidden with the columns chosen before it existed', async () => {
    localStorage.setItem('admin-translations-columns', JSON.stringify({ dateCreated: { key: 'dateCreated', name: 'Date Created', checked: false } }));
    const { wrapper } = await mountList([sourceMessage(1, 'Hello')]);

    expect(store.state.columns.dateCreated.checked).toBe(false);
    expect(store.state.columns.dateUpdated.checked).toBe(false);
    expect(wrapper.findAll('thead th.date-column')).toHaveLength(0);
  });

  it('uses the number of messages per page chosen before', async () => {
    localStorage.setItem('admin-translations-per-page', '100');
    await mountList(items(120));
    expect(store.state.perPage).toBe(100);
    expect(store.getters.displayedSourceMessages).toHaveLength(100);
  });

  it('updates the Date Updated of the saved messages', async () => {
    const { wrapper, emitter } = await mountList([{ ...sourceMessage(1, 'Hello'), dateUpdated: '2026-01-01 00:00:00' }]);
    await textarea(wrapper, 'Hello', 'fr').setValue('Bonjour');

    emitter.emit('translations-saved', { messages: { fr: { 1: 'Bonjour' } }, loadCount: store.state.loadCount });

    expect(store.state.sourceMessages[0].dateUpdated > '2026-01-01 00:00:00').toBe(true);
    expect(store.state.sourceMessages[0].dateUpdated).toMatch(/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/);
  });

  it('keeps the fields editable while messages are added or deleted, but not while loading', async () => {
    const { wrapper } = await mountList([sourceMessage(1, 'Busy')]);
    expect(wrapper.find('[role=status]').text()).toBe('');

    store.commit('setIsAdding', true);
    await wrapper.vm.$nextTick();
    expect(textarea(wrapper, 'Busy', 'fr').attributes('readonly')).toBeUndefined();
    expect(wrapper.find('.elements').attributes('aria-busy')).toBe('true');
    store.commit('setIsAdding', false);
    store.commit('setIsDeleting', true);
    await wrapper.vm.$nextTick();
    expect(textarea(wrapper, 'Busy', 'fr').attributes('readonly')).toBeUndefined();
    store.commit('setIsDeleting', false);

    // Tells the screen readers when it loads
    store.commit('setIsLoading', true);
    await wrapper.vm.$nextTick();
    expect(wrapper.find('[role=status]').text()).toBe('Loading translations');
    expect(textarea(wrapper, 'Busy', 'fr').attributes('readonly')).toBeDefined();
    store.commit('setIsLoading', false);
    await wrapper.vm.$nextTick();
    expect(textarea(wrapper, 'Busy', 'fr').attributes('readonly')).toBeUndefined();
    expect(wrapper.find('.elements').attributes('aria-busy')).toBeUndefined();
  });

  it('shows the select all checkbox as mixed when only some messages are selected', async () => {
    const { wrapper } = await mountList(items(3));

    await wrapper.find('#source-message-2').setValue(true);

    expect(wrapper.find('th.checkbox-cell').attributes('aria-checked')).toBe('mixed');
    expect(wrapper.find('th.checkbox-cell .checkbox').classes()).toContain('indeterminate');
  });

  it('selects all the messages with the keyboard', async () => {
    const { wrapper } = await mountList(items(3));
    const header = wrapper.find('th.checkbox-cell');

    await header.trigger('keydown', { key: ' ' });
    expect(checkedIds()).toEqual([1, 2, 3]);

    await header.trigger('keydown', { key: 'Enter' });
    expect(checkedIds()).toEqual([]);
  });
});
