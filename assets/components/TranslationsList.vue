<template>
  <div class="translations-list" :class="{'translations-list--busy': isLoading || isAdding || isDeleting}">
    <div v-if="isLoading && sourceMessages.length === 0" class="translations-list__state">
      <craft-spinner></craft-spinner>
    </div>
    <craft-empty v-else-if="!isLoading && displayedSourceMessages.length === 0"
                 :label="loadFailed ? t('Translations could not be loaded') : sourceMessages.length === 0 ? t('No translations yet.') : t('No translations match the search and filters.')"></craft-empty>
    <div v-else class="translations-list__scroller">
      <table class="cp-table cp-table--editable translate-table" ref="translateTable">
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
          <th v-if="columns['dateCreated'].checked"
              class="cp-table-cell cp-table-cell--header orderable date-column thin" :class="{'ordered': sortProperty === 'dateCreated'}"
              scope="col" :aria-sort="ariaSort('dateCreated')">
            <button type="button" class="sort-button" @click="changeSort('dateCreated')">
              {{ t('Date Created') }}&nbsp;<craft-icon appearance="plain" :name="sortIcon('dateCreated')"></craft-icon>
            </button>
          </th>
        </tr>
        </thead>
        <tbody>
        <tr v-for="sourceMessage in displayedSourceMessages" v-bind:key="sourceMessage.id"
            class="cp-table-row" :class="{'sel': checkedSourceMessages.includes(sourceMessage.id)}">
          <td class="cp-table-cell cp-table-cell--select checkbox-cell thin" @click="onCheckboxCellClick">
            <!-- Without a label: the input is named by its own (a label of the component would be added to its name) -->
            <craft-checkbox>
              <input :id="'source-message-' + sourceMessage.id"
                     type="checkbox"
                     slot="input"
                     class="form-control source-message-checkbox"
                     :value="sourceMessage.id"
                     :aria-labelledby="'source-message-label-' + sourceMessage.id + ' source-message-key-' + sourceMessage.id"
                     v-model="checkedSourceMessages"
                     @click="onSourceMessageCheckboxClick">
              <span :id="'source-message-label-' + sourceMessage.id" class="sr-only">{{ t('Select') }}</span>
            </craft-checkbox>
          </td>

          <td class="cp-table-cell key-cell">
            <div class="mobile-only cell-label">{{ t('Key') }}</div>
            <pre :id="'source-message-key-' + sourceMessage.id">{{ sourceMessage.message }}</pre>
          </td>

          <td v-for="language in checkedLanguages" v-bind:key="language.id"
              class="cp-table-cell translation-cell"
              :class="{'modified': sourceMessage.id in (modifiedMessages[language.id] ?? {})}">
            <div class="mobile-only cell-label">
              <span>{{ language.displayName }}</span>
              <span class="text-quiet" v-if="language.nativeName"> – {{ language.nativeName }}</span>
            </div>
            <craft-textarea :readonly="!savePermission || null"
                            :rows="getNumberOfLines(sourceMessage.languages[language.id])">
              <!-- Not keyup: the translations can be changed without the keyboard (e.g. pasted with the mouse or corrected by the spell checker) -->
              <!-- Named by the language and the key -->
              <textarea slot="input"
                        class="form-control"
                        :aria-labelledby="'language-header-' + language.id + ' source-message-key-' + sourceMessage.id"
                        v-model="sourceMessage.languages[language.id]"
                        @input="change(sourceMessage, language)"
                        :readonly="!savePermission"
                        :rows="getNumberOfLines(sourceMessage.languages[language.id])"
                        autocomplete="off"></textarea>
            </craft-textarea>
            <!-- Only visual: the field is named by its column -->
            <span class="language-label" aria-hidden="true">{{ language.id }}</span>
          </td>

          <td v-if="columns['dateCreated'].checked" class="cp-table-cell date-column thin">
            <span class="mobile-only-inline">{{ t('Date Created') }}: </span>
            <time :datetime="sourceMessage.dateCreated" :title="formatDbDate(sourceMessage.dateCreated, true)">{{ formatDbDate(sourceMessage.dateCreated) }}</time>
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
import { showError, showNotice } from '@craftcms/cp';
import { formatDbDate, getAction, readLocalStorage, searchable, useCraft } from '../helpers';
import { takeKeptChanges } from '../store/TranslationsStore';

const props = defineProps({
  currentCategory: String,
  savePermission: Boolean,
});

