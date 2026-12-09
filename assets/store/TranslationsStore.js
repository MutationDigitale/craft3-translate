import { ref } from 'vue';
import { createStore } from 'vuex';
import { clone, writeLocalStorage } from '../helpers';

// The choices of the number of messages per page, like Craft's element indexes (50 by default)
export const PER_PAGE_OPTIONS = [50, 100, 250];

// The default view (see "Use defaults" in the View menu): sorted by key, the first 5 languages, and the Date Created column
export const DEFAULT_SORT = { property: 'message', direction: 'asc' };
export const DEFAULT_LANGUAGE_COUNT = 5;

export function defaultColumns () {
  return {
    dateCreated: { key: 'dateCreated', name: 'Date Created', checked: true },
    // The last change of the message or of one of its translations
    dateUpdated: { key: 'dateUpdated', name: 'Date Updated', checked: false },
  };
}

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
    columns: defaultColumns(),
    originalSourceMessages: [],
    sourceMessages: [],
    filteredSourceMessages: [],
    page: 1,
    perPage: 50,
    checkedSourceMessages: [],
    modifiedMessages: {},
    // The translations being saved, indexed by language and source message ID (the request isn't complete yet)
    savingMessages: {},
    // Incremented each time the messages of a category are loaded
    loadCount: 0,
    // The last saved translations, and the number of loads when they were sent (see TranslationsList)
    lastSave: null,
    // Incremented to load the translations again without losing the changes (e.g. once a translation with AI is done)
    refreshRequest: 0,
    search: '',
    // false (all the messages), true (empty in a displayed language) or a language ID (empty in that language)
    emptyMessages: false,
    sortProperty: DEFAULT_SORT.property,
    sortDirection: DEFAULT_SORT.direction
  },
  getters: {
    // Whether there are unsaved changes
    isModified: state => Object.keys(state.modifiedMessages).length > 0,
    // Whether changes would be lost by closing the page: the unsaved ones, and the ones being saved (the browser can cancel
    // the request), also after changing category
    hasPendingChanges: state => Object.keys(state.modifiedMessages).length > 0 || Object.keys(state.savingMessages).length > 0,
    // The messages matching the search and filters, in the displayed order
    sortedSourceMessages: state => state.filteredSourceMessages,
    displayedSourceMessages: (state, getters) => {
      const from = (state.page - 1) * state.perPage;
      return getters.sortedSourceMessages.slice(from, from + state.perPage);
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
    setLastSave (state, value) {
      state.lastSave = value;
    },
    requestRefresh (state) {
      state.refreshRequest++;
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
    setSortProperty (state, value) {
      state.sortProperty = value;
      state.filteredSourceMessages = sortSourceMessages(state.filteredSourceMessages, state.sortProperty, state.sortDirection);
    },
    setSortDirection (state, value) {
      state.sortDirection = value;
      state.filteredSourceMessages = sortSourceMessages(state.filteredSourceMessages, state.sortProperty, state.sortDirection);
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
    // The translations loaded again (e.g. saved by a translation with AI): only the ones that aren't changed or being saved
    // are updated, with the dates
    refreshSourceMessages ({ state }, loadedSourceMessages) {
      const current = new Map(state.sourceMessages.map(sourceMessage => [sourceMessage.id, sourceMessage]));
      const originals = new Map(state.originalSourceMessages.map(sourceMessage => [sourceMessage.id, sourceMessage]));
      for (const loaded of loadedSourceMessages) {
        const sourceMessage = current.get(loaded.id);
        const original = originals.get(loaded.id);
        if (!sourceMessage || !original) {
          continue;
        }
        for (const [languageId, translation] of Object.entries(loaded.languages)) {
          if (!(loaded.id in (state.modifiedMessages[languageId] ?? {})) && !(loaded.id in (state.savingMessages[languageId] ?? {}))) {
            sourceMessage.languages[languageId] = translation;
            original.languages[languageId] = translation;
          }
        }
        sourceMessage.dateUpdated = loaded.dateUpdated;
        original.dateUpdated = loaded.dateUpdated;
      }
    },
    // Translations saved by someone else replace the changes made to them: [{id, language, translation}]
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
    removeSourceMessages ({ commit, state }, sourceMessageIds) {
      const removed = new Set(sourceMessageIds);
      commit('setSourceMessages', state.sourceMessages.filter(sourceMessage => !removed.has(sourceMessage.id)));
      commit('setOriginalSourceMessages', state.originalSourceMessages.filter(sourceMessage => !removed.has(sourceMessage.id)));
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

// The state when the messages page is opened: the store is kept by the control panel between its pages
const initialState = clone(store.state);

export function resetStore () {
  store.replaceState(clone(initialState));
}

// The copied translations, and their category: they can be pasted in another category, also after going there with Back or
// Forward (the page is created again), like the previous versions. Kept until the control panel is reloaded.
export const copiedMessages = ref([]);
export const copiedMessagesCategory = ref('');
