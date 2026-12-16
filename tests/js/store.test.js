import { describe, expect, it, vi } from 'vitest';
import { store } from '../../assets/store/TranslationsStore';
import { items, setSourceMessages, sourceMessage } from './helpers';

const keys = sourceMessages => sourceMessages.map(s => s.message);

describe('the store', () => {
  it('sorts the keys like localeCompare()', () => {
    setSourceMessages([sourceMessage(1, 'Item 10'), sourceMessage(2, 'Item 2'), sourceMessage(3, 'item 1'), sourceMessage(4, 'Élément')]);

    expect(keys(store.state.filteredSourceMessages)).toEqual(['Élément', 'item 1', 'Item 10', 'Item 2']);

    store.commit('setSort', { property: store.state.sortProperty, direction: 'desc' });
    expect(keys(store.state.filteredSourceMessages)).toEqual(['Item 2', 'Item 10', 'item 1', 'Élément']);
  });

  it('sorts by date', () => {
    setSourceMessages([
      sourceMessage(1, 'B', {}, '2026-03-01 10:00:00'),
      sourceMessage(2, 'A', {}, '2026-01-01 09:00:00'),
      sourceMessage(3, 'C', {}, '2026-01-01 10:00:00'),
    ]);
    store.commit('setSort', { property: 'dateCreated', direction: 'asc' });

    expect(keys(store.state.filteredSourceMessages)).toEqual(['A', 'C', 'B']);
  });

  it('keeps the order when a message changes (e.g. its date when it\'s saved), until the list is sorted or filtered again', () => {
    setSourceMessages([
      sourceMessage(1, 'A', {}, '2026-01-01 09:00:00'),
      sourceMessage(2, 'B', {}, '2026-02-01 09:00:00'),
      sourceMessage(3, 'C', {}, '2026-03-01 09:00:00'),
    ]);
    store.commit('setSort', { property: 'dateCreated', direction: 'asc' });
    expect(keys(store.state.filteredSourceMessages)).toEqual(['A', 'B', 'C']);

    // Saved: stays where it's edited
    store.state.sourceMessages[0].dateCreated = '2026-04-01 09:00:00';
    expect(keys(store.state.filteredSourceMessages)).toEqual(['A', 'B', 'C']);

    store.commit('setSort', { property: store.state.sortProperty, direction: 'desc' });
    expect(keys(store.state.filteredSourceMessages)).toEqual(['A', 'C', 'B']);
    store.commit('setFilteredSourceMessages', store.state.sourceMessages.slice(1));
    expect(keys(store.state.filteredSourceMessages)).toEqual(['C', 'B']);
  });

  it('displays a page of the sorted messages', () => {
    setSourceMessages(items(55).reverse());

    expect(store.getters.displayedSourceMessages).toHaveLength(50);
    expect(store.getters.displayedSourceMessages[0].message).toBe('Item 001');

    store.commit('setPage', 2);
    expect(keys(store.getters.displayedSourceMessages)).toEqual(['Item 051', 'Item 052', 'Item 053', 'Item 054', 'Item 055']);
  });

  it('removes the removed messages from the selection and forgets their changes', async () => {
    setSourceMessages(items(3));
    store.commit('setCheckedSourceMessages', [1, 3]);
    store.commit('setModifiedMessages', { fr: { 1: 'Changed', 3: 'Changed' } });

    await store.dispatch('removeSourceMessages', [1]);

    expect(store.state.checkedSourceMessages).toEqual([3]);
    expect(store.state.modifiedMessages).toEqual({ fr: { 3: 'Changed' } });
  });

  it('keeps the saved translations of the remaining messages when some are removed', async () => {
    setSourceMessages(items(3, i => ({ fr: `Élément ${i}` })));
    store.state.sourceMessages[2].languages.fr = 'Unsaved';

    await store.dispatch('removeSourceMessages', [1]);

    expect(store.state.sourceMessages.map(s => s.id)).toEqual([2, 3]);
    expect(store.state.originalSourceMessages.map(s => s.id)).toEqual([2, 3]);
    expect(store.state.sourceMessages[1].languages.fr).toBe('Unsaved');
    expect(store.state.originalSourceMessages[1].languages.fr).toBe('Élément 3');
  });

  it('doesn\'t add the messages already listed, e.g. loaded by a reload of the category', async () => {
    setSourceMessages([sourceMessage(1, 'Existing'), sourceMessage(2, 'Added')]);

    await store.dispatch('addSourceMessages', [sourceMessage(2, 'Added'), sourceMessage(3, 'New')]);

    expect(keys(store.state.sourceMessages)).toEqual(['Existing', 'Added', 'New']);
    expect(keys(store.state.originalSourceMessages)).toEqual(['Existing', 'Added', 'New']);
  });

  it('removes the messages by ID, even when the saved ones are in another order', async () => {
    setSourceMessages(items(3));
    store.commit('setOriginalSourceMessages', [...store.state.originalSourceMessages].reverse());

    await store.dispatch('removeSourceMessages', [1]);

    expect(store.state.sourceMessages.map(s => s.id)).toEqual([2, 3]);
    expect(store.state.originalSourceMessages.map(s => s.id)).toEqual([3, 2]);
  });

  it('forgets the changes of messages in one language or all of them', async () => {
    store.commit('setModifiedMessages', { en: { 1: 'a', 2: 'b' }, fr: { 1: 'c' } });

    await store.dispatch('forgetModifiedMessages', { sourceMessageIds: [1], languageId: 'fr' });
    expect(store.state.modifiedMessages).toEqual({ en: { 1: 'a', 2: 'b' } });

    await store.dispatch('forgetModifiedMessages', { sourceMessageIds: [1, 2] });
    expect(store.state.modifiedMessages).toEqual({});
    expect(store.getters.isModified).toBe(false);
  });

  it('has pending changes while they are being saved, also after changing category', async () => {
    expect(store.getters.hasPendingChanges).toBe(false);

    store.commit('setModifiedMessages', { fr: { 1: 'a' } });
    expect(store.getters.hasPendingChanges).toBe(true);

    store.commit('setSavingMessages', { fr: { 1: 'a' } });
    // Changing category forgets the changes, the save request is still running
    store.commit('setModifiedMessages', {});
    expect(store.getters.hasPendingChanges, 'The browser can still cancel the save').toBe(true);

    store.commit('setSavingMessages', {});
    expect(store.getters.hasPendingChanges).toBe(false);
  });
});