const store = useStore();
const { emitter, t } = useCraft();

const translateTable = ref(null);
const selectAllCheckbox = ref(null);
let lastCheckbox = null;
// Identifies the last load, the responses of the previous ones are ignored (e.g. after changing category)
let loadRequest = 0;
// The last load failed: the list isn't the category's
const loadFailed = ref(false);

const isLoading = computed(() => store.state.isLoading);
const isAdding = computed(() => store.state.isAdding);
const isDeleting = computed(() => store.state.isDeleting);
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
const displayedSourceMessages = computed(() => store.getters.displayedSourceMessages);
const checkedSourceMessages = computed({
  get: () => store.state.checkedSourceMessages,
  set: value => store.commit('setCheckedSourceMessages', value),
});
const checkedLanguages = computed(() => languages.value.filter(lang => lang.checked === true));
// The saved translations, indexed by source message ID
const originalSourceMessagesById = computed(() => new Map(store.state.originalSourceMessages.map(sourceMessage => [sourceMessage.id, sourceMessage])));

const ariaChecked = computed(() => {
  if (checkedSourceMessages.value.length === 0) {
    return 'false';
  }
  return displayedSourceMessages.value.every(sourceMessage => checkedSourceMessages.value.includes(sourceMessage.id))
    ? 'true'
    : 'mixed';
});

function changeCategory () {
  store.commit('setLanguages', []);
  store.dispatch('updateSourceMessages', []);
  store.commit('setFilteredSourceMessages', []);
  store.commit('setEmptyMessages', false);
  store.commit('setCheckedSourceMessages', []);
  store.commit('setPage', 1);
  store.dispatch('updateModifiedMessages', {});
  loadSourceMessages();
  loadColumns();
}

function loadSourceMessages () {
  const request = ++loadRequest;
  store.commit('setIsLoading', true);
  loadFailed.value = false;

  getAction('translations-admin/messages/get-translations', { category: category.value })
    .then((response) => {
      if (request !== loadRequest) {
        return;
      }
      // The columns chosen before, or the first 5 languages
      const localStorageLanguages = readLocalStorage('admin-translations-languages');
      const loadedLanguages = response.data.languages.map((language, index) => {
        const localStorageLanguage = localStorageLanguages?.find?.(o => o.id === language.id);
        return { ...language, checked: localStorageLanguage ? localStorageLanguage.checked : index < 5 };
      });
      store.dispatch('updateLanguages', loadedLanguages);
      store.dispatch('loadSourceMessages', response.data.sourceMessages);
      restoreKeptChanges();
    })
    .catch(() => {
      if (request === loadRequest) {
        loadFailed.value = true;
        showError(t('Translations could not be loaded'));
      }
    })
    .finally(() => {
      if (request === loadRequest) {
        store.commit('setIsLoading', false);
      }
    });
}

// The unsaved changes of the category that couldn't stay on the page (see keepChanges())
function restoreKeptChanges () {
  const kept = takeKeptChanges(category.value);
  if (!kept) {
    return;
  }
  const byId = new Map(sourceMessages.value.map(sourceMessage => [sourceMessage.id, sourceMessage]));
  let restored = 0;
  for (const [languageId, translations] of Object.entries(kept)) {
    for (const [sourceMessageId, translation] of Object.entries(translations)) {
      const sourceMessage = byId.get(Number(sourceMessageId));
      // Not the messages deleted meanwhile, nor the languages without a site anymore, nor the ones changed again since
      if (!sourceMessage || !(languageId in sourceMessage.languages) || sourceMessageId in (modifiedMessages.value[languageId] ?? {})) {
        continue;
      }
      sourceMessage.languages[languageId] = translation;
      change(sourceMessage, { id: languageId });
      if (isChanged(sourceMessage, { id: languageId })) {
        restored++;
      }
    }
  }
  if (restored > 0) {
    showNotice(t('Your unsaved changes were restored.'));
  }
}

function loadColumns () {
  const localStorageColumns = readLocalStorage('admin-translations-columns');
  if (localStorageColumns) {
    store.commit('setColumns', localStorageColumns);
  }
}

function filterSourceMessages () {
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
    filtered = filtered.filter(sourceMessage => languageIds.some(id => (sourceMessage.languages[id] ?? '').trim() === ''));
  }
  store.commit('setFilteredSourceMessages', filtered);
}

