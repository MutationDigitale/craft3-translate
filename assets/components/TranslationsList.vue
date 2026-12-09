<template>
  <div class="translations-list" :class="{'translations-list--busy': isLoading}" :aria-busy="isBusy ? 'true' : null">
    <!-- Announced by the screen readers -->
    <div class="sr-only" role="status">{{ isLoading ? t('Loading translations') : '' }}</div>
    <div v-if="isLoading && sourceMessages.length === 0" class="translations-list__state">
      <craft-spinner></craft-spinner>
    </div>
    <div v-else-if="!isLoading && loadFailed" class="translations-list__state translations-list__failed">
      <craft-empty :label="t('Translations could not be loaded')"></craft-empty>
      <craft-button type="button" class="retry-load-btn" icon="arrows-rotate" @click="loadSourceMessages">{{ t('Try again') }}</craft-button>
    </div>
    <craft-empty v-else-if="!isLoading && displayedSourceMessages.length === 0"
                 :label="sourceMessages.length === 0 ? t('No translations yet.') : t('No translations match the search and filters.')"></craft-empty>
    <div v-else class="translations-list__scroller">
      <table class="cp-table cp-table--editable translate-table" ref="translateTable" :style="tableStyle">
        <thead>
        <tr>
          <th class="cp-table-cell cp-table-cell--header cp-table-cell--select checkbox-cell thin" scope="col"
              @click="onCheckboxCellClick">
            <!-- The state is set on the component, which sets it on its input -->
            <span class="mobile-only select-all-label" aria-hidden="true">{{ t('Select all') }}</span>
            <craft-checkbox ref="selectAllCheckbox" label-sr-only :label="t('Select all')"
                            :checked.prop="ariaChecked === 'true'"
                            :indeterminate.prop="ariaChecked === 'mixed'">
              <input type="checkbox" slot="input" class="form-control select-all-checkbox"
                     :aria-label="t('Select all')"
                     :checked="ariaChecked === 'true'"
                     @change="toggleCheckedSourceMessages()">
            </craft-checkbox>
          </th>
          <th class="cp-table-cell cp-table-cell--header orderable key-column" :class="{'ordered': sortProperty === 'message'}"
              scope="col" :aria-sort="ariaSort('message')">
            <button type="button" class="sort-button" @click="changeSort('message')">
              {{ t('Key') }}&nbsp;<craft-icon appearance="plain" :name="sortIcon('message')"></craft-icon>
            </button>
          </th>
          <th v-for="language in checkedLanguages" v-bind:key="language.id" :id="'language-header-' + language.id"
              class="cp-table-cell cp-table-cell--header language-column" scope="col">
            <span>{{ language.displayName }}</span>
            <span class="text-quiet" v-if="language.nativeName"> – {{ language.nativeName }}</span>
          </th>
          <th v-for="column in checkedColumns" :key="column.key"
              class="cp-table-cell cp-table-cell--header orderable date-column thin" :class="{'ordered': sortProperty === column.key}"
              scope="col" :aria-sort="ariaSort(column.key)">
            <button type="button" class="sort-button" @click="changeSort(column.key)">
              {{ t(column.name) }}&nbsp;<craft-icon appearance="plain" :name="sortIcon(column.key)"></craft-icon>
            </button>
          </th>
        </tr>
        <!-- Like Craft's element indexes: once the whole page is selected, the results of the other pages can be selected -->
        <tr v-if="selectionBanner" class="select-all-banner">
          <td class="cp-table-cell" :colspan="columnCount">
            <span>{{ selectionBanner }}</span>
            <craft-button v-if="allFilteredSelected" type="button" size="small" variant="plain" class="clear-all-btn"
                          @click="clearSelection()">{{ craftT('Clear selection', {}, 'app') }}</craft-button>
            <craft-button v-else type="button" size="small" variant="plain" class="select-all-results-btn"
                          @click="selectAllResults()">
              {{ selectAllResultsLabel }}
            </craft-button>
          </td>
        </tr>
        </thead>
        <tbody>
        <tr v-for="sourceMessage in displayedSourceMessages" v-bind:key="sourceMessage.id"
            class="cp-table-row" :class="{'sel': checkedIds.has(sourceMessage.id)}">
          <td class="cp-table-cell cp-table-cell--select checkbox-cell thin" @click="onCheckboxCellClick">
            <!-- Without a label: the input is named by its own (a label of the component would be added to its name) -->
            <craft-checkbox>
              <input :id="'source-message-' + sourceMessage.id"
                     type="checkbox"
                     slot="input"
                     class="form-control source-message-checkbox"
                     :value="sourceMessage.id"
                     :aria-labelledby="'source-message-label-' + sourceMessage.id + ' source-message-key-' + sourceMessage.id"
                     :checked="checkedIds.has(sourceMessage.id)"
                     @change="setChecked(sourceMessage.id, $event.target.checked)"
                     @click="onSourceMessageCheckboxClick">
              <span :id="'source-message-label-' + sourceMessage.id" class="sr-only">{{ t('Select') }}</span>
            </craft-checkbox>
          </td>

          <td class="cp-table-cell key-cell">
            <div class="mobile-only cell-label">{{ t('Key') }}</div>
            <pre :id="'source-message-key-' + sourceMessage.id">{{ sourceMessage.message }}</pre>
            <!-- The message of the templates is broken: fixed there, its translations can still be correct -->
            <p v-if="keyWarnings.has(sourceMessage.id)" class="icu-warning icu-warning--key">
              <craft-icon name="triangle-exclamation" aria-hidden="true"></craft-icon>
              <span>{{ keyWarnings.get(sourceMessage.id) }}</span>
            </p>
          </td>

          <td v-for="language in checkedLanguages" v-bind:key="language.id"
              class="cp-table-cell translation-cell"
              :class="{'modified': sourceMessage.id in (modifiedMessages[language.id] ?? {}), 'has-warning': icuWarnings.has(`${sourceMessage.id}-${language.id}`)}">
            <div class="mobile-only cell-label">
              <span>{{ language.displayName }}</span>
              <span class="text-quiet" v-if="language.nativeName"> – {{ language.nativeName }}</span>
            </div>
            <craft-textarea :readonly="!savePermission || language.editable === false || isLoading || null"
                            :rows="getNumberOfLines(sourceMessage.languages[language.id])">
              <!-- Not keyup: the translations can be changed without the keyboard (e.g. pasted with the mouse or corrected by the spell checker) -->
              <!-- Named by the language and the key -->
              <textarea slot="input"
                        class="form-control"
                        :aria-labelledby="'language-header-' + language.id + ' source-message-key-' + sourceMessage.id"
                        v-model="sourceMessage.languages[language.id]"
                        @input="change(sourceMessage, language)"
                        :readonly="!savePermission || language.editable === false || isLoading"
                        :rows="getNumberOfLines(sourceMessage.languages[language.id])"
                        :placeholder="fallbackPlaceholder(sourceMessage.id, language.id)"
                        :aria-describedby="icuWarnings.has(`${sourceMessage.id}-${language.id}`) ? `icu-warning-${sourceMessage.id}-${language.id}` : null"
                        autocomplete="off"></textarea>
            </craft-textarea>
            <!-- Its placeholders don't match the message's, or its syntax is invalid: the values wouldn't be shown -->
            <p v-if="icuWarnings.has(`${sourceMessage.id}-${language.id}`)" :id="`icu-warning-${sourceMessage.id}-${language.id}`"
               class="icu-warning">
              <craft-icon name="triangle-exclamation" aria-hidden="true"></craft-icon>
              <span>{{ icuWarnings.get(`${sourceMessage.id}-${language.id}`) }}</span>
            </p>
            <!-- Only visual: the field is named by its column -->
            <span class="language-label" aria-hidden="true">{{ language.id }}</span>
          </td>

          <td v-for="column in checkedColumns" :key="column.key" class="cp-table-cell date-column thin"
              :title="formatDbDate(sourceMessage[column.key])">
            <span class="mobile-only-inline">{{ t(column.name) }}: </span>
            <time :datetime="sourceMessage[column.key]">{{ formatDbDate(sourceMessage[column.key]) }}</time>
          </td>
        </tr>
        </tbody>
      </table>
    </div>
  </div>