describe('the preferences', () => {
  it('are still applied when the local storage can\'t be used', async () => {
    const setItem = vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
      throw new DOMException('The site data is blocked', 'SecurityError');
    });

    await store.dispatch('updateLanguages', [{ id: 'fr', checked: false }]);
    await store.dispatch('updateColumns', { dateCreated: { key: 'dateCreated', checked: false } });

    expect(store.state.languages).toEqual([{ id: 'fr', checked: false }]);
    expect(store.state.columns.dateCreated.checked).toBe(false);
    setItem.mockRestore();
  });
});

describe('refreshSourceMessages', () => {
  it('updates the translations that are not changed or being saved, and the dates', async () => {
    setSourceMessages([sourceMessage(1, 'Hello', { en: 'Hello' }), sourceMessage(2, 'Bye')]);
    store.state.sourceMessages[0].languages.fr = 'Typed';
    store.commit('setModifiedMessages', { fr: { 1: 'Typed' } });
    store.commit('setSavingMessages', { en: { 2: 'Being saved' } });

    await store.dispatch('refreshSourceMessages', [
      { ...sourceMessage(1, 'Hello', { en: 'Hello', fr: 'Bonjour' }), dateUpdated: '2026-12-04 10:00:00' },
      { ...sourceMessage(2, 'Bye', { en: 'Bye (AI)', fr: 'Au revoir' }), dateUpdated: '2026-12-04 10:00:00' },
      sourceMessage(3, 'Not listed', { fr: 'Pas listé' }),
    ]);

    expect(store.state.sourceMessages.map(s => s.languages)).toEqual([{ en: 'Hello', fr: 'Typed' }, { en: '', fr: 'Au revoir' }]);
    expect(store.state.originalSourceMessages.map(s => s.languages)).toEqual([{ en: 'Hello', fr: '' }, { en: '', fr: 'Au revoir' }]);
    expect(store.state.sourceMessages.map(s => s.dateUpdated)).toEqual(['2026-12-04 10:00:00', '2026-12-04 10:00:00']);
  });
});