// Like the server, a blank translation is empty, but the other ones are saved as is (e.g. with a trailing space). The line
// breaks are compared as \n: the textareas always give them as \n, even when they were saved as \r\n.
function normalizeStringValue (value) {
  return (value ?? '').trim() === '' ? '' : value.replace(/\r\n?/g, '\n');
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

// Selects the displayed messages, or clears the selection
function toggleCheckedSourceMessages () {
  const checked = checkedSourceMessages.value.length === 0 ? displayedSourceMessages.value.map(sourceMessage => sourceMessage.id) : [];
  store.commit('setCheckedSourceMessages', checked);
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
  // The click already changed the checkbox: the other checked ones are the ones checked before
  const checkedCheckboxes = checkboxes.filter(c => c.checked && c !== checkbox);
  const checkboxIndex = checkboxes.indexOf(checkbox);
  const firstCheckbox = checkedCheckboxes[0];
  let rangeStart = null;
  if (lastCheckbox !== null && lastCheckbox !== checkbox && checkedCheckboxes.includes(lastCheckbox)) {
    rangeStart = lastCheckbox;
  } else if (firstCheckbox !== undefined) {
    rangeStart = firstCheckbox;
  }

  if (event.shiftKey && rangeStart !== null) {
    const rangeStartIndex = checkboxes.indexOf(rangeStart);
    const min = Math.min(checkboxIndex, rangeStartIndex);
    const max = Math.max(checkboxIndex, rangeStartIndex);
    const checked = [];
    for (let i = min; i <= max; i++) {
      checked.push(displayedSourceMessages.value[i].id);
    }
    // After v-model, which handles the same click
    setTimeout(() => {
      checkedSourceMessages.value = checked;
    });
  }

  if (!event.shiftKey) {
    lastCheckbox = checkbox.checked ? checkbox : null;
  }
}

// The icon of a sortable column: the direction when it's sorted by it
function sortIcon (property) {
  if (sortProperty.value !== property) {
    return 'arrow-up-arrow-down';
  }
  return sortDirection.value === 'asc' ? 'arrow-up' : 'arrow-down';
}

// Keeps the search and filters when messages are loaded, added or deleted
watch(sourceMessages, filterSourceMessages);
watch([search, emptyMessages], () => {
  filterSourceMessages();
  store.commit('setPage', 1);
});
watch(languages, filterSourceMessages, { deep: true });
// The actions only apply to the selected messages that are displayed, not to the ones of other pages or hidden by the search
// and filters, which the user can't see
watch(displayedSourceMessages, (displayed) => {
  const displayedIds = new Set(displayed.map(sourceMessage => sourceMessage.id));
  const checked = checkedSourceMessages.value.filter(id => displayedIds.has(id));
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

  // Only the sent translations are saved, the ones changed during the request stay modified
  for (const sourceMessage of sourceMessages.value) {
    for (const languageId in savedMessages) {
      if (sourceMessage.id in savedMessages[languageId]) {
        const savedTranslation = savedMessages[languageId][sourceMessage.id];
        if (reloaded && !(sourceMessage.id in (modifiedMessages.value[languageId] ?? {}))) {
          sourceMessage.languages[languageId] = savedTranslation;
        }
        originalSourceMessagesById.value.get(sourceMessage.id).languages[languageId] = savedTranslation;
        change(sourceMessage, { id: languageId });
      }
    }
  }
}

emitter.on('translations-saved', onTranslationsSaved);
emitter.on('restore-kept-changes', restoreKeptChanges);
onBeforeUnmount(() => {
  emitter.off('translations-saved', onTranslationsSaved);
  emitter.off('restore-kept-changes', restoreKeptChanges);
  // A load still running is ignored: the store is the next page's (e.g. after Back, the page is created again)
  loadRequest++;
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

.translations-list__scroller {
  overflow-x: auto;
}

.translate-table {
  width: 100%;
  /* The languages share the width equally */
  table-layout: fixed;
}

.translate-table th.cp-table-cell--select {
  width: 3rem;
}

.translate-table th.key-column {
  width: 24%;
}

.translate-table th.language-column {
  width: auto;
}

.translate-table th.date-column {
  width: 8.5rem;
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

.translation-cell.modified .language-label {
  background-color: var(--c-color-accent-fill-quiet);
  color: var(--c-color-accent-on-quiet);
}

.date-column {
  white-space: nowrap;
  line-height: 1.5;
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