</template>

<script setup>
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { useStore } from 'vuex';
import { showError, t as craftT } from '@craftcms/cp';
import { DEFAULT_LANGUAGE_COUNT, PER_PAGE_OPTIONS } from '../store/TranslationsStore';
import { formatDbDate, getAction, isBlank, readLocalStorage, requestError, searchable, translate as t } from '../helpers';
import { icuProblems, icuProblemText, keyIcuProblemText } from '../icu';

const props = defineProps({
  currentCategory: String,
  savePermission: Boolean,
});

const store = useStore();

const translateTable = ref(null);
const selectAllCheckbox = ref(null);
let lastCheckbox = null;
// Identifies the last load, the responses of the previous ones are ignored (e.g. after changing category)
let loadRequest = 0;
// What the empty translations fall back to on the site (e.g. the translation of the parent language), by source message ID
// and language: shown as their placeholder
const fallbacks = ref({});
let fallbacksRequest = 0;
// The last load failed: the list isn't the category's
const loadFailed = ref(false);

const isLoading = computed(() => store.state.isLoading);
const isAdding = computed(() => store.state.isAdding);
const isDeleting = computed(() => store.state.isDeleting);
// Loading, adding or deleting. Only a load makes the fields read-only (it replaces the list): an add or a delete keeps the
// other messages and their changes, so typing isn't dropped meanwhile
const isBusy = computed(() => isLoading.value || isAdding.value || isDeleting.value);
const category = computed(() => store.state.category);
const languages = computed(() => store.state.languages);
const sourceMessages = computed(() => store.state.sourceMessages);
const page = computed(() => store.state.page);
const modifiedMessages = computed(() => store.state.modifiedMessages);
const emptyMessages = computed(() => store.state.emptyMessages);
const search = computed(() => store.state.search);
const sortProperty = computed(() => store.state.sortProperty);
const sortDirection = computed(() => store.state.sortDirection);
const columns = computed(() => store.state.columns);
// The date columns that are displayed
const checkedColumns = computed(() => Object.values(columns.value).filter(column => column.checked));
const displayedSourceMessages = computed(() => store.getters.displayedSourceMessages);
const checkedSourceMessages = computed({
  get: () => store.state.checkedSourceMessages,
  set: value => store.commit('setCheckedSourceMessages', value),
});
// For the rows: looked up in a set, since every row is checked again when the list renders (e.g. on each key typed), and
// the selection can have every result of the category (a v-model on an array searches it for each row)
const checkedIds = computed(() => new Set(checkedSourceMessages.value));

