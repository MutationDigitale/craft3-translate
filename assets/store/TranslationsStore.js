import { createStore } from 'vuex';
import { clone, writeLocalStorage } from '../helpers';

// The choices of the number of messages per page (50 by default)
export const PER_PAGE_OPTIONS = [50, 100, 250];

// Compares like localeCompare(), but a single collator is much faster in the categories with a lot of messages
const collator = new Intl.Collator();

// A sorted copy of messages
function sortSourceMessages (sourceMessages, property, direction) {
  return [...sourceMessages].sort((a, b) => {
    const result = collator.compare(String(a[property] ?? ''), String(b[property] ?? ''));
    return direction === 'asc' ? result : -result;
  });
}

export const store = createStore({
  state: {
    isLoading: false,
    isAdding: false,
    isDeleting: false,
    category: null,
    languages: [],
    columns: {
      dateCreated: { key: 'dateCreated', name: 'Date Created', checked: true },
      // The last change of the message or of one of its translations
      dateUpdated: { key: 'dateUpdated', name: 'Date Updated', checked: false },
    },
    originalSourceMessages: [],
    sourceMessages: [],
    // The messages matching the search and filters, in the displayed order
    filteredSourceMessages: [],
    page: 1,
    perPage: 50,
    checkedSourceMessages: [],
    modifiedMessages: {},
    // The translations being saved, indexed by language and source message ID (the request isn't complete yet)
    savingMessages: {},
    // Incremented each time the messages of a category are loaded
    loadCount: 0,
    search: '',
    // false (all the messages), true (empty in a displayed language) or a language ID (empty in that language)
    emptyMessages: false,
    sortProperty: 'message',
    sortDirection: 'asc'
  },
  getters: {
    // Whether there are unsaved changes
    isModified: state => Object.keys(state.modifiedMessages).length > 0,
    // Whether changes would be lost by closing the page: the unsaved ones, and the ones being saved (the browser can cancel
    // the request), also after changing category
    hasPendingChanges: state => Object.keys(state.modifiedMessages).length > 0 || Object.keys(state.savingMessages).length > 0,
    // Whether there are unsaved changes that would be lost by changing category: not the ones being saved
    hasUnsavedChanges: state => Object.entries(state.modifiedMessages).some(([languageId, messages]) =>
      Object.entries(messages).some(([sourceMessageId, translation]) => state.savingMessages[languageId]?.[sourceMessageId] !== translation)
    ),
    displayedSourceMessages: state => {
      const from = (state.page - 1) * state.perPage;
      return state.filteredSourceMessages.slice(from, from + state.perPage);
    }
  },
  mutations: {
    setIsLoading (state, value) {
      state.isLoading = value;
    },
    setIsAdding (state, value) {
      state.isAdding = value;
    },
    setIsDeleting (state, value) {
      state.isDeleting = value;
    },
    setCategory (state, value) {
      state.category = value;
    },
    setLanguages (state, value) {
      state.languages = value;
    },
    setOriginalSourceMessages (state, value) {
      state.originalSourceMessages = value;
    },
    setSourceMessages (state, value) {
      state.sourceMessages = value;
    },
    // Sorted when they're filtered or the sort changes, not when a message changes: e.g. a translation saved while the list
    // is sorted by date stays where it is, rather than moving to another page while it's edited
    setFilteredSourceMessages (state, value) {
      state.filteredSourceMessages = sortSourceMessages(value, state.sortProperty, state.sortDirection);
    },
    setPage (state, value) {
      state.page = value;
    },
    setPerPage (state, value) {
      state.perPage = value;
    },
    setCheckedSourceMessages (state, value) {
      state.checkedSourceMessages = value;
    },
    setModifiedMessages (state, value) {
      state.modifiedMessages = value;
    },
    setSavingMessages (state, value) {
      state.savingMessages = value;
    },
    incrementLoadCount (state) {
      state.loadCount++;
    },
    setSearch (state, value) {
      state.search = value;
    },
    setEmptyMessages (state, value) {
      state.emptyMessages = value;
    },
    setSort (state, { property, direction }) {
      state.sortProperty = property;
      state.sortDirection = direction;
      state.filteredSourceMessages = sortSourceMessages(state.filteredSourceMessages, property, direction);
    },
    setColumns (state, value) {
      state.columns = value;
    },
  },
  actions: {
    updateColumns ({ commit }, columns) {
      writeLocalStorage('admin-translations-columns', columns);
      commit('setColumns', columns);
    },
    // The number of messages per page, remembered like the columns
    updatePerPage ({ commit }, perPage) {
      writeLocalStorage('admin-translations-per-page', perPage);
      commit('setPerPage', perPage);
      commit('setPage', 1);
    },
    updateLanguages ({ commit }, languages) {
      writeLocalStorage('admin-translations-languages', languages);
      commit('setLanguages', languages);
    },
    // The original messages are the saved values, used to know which translations are modified
    updateSourceMessages ({ commit }, newSourceMessages) {
      commit('setSourceMessages', newSourceMessages);
      commit('setOriginalSourceMessages', clone(newSourceMessages));
    },
    // The messages of a category, once loaded. The messages added or pasted during the load (the list was emptied when the
    // category changed) are kept, with their unsaved changes, whether the response has them or not
    loadSourceMessages ({ commit, state }, loadedSourceMessages) {
      const current = new Map(state.sourceMessages.map(sourceMessage => [sourceMessage.id, sourceMessage]));
      const currentOriginals = new Map(state.originalSourceMessages.map(sourceMessage => [sourceMessage.id, sourceMessage]));
      const loadedIds = new Set(loadedSourceMessages.map(sourceMessage => sourceMessage.id));
      const added = state.sourceMessages.filter(sourceMessage => !loadedIds.has(sourceMessage.id));

      commit('setSourceMessages', [...loadedSourceMessages.map(sourceMessage => current.get(sourceMessage.id) ?? sourceMessage), ...added]);
      commit('setOriginalSourceMessages', [
        ...loadedSourceMessages.map(sourceMessage => currentOriginals.get(sourceMessage.id) ?? clone(sourceMessage)),
        ...added.map(sourceMessage => currentOriginals.get(sourceMessage.id) ?? clone(sourceMessage)),
      ]);
      commit('incrementLoadCount');
    },
    // Translations saved by someone else, kept instead of the unsaved changes: {id, language, translation}
    acceptTranslations ({ dispatch, state }, translations) {
      const current = new Map(state.sourceMessages.map(sourceMessage => [sourceMessage.id, sourceMessage]));
      const originals = new Map(state.originalSourceMessages.map(sourceMessage => [sourceMessage.id, sourceMessage]));
      for (const { id, language, translation } of translations) {
        if (current.has(id)) {
          current.get(id).languages[language] = translation;
        }
        if (originals.has(id)) {
          originals.get(id).languages[language] = translation;
        }
        dispatch('forgetModifiedMessages', { sourceMessageIds: [id], languageId: language });
      }
    },
    // Unlike updateSourceMessages, the other messages keep their unsaved changes
    addSourceMessages ({ commit, state }, sourceMessages) {
      // Skips the ones already listed, e.g. loaded by a reload of the category that ended before the add request
      const listedIds = new Set(state.sourceMessages.map(sourceMessage => sourceMessage.id));
      const addedSourceMessages = sourceMessages.filter(sourceMessage => !listedIds.has(sourceMessage.id));
      commit('setSourceMessages', [...state.sourceMessages, ...addedSourceMessages]);
      commit('setOriginalSourceMessages', [...state.originalSourceMessages, ...clone(addedSourceMessages)]);
    },
    // Also from the selection, and their unsaved changes, which can't be saved anymore (e.g. the messages someone else
    // deleted, found by a save)
    removeSourceMessages ({ commit, dispatch, state }, sourceMessageIds) {
      const removed = new Set(sourceMessageIds);
      commit('setSourceMessages', state.sourceMessages.filter(sourceMessage => !removed.has(sourceMessage.id)));
      commit('setOriginalSourceMessages', state.originalSourceMessages.filter(sourceMessage => !removed.has(sourceMessage.id)));
      commit('setCheckedSourceMessages', state.checkedSourceMessages.filter(id => !removed.has(id)));
      dispatch('forgetModifiedMessages', { sourceMessageIds });
    },
    updateModifiedMessages ({ commit }, newModifiedMessages) {
      commit('setModifiedMessages', newModifiedMessages);
    },
    // Forgets the unsaved changes of messages, in every language or only in one
    forgetModifiedMessages ({ dispatch, state }, { sourceMessageIds, languageId = null }) {
      const modifiedMessages = {};
      for (const [modifiedLanguageId, messages] of Object.entries(state.modifiedMessages)) {
        const kept = { ...messages };
        if (languageId === null || modifiedLanguageId === languageId) {
          for (const sourceMessageId of sourceMessageIds) {
            delete kept[sourceMessageId];
          }
        }
        if (Object.keys(kept).length > 0) {
          modifiedMessages[modifiedLanguageId] = kept;
        }
      }
      dispatch('updateModifiedMessages', modifiedMessages);
    },
  },
});