function setChecked (id, checked) {
  const current = checkedSourceMessages.value;
  if (checked) {
    if (!checkedIds.value.has(id)) {
      checkedSourceMessages.value = [...current, id];
    }
  } else if (checkedIds.value.has(id)) {
    checkedSourceMessages.value = current.filter(checkedId => checkedId !== id);
  }
}
const checkedLanguages = computed(() => languages.value.filter(lang => lang.checked === true));
// The numbers of columns the widths of the columns depend on (see the styles). Enough room for each column (the key and
// languages at least 12rem, the dates 7rem): on narrower screens, the list scrolls horizontally
const tableStyle = computed(() => ({
  '--translate-table-min-width': `${2.5 + (checkedLanguages.value.length + 1) * 12 + checkedColumns.value.length * 7}rem`,
  '--text-columns': checkedLanguages.value.length + 1,
  '--date-columns': checkedColumns.value.length,
  '--date-columns-divisor': Math.max(checkedColumns.value.length, 1),
}));
// The saved translations, indexed by source message ID
const originalSourceMessagesById = computed(() => new Map(store.state.originalSourceMessages.map(sourceMessage => [sourceMessage.id, sourceMessage])));

// The state of the "Select all" checkbox, for the displayed messages (the selection can also have messages of other pages)
const ariaChecked = computed(() => {
  const displayedChecked = displayedSourceMessages.value.filter(sourceMessage => checkedIds.value.has(sourceMessage.id)).length;
  if (displayedChecked === 0) {
    return 'false';
  }
  return displayedChecked === displayedSourceMessages.value.length ? 'true' : 'mixed';
});

const filteredSourceMessages = computed(() => store.state.filteredSourceMessages);
const allFilteredSelected = computed(() => filteredSourceMessages.value.length > 0 && checkedSourceMessages.value.length === filteredSourceMessages.value.length);
// Offered when the whole page is selected and other pages have results
const selectionBanner = computed(() => {
  if (ariaChecked.value !== 'true' || filteredSourceMessages.value.length <= displayedSourceMessages.value.length) {
    return null;
  }
  if (allFilteredSelected.value) {
    return t('All {total, plural, =1{# result is} other{# results are}} selected.', { total: filteredSourceMessages.value.length });
  }
  return t('All {count, plural, =1{# result on this page is} other{# results on this page are}} selected.', { count: displayedSourceMessages.value.length });
});
const selectAllResultsLabel = computed(() => t('Select all {total, plural, =1{# result} other{# results}}', { total: filteredSourceMessages.value.length }));
// The checkbox, the key, the languages and the date
// The ICU problems of the displayed translations, by "<source message ID>-<language ID>": a text for each field
const icuWarnings = computed(() => {
  const warnings = new Map();
  for (const sourceMessage of displayedSourceMessages.value) {
    for (const language of checkedLanguages.value) {
      const problems = icuProblems(sourceMessage.message, sourceMessage.languages[language.id]);
      if (problems.length > 0) {
        warnings.set(`${sourceMessage.id}-${language.id}`, problems.map(icuProblemText).join(' '));
      }
    }
  }
  return warnings;
});


// The displayed messages with a syntax error, by source message ID
const keyWarnings = computed(() => {
  const warnings = new Map();
  for (const sourceMessage of displayedSourceMessages.value) {
    const warning = keyIcuProblemText(sourceMessage.message ?? '');
    if (warning) {
      warnings.set(sourceMessage.id, warning);
    }
  }
  return warnings;
});

const columnCount = computed(() => 2 + checkedLanguages.value.length + checkedColumns.value.length);

function selectAllResults () {
  store.commit('setCheckedSourceMessages', filteredSourceMessages.value.map(sourceMessage => sourceMessage.id));
}

function clearSelection () {
  store.commit('setCheckedSourceMessages', []);
}

function changeCategory (newCategory, oldCategory) {
  store.commit('setLanguages', []);
  store.dispatch('updateSourceMessages', []);
  store.commit('setFilteredSourceMessages', []);
  // Not the first load: the page can start with a filter (e.g. the empty translations of a language, from the widget)
  if (oldCategory) {
    store.commit('setEmptyMessages', false);
  }
  store.commit('setCheckedSourceMessages', []);
  store.commit('setPage', 1);
  store.dispatch('updateModifiedMessages', {});
  loadSourceMessages();
  loadColumns();
}

function loadSourceMessages () {
  const request = ++loadRequest;
  // The fallbacks are loaded with the translations
  fallbacksRequest++;
  store.commit('setIsLoading', true);
  loadFailed.value = false;

  getAction('translations-admin/messages/get-translations', { category: category.value })
    .then((response) => {
      if (request !== loadRequest) {
        return;
      }
      // The columns chosen before, or the first languages
      const localStorageLanguages = readLocalStorage('admin-translations-languages');
      const loadedLanguages = response.data.languages.map((language, index) => {
        const localStorageLanguage = localStorageLanguages?.find?.(o => o.id === language.id);
        return { ...language, checked: localStorageLanguage ? localStorageLanguage.checked : index < DEFAULT_LANGUAGE_COUNT };
      });
      store.dispatch('updateLanguages', loadedLanguages);
      showFilteredLanguage();
      store.dispatch('loadSourceMessages', response.data.sourceMessages);
      setFallbacks(response.data.fallbacks);
    })
    .catch((error) => {
      if (request === loadRequest) {
        loadFailed.value = true;
        showError(requestError(error, t('Translations could not be loaded')));
      }
    })
    .finally(() => {
      if (request === loadRequest) {
        store.commit('setIsLoading', false);
      }
    });
}



// E.g. "English: Hello", or "Translation files: Bonjour"
function fallbackPlaceholder (sourceMessageId, languageId) {
  const fallback = fallbacks.value[sourceMessageId]?.[languageId];
  if (!fallback) {
    return null;
  }
  if (!fallback.from) {
    return t('Translation files: {translation}', { translation: fallback.text });
  }
  const language = languages.value.find(language => language.id === fallback.from);
  return t('{language}: {translation}', { language: language?.displayName ?? fallback.from, translation: fallback.text });
}

function setFallbacks (value) {
  // An empty PHP array is a JSON array
  fallbacks.value = value && !Array.isArray(value) ? value : {};
}

// The translations loaded again, without the loading state: the fields can still be edited, and keep their changes (e.g.
// once a translation with AI is done)
function refreshSourceMessages () {
  const request = loadRequest;
  const refreshedCategory = category.value;
  const lastSave = store.state.lastSave;
  getAction('translations-admin/messages/get-translations', { category: refreshedCategory })
    .then((response) => {
      // Not after another load (it has the latest translations), or for another category
      if (request !== loadRequest || refreshedCategory !== category.value || isLoading.value) {
        return;
      }
      // Saved meanwhile: the response can have the translations from before the save, loaded again
      if (store.state.lastSave !== lastSave) {
        refreshSourceMessages();
        return;
      }
      store.dispatch('refreshSourceMessages', response.data.sourceMessages);
      setFallbacks(response.data.fallbacks);
    })
    .catch((error) => {
      // Like the response: not after another load, or for another category
      if (request !== loadRequest || refreshedCategory !== category.value || isLoading.value) {
        return;
      }
      showError(requestError(error, t('Translations could not be loaded')));
    });
}

watch(() => store.state.refreshRequest, refreshSourceMessages);

// After a save: a saved translation can be the fallback of another language (e.g. French for French (Canada))
function loadFallbacks () {
  const request = ++fallbacksRequest;
  const loadedCategory = category.value;
  getAction('translations-admin/messages/get-fallbacks', { category: loadedCategory })
    .then((response) => {
      if (request === fallbacksRequest && loadedCategory === category.value) {
        setFallbacks(response.data.fallbacks);
      }
    })
    .catch(() => {
      // Kept as they were: only a hint
    });
}

function loadColumns () {
  const localStorageColumns = readLocalStorage('admin-translations-columns');
  // Only the choices of the known columns: a column added since (e.g. Date Updated) has its default
  if (localStorageColumns && typeof localStorageColumns === 'object') {
    store.commit('setColumns', Object.fromEntries(Object.entries(store.state.columns).map(([key, column]) =>
      [key, { ...column, checked: typeof localStorageColumns[key]?.checked === 'boolean' ? localStorageColumns[key].checked : column.checked }])));
  }
  const localStoragePerPage = readLocalStorage('admin-translations-per-page');
  if (PER_PAGE_OPTIONS.includes(localStoragePerPage)) {
    store.commit('setPerPage', localStoragePerPage);
  }
}

// keepShown: the messages already shown stay (e.g. a translation just filled under the "Empty in" filter doesn't disappear
// when a translation with AI is done, or messages are added or deleted), until the search or the filters change
function filterSourceMessages ({ keepShown = false } = {}) {
  const shownIds = keepShown ? new Set(store.state.filteredSourceMessages.map(sourceMessage => sourceMessage.id)) : null;
  const searched = searchable(search.value).trim();
  let filtered = sourceMessages.value.filter((sourceMessage) => {
    if (searched === '' || sourceMessage.message == null) {
      return true;
    }
    for (const language of checkedLanguages.value) {
      const translation = sourceMessage.languages[language.id];
      if (translation && searchable(translation).includes(searched)) {
        return true;
      }
    }
    return searchable(sourceMessage.message).includes(searched);
  });
  if (emptyMessages.value) {
    // Empty in one of the displayed languages, or in one language (even when its column is hidden)
    const languageIds = emptyMessages.value === true ? checkedLanguages.value.map(language => language.id) : [emptyMessages.value];
    filtered = filtered.filter(sourceMessage => shownIds?.has(sourceMessage.id) || languageIds.some(id => isBlank(sourceMessage.languages[id])));
  }
  store.commit('setFilteredSourceMessages', filtered);
}

// Like the server, a blank translation is empty, but the other ones are saved as is (e.g. with a trailing space). The line
// breaks are compared as \n: the textareas always give them as \n, even when they were saved as \r\n.
function normalizeStringValue (value) {
  return isBlank(value) ? '' : value.replace(/\r\n?/g, '\n');
}

// Whether a translation is different from the saved one
function isChanged (sourceMessage, language) {
  const originalSourceMessage = originalSourceMessagesById.value.get(sourceMessage.id);
  const originalValue = normalizeStringValue(originalSourceMessage.languages[language.id]);
  const newValue = normalizeStringValue(sourceMessage.languages[language.id]);
  return originalValue !== newValue;
}

function change (sourceMessage, language) {
  if (isChanged(sourceMessage, language)) {
    store.dispatch('updateModifiedMessages', {
      ...modifiedMessages.value,
      [language.id]: {
        ...modifiedMessages.value[language.id],
        [sourceMessage.id]: sourceMessage.languages[language.id] || ''
      }
    });
  } else {
    store.dispatch('forgetModifiedMessages', { sourceMessageIds: [sourceMessage.id], languageId: language.id });
  }
}

// The sort of a column, announced by screen readers
function ariaSort (property) {
  if (sortProperty.value !== property) {
    return null;
  }
  return sortDirection.value === 'asc' ? 'ascending' : 'descending';
}

function changeSort (property) {
  if (sortProperty.value !== property) {
    store.commit('setSortProperty', property);
    store.commit('setSortDirection', 'asc');
  } else {
    store.commit('setSortDirection', sortDirection.value === 'asc' ? 'desc' : 'asc');
  }
  store.commit('setPage', 1);
}

// Selects the displayed messages (keeping the ones of other pages), or clears the whole selection when some are selected
function toggleCheckedSourceMessages () {
  const displayedIds = displayedSourceMessages.value.map(sourceMessage => sourceMessage.id);
  const displayed = new Set(displayedIds);
  const others = checkedSourceMessages.value.filter(id => !displayed.has(id));
  store.commit('setCheckedSourceMessages', ariaChecked.value === 'false' ? [...others, ...displayedIds] : []);
  // The click already toggled the input: when the state doesn't change (e.g. from some messages to none, still unchecked),
  // Vue doesn't update it, so it's set again
  nextTick(syncSelectAllCheckbox);
}

// The whole cell of a checkbox can be clicked (the checkbox is small): the click is passed to the checkbox, with Shift to
// select a range
function onCheckboxCellClick (event) {
  const input = event.currentTarget.querySelector('input[type=checkbox]');
  if (!input || event.target === input || event.target.closest('label')) {
    return;
  }
  input.dispatchEvent(new MouseEvent('click', {
    bubbles: true,
    cancelable: true,
    shiftKey: event.shiftKey,
    ctrlKey: event.ctrlKey,
    metaKey: event.metaKey,
    altKey: event.altKey,
  }));
}

// Sets the state of the select all checkbox from the selection
function syncSelectAllCheckbox () {
  const component = selectAllCheckbox.value;
  if (!component) {
    return;
  }
  const checked = ariaChecked.value === 'true';
  const indeterminate = ariaChecked.value === 'mixed';
  component.checked = checked;
  component.indeterminate = indeterminate;
  const input = component.querySelector('input');
  if (input) {
    input.checked = checked;
    input.indeterminate = indeterminate;
  }
}

function getNumberOfLines (str) {
  return (str ?? '').split(/\r\n|\r|\n/).length;
}

// Selects the messages between the last checked one and this one with Shift
function onSourceMessageCheckboxClick (event) {
  const checkboxes = Array.from(translateTable.value.querySelectorAll('.source-message-checkbox'));
  const checkbox = event.target;
  // The click already changed the checkbox: the state the range gets
  const checked = checkbox.checked;
  // From the last checkbox clicked without Shift, or else from the first checked one
  let rangeStart = null;
  if (lastCheckbox !== null && lastCheckbox !== checkbox && checkboxes.includes(lastCheckbox)) {
    rangeStart = lastCheckbox;
  } else if (checked) {
    rangeStart = checkboxes.find(c => c.checked && c !== checkbox) ?? null;
  }

  if (event.shiftKey && rangeStart !== null) {
    const checkboxIndex = checkboxes.indexOf(checkbox);
    const rangeStartIndex = checkboxes.indexOf(rangeStart);
    const range = displayedSourceMessages.value
      .slice(Math.min(checkboxIndex, rangeStartIndex), Math.max(checkboxIndex, rangeStartIndex) + 1)
      .map(sourceMessage => sourceMessage.id);
    // After setChecked(), which handles the same click. The other selected messages are kept (e.g. of another page).
    setTimeout(() => {
      const rangeIds = new Set(range);
      const others = checkedSourceMessages.value.filter(id => !rangeIds.has(id));
      checkedSourceMessages.value = checked ? [...others, ...range] : others;
    });
  }

  if (!event.shiftKey) {
    lastCheckbox = checkbox;
  }
}

// The icon of a sortable column: the direction when it's sorted by it
function sortIcon (property) {
  if (sortProperty.value !== property) {
    return 'arrow-up-arrow-down';
  }
  return sortDirection.value === 'asc' ? 'arrow-up' : 'arrow-down';
}

// The column of the language of the "Empty in …" filter (e.g. from the widget), to fill its translations: the first
// languages are shown by default
function showFilteredLanguage () {
  const id = emptyMessages.value;
  if (typeof id !== 'string' || !store.state.languages.some(language => language.id === id && !language.checked)) {
    return;
  }
  store.dispatch('updateLanguages', store.state.languages.map(language => language.id === id ? { ...language, checked: true } : language));
}
watch(emptyMessages, showFilteredLanguage);

// Keeps the search and filters when messages are loaded, added or deleted
watch(sourceMessages, () => filterSourceMessages({ keepShown: true }));
watch([search, emptyMessages], () => {
  filterSourceMessages();
  store.commit('setPage', 1);
});
watch(languages, () => filterSourceMessages(), { deep: true });
// The actions apply to the selected messages of every page (the footer tells how many), but not to the ones hidden by the
// search and filters, or deleted
watch(filteredSourceMessages, (filtered) => {
  const filteredIds = new Set(filtered.map(sourceMessage => sourceMessage.id));
  const checked = checkedSourceMessages.value.filter(id => filteredIds.has(id));
  if (checked.length < checkedSourceMessages.value.length) {
    store.commit('setCheckedSourceMessages', checked);
  }
});
watch(ariaChecked, () => nextTick(syncSelectAllCheckbox));
watch(category, changeCategory);
// Back to the top of the list, like the pagination of the element indexes
watch(page, () => {
  // Not while typing a search or choosing a filter: the page goes back to the first one, and the field would move
  if (document.activeElement?.closest?.('.translations-toolbar')) {
    return;
  }
  translateTable.value?.closest('.translations-list')?.scrollIntoView?.({ block: 'start' });
});

// The saved translations and the number of loads when they were sent
function onTranslationsSaved ({ messages: savedMessages, loadCount }) {
  // Loaded again during the request (e.g. after leaving the category and coming back): the loaded values can be the ones
  // before the save
  const reloaded = loadCount !== store.state.loadCount;
  // Like the dates of the database (UTC)
  const now = new Date().toISOString().slice(0, 19).replace('T', ' ');

  // Only the sent translations are saved, the ones changed during the request stay modified
  for (const sourceMessage of sourceMessages.value) {
    for (const languageId in savedMessages) {
      if (sourceMessage.id in savedMessages[languageId]) {
        const savedTranslation = savedMessages[languageId][sourceMessage.id];
        if (reloaded && !(sourceMessage.id in (modifiedMessages.value[languageId] ?? {}))) {
          sourceMessage.languages[languageId] = savedTranslation;
        }
        originalSourceMessagesById.value.get(sourceMessage.id).languages[languageId] = savedTranslation;
        sourceMessage.dateUpdated = now;
        originalSourceMessagesById.value.get(sourceMessage.id).dateUpdated = now;
        change(sourceMessage, { id: languageId });
      }
    }
  }
  loadFallbacks();
}

// Synchronously: each save is handled, even two in a row
watch(() => store.state.lastSave, (save) => save && onTranslationsSaved(save), { flush: 'sync' });
onBeforeUnmount(() => {
  // A load still running is ignored: the store is the next page's (e.g. after Back, the page is created again)
  loadRequest++;
  fallbacksRequest++;
});

// After the watchers: the change of category loads the messages
store.commit('setCategory', props.currentCategory);
</script>

<style scoped>
.translations-list--busy {
  opacity: 0.6;
  pointer-events: none;
}

.translations-list__state {
  display: flex;
  justify-content: center;
  padding: var(--c-spacing-xl);
}

.translations-list__failed {
  flex-direction: column;
  align-items: center;
  gap: var(--c-spacing-md);
}

.translations-list__scroller {
  overflow-x: auto;
  /* The widths of the columns depend on the width of the list (cqw) */
  container-type: inline-size;
}

.translate-table {
  /* The width of the table */
  --table-width: max(100cqw, var(--translate-table-min-width));
  /* The dates get narrower first (from 12rem to 7rem, on two lines), when the key and languages would have less than 14rem */
  --date-width: clamp(7rem, calc((var(--table-width) - 2.5rem - var(--text-columns) * 14rem) / var(--date-columns-divisor)), 12rem);
  width: 100%;
  min-width: var(--translate-table-min-width);
  /* The languages share the width equally */
  table-layout: fixed;
}

.translate-table th.cp-table-cell--select {
  width: 2.5rem;
}

/* About the width of a language, a bit narrower: the languages have the room of their label (e.g. "fr") */
.translate-table th.key-column {
  width: calc((var(--table-width) - 2.5rem - var(--date-columns) * var(--date-width) - (var(--text-columns) - 1) * 2rem) / var(--text-columns));
}

.translate-table th.language-column {
  width: auto;
}

.translate-table th.date-column {
  /* The date and the time (e.g. Dec 1, 2026, 5:30 PM), cut when the list is narrow */
  width: var(--date-width);
  white-space: normal;
}

.translate-table .cp-table-cell--select {
  cursor: pointer;
}

.translate-table .cp-table-cell--select craft-checkbox {
  min-width: 1rem;
}

.translate-table thead th {
  vertical-align: middle;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.translate-table tbody td {
  vertical-align: top;
}

/* On the first line of the fields' text (Craft pads the `pre` of the key like the fields) */
.translate-table tbody td.cp-table-cell--select,
.translate-table tbody td.date-column {
  padding-block: var(--_input-padding-block);
}

.translate-table tbody td.key-cell {
  padding: 0 !important;
}

.translate-table tbody tr:hover td {
  background-color: var(--c-color-fill-quiet);
}

.sort-button {
  display: inline-flex;
  align-items: center;
  gap: 2px;
  max-width: 100%;
  padding: 0;
  border: 0;
  background: none;
  color: inherit;
  font: inherit;
  font-weight: 700;
  cursor: pointer;
}

.orderable:not(.ordered) .sort-button craft-icon {
  opacity: 0.4;
}

.sort-button:hover craft-icon {
  opacity: 1;
}

.key-cell {
  white-space: normal;
}

.key-cell pre {
  margin: 0;
  background: none;
  font-family: inherit;
  font-size: inherit;
  line-height: 1.5;
  white-space: pre-wrap;
  word-break: break-word;
  user-select: text;
}

.translation-cell {
  position: relative;
  padding: 0 !important;
  white-space: normal;
}

.translation-cell,
.translate-table thead th.language-column,
.translate-table thead th.date-column {
  border-inline-start: 1px solid var(--c-color-border-quiet);
}

.translation-cell craft-textarea {
  display: block;
  width: 100%;
}

.translation-cell textarea {
  /* Not wider than the column, even with a long text without spaces (e.g. a URL): it wraps */
  box-sizing: border-box;
  width: 100%;
  max-width: 100%;
  overflow-wrap: anywhere;
  resize: none;
  min-height: 0;
  line-height: 1.5;
  /* The room of the language label */
  padding-inline-end: 2.5rem;
}

/* The language of the field, in its top right corner (like the previous versions) */
.language-label {
  position: absolute;
  inset-block-start: 6px;
  inset-inline-end: 8px;
  padding: 0 5px;
  border-radius: var(--c-radius-sm);
  background-color: var(--c-color-fill-quiet);
  color: var(--c-text-quiet);
  font-size: 11px;
  line-height: 16px;
  pointer-events: none;
}

.translation-cell.modified {
  box-shadow: inset 3px 0 0 var(--c-color-accent-border-normal);
}

/* What an empty translation falls back to on the site */
.translation-cell textarea::placeholder {
  font-style: italic;
}

/* Like Craft's field warnings */
.icu-warning {
  display: flex;
  gap: var(--c-spacing-xs);
  margin: 0;
  padding: var(--c-spacing-xs) var(--c-spacing-sm) var(--c-spacing-sm);
  color: var(--c-color-warning-on-quiet, var(--c-text-quiet));
  font-size: 12px;
  line-height: 1.4;
}

/* Under the key, without the padding of the fields */
.icu-warning--key {
  padding: var(--c-spacing-xs) 0 0;
}

.icu-warning craft-icon {
  flex: none;
  margin-block-start: 2px;
}

.translation-cell.modified .language-label {
  background-color: var(--c-color-accent-fill-quiet);
  color: var(--c-color-accent-on-quiet);
}

.date-column {
  line-height: 1.5;
}

/* On one line, cut with an ellipsis when the column is narrow (the full date is in the title) */
.translate-table tbody td.date-column {
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

tr.sel td,
tr.sel:hover td {
  background-color: var(--c-color-accent-fill-quiet);
}

.cell-label,
.mobile-only {
  display: none;
}

.mobile-only-inline {
  display: none;
}

@media (max-width: 767px) {
  /* One message per card: no horizontal scroll */
  .translate-table {
    min-width: 0;
  }

  /* Only the "Select all" checkbox of the header */
  .translate-table thead,
  .translate-table thead tr {
    display: block;
  }

  .translate-table thead th:not(.checkbox-cell) {
    display: none;
  }

  .translate-table thead .checkbox-cell {
    display: flex;
    flex-direction: row-reverse;
    justify-content: flex-end;
    align-items: center;
    gap: var(--c-spacing-sm);
    width: 100%;
  }

  .translate-table,
  .translate-table tbody,
  .translate-table tr,
  .translate-table td {
    display: block;
    width: 100%;
    max-width: none;
    height: auto;
    overflow: visible;
    white-space: normal;
  }

  .translate-table .translation-cell {
    padding-inline: var(--c-spacing-md) !important;
    padding-block: var(--c-spacing-xs) !important;
    border-inline-start: 0;
  }

  .key-cell .cell-label {
    padding-inline: var(--_input-padding-inline);
    padding-block-start: var(--c-spacing-sm);
  }

  .language-label {
    inset-block-start: calc(var(--c-spacing-xs) + 6px);
    inset-inline-end: calc(var(--c-spacing-md) + 8px);
  }

  .translation-cell .cell-label + craft-textarea ~ .language-label {
    display: none;
  }

  .translation-cell craft-textarea {
    border: 1px solid var(--c-color-border-quiet);
    border-radius: var(--c-radius-sm);
  }

  .translate-table tr {
    padding-block: var(--c-spacing-sm);
  }

  .mobile-only {
    display: block;
  }

  .mobile-only-inline {
    display: inline;
  }

  .cell-label {
    font-weight: 600;
    margin-block-end: 4px;
  }
}
</style>
