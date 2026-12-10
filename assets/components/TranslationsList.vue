<template>
  <div class="elements" :class="{'busy': isBusy}" :aria-busy="isBusy ? 'true' : null">
    <!-- Announced by the screen readers -->
    <div class="visually-hidden" role="status">{{ isLoading ? t('Loading translations') : '' }}</div>
    <div class="tableview tablepane">
      <table class="data fullwidth translate-table"
             ref="translateTable">
        <thead>
        <tr>
          <th class="checkbox-cell selectallcontainer" role="checkbox" tabindex="0"
              :aria-checked="ariaChecked" :aria-label="t('Select all')" style="width: 4%" @click="toggleCheckedSourceMessages()"
              @keydown.space.prevent="toggleCheckedSourceMessages()"
              @keydown.enter.prevent="toggleCheckedSourceMessages()">
            <div class="checkbox"
                 :class="{'checked': ariaChecked === 'true', 'indeterminate': ariaChecked === 'mixed'}"></div>
          </th>
          <th class="orderable" :class="[{'ordered': sortProperty === 'message'}, sortDirection]"
              :aria-sort="ariaSort('message')">
            <button type="button" @click="changeSort('message')">{{ t('Key') }}</button>
          </th>
          <th v-for="language in checkedLanguages" v-bind:key="language.id" :id="'language-header-' + language.id">
            <span>{{ language.displayName }}</span>
            <span class="light" v-if="language.nativeName"> – {{ language.nativeName }}</span>
          </th>
          <th v-for="column in checkedColumns" :key="column.key"
              class="orderable date-column" :class="[{'ordered': sortProperty === column.key}, sortDirection]"
              :aria-sort="ariaSort(column.key)">
            <button type="button" @click="changeSort(column.key)">
              {{ t(column.name) }}
            </button>
          </th>
        </tr>
        <!-- Once the whole page is selected, the results of the other pages can be selected -->
        <tr v-if="selectionBanner" class="select-all-banner">
          <td :colspan="columnCount">
            <span>{{ selectionBanner }}</span>
            <button v-if="allFilteredSelected" type="button" class="btn small clear-all-btn" @click="clearSelection()">
              {{ t('Clear selection') }}
            </button>
            <button v-else type="button" class="btn small select-all-results-btn" @click="selectAllResults()">
              {{ selectAllResultsLabel }}
            </button>
          </td>
        </tr>
        </thead>
        <tbody>
        <tr v-for="sourceMessage in displayedSourceMessages" v-bind:key="sourceMessage.id"
            :class="{'sel': checkedIds.has(sourceMessage.id)}">
          <td class="checkbox-cell">
            <input :id="'source-message-' + sourceMessage.id"
                   type="checkbox"
                   class="checkbox source-message-checkbox"
                   :title="t('Select')"
                   :value="sourceMessage.id"
                   :aria-labelledby="'source-message-label-' + sourceMessage.id + ' source-message-key-' + sourceMessage.id"
                   :checked="checkedIds.has(sourceMessage.id)"
                   @change="setChecked(sourceMessage.id, $event.target.checked)">
            <label :id="'source-message-label-' + sourceMessage.id"
                   :for="'source-message-' + sourceMessage.id"
                   @click="onSourceMessageCheckboxClick"><span class="visually-hidden">{{ t('Select') }}</span></label>
          </td>

          <td>
            <div class="mobile-only cell-label">{{ t('Key') }}</div>
            <pre :id="'source-message-key-' + sourceMessage.id">{{ sourceMessage.message }}</pre>
            <!-- The message of the templates is broken: fixed there, its translations can still be correct -->
            <IcuWarning v-if="keyWarnings.has(sourceMessage.id)" class="icu-warning--key">{{ keyWarnings.get(sourceMessage.id) }}</IcuWarning>
          </td>

          <td v-for="language in checkedLanguages" v-bind:key="language.id"
              :class="{'modified': sourceMessage.id in (modifiedMessages[language.id] ?? {}), 'has-warning': icuWarnings.has(`${sourceMessage.id}-${language.id}`)}">
            <div class="mobile-only cell-label">
              <span>{{ language.displayName }}</span>
              <span class="light" v-if="language.nativeName"> – {{ language.nativeName }}</span>
            </div>
            <div class="message-text">
              <!-- Not keyup: the translations can be changed without the keyboard (e.g. pasted with the mouse or corrected by the spell checker) -->
              <!-- Named by the language and the key: the language badge is only visual -->
              <textarea class="text nicetext fullwidth"
                        :aria-labelledby="'language-header-' + language.id + ' source-message-key-' + sourceMessage.id"
                        v-model="sourceMessage.languages[language.id]"
                        @input="change(sourceMessage, language)"
                        :readonly="!savePermission || language.editable === false || isLoading"
                        :rows="getNumberOfLines(sourceMessage.languages[language.id])"
                        :aria-describedby="icuWarnings.has(`${sourceMessage.id}-${language.id}`) ? `icu-warning-${sourceMessage.id}-${language.id}` : null"
                        autocomplete="off"></textarea>
              <div class="language-label" aria-hidden="true">{{ language.id }}</div>
            </div>
            <!-- Its placeholders don't match the message's, or its syntax is invalid: the values wouldn't be shown -->
            <IcuWarning v-if="icuWarnings.has(`${sourceMessage.id}-${language.id}`)" :id="`icu-warning-${sourceMessage.id}-${language.id}`">
              {{ icuWarnings.get(`${sourceMessage.id}-${language.id}`) }}
            </IcuWarning>
          </td>

          <td v-for="column in checkedColumns" :key="column.key" class="date-column-cell">
            <span class="mobile-only-inline">{{ t(column.name) }}: </span>
            <time :datetime="sourceMessage[column.key]" :title="sourceMessage[column.key] ? `${sourceMessage[column.key]} UTC` : null">{{ formatDbDate(craft, sourceMessage[column.key]) }}</time>
          </td>
        </tr>
        </tbody>
      </table>
    </div>
  </div>
</template>

<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { useStore } from 'vuex';
import { formatDbDate, isBlank, readLocalStorage, searchable, useCraft } from '../helpers';
import { icuProblems, icuProblemText, keyIcuProblemText } from '../icu';
import { PER_PAGE_OPTIONS } from '../store/TranslationsStore';
import IcuWarning from './IcuWarning.vue';

const props = defineProps({
  currentCategory: String,
  savePermission: Boolean,
});

const store = useStore();
const { craft, emitter, t } = useCraft();

const translateTable = ref(null);
let lastCheckbox = null;
// Identifies the last load, the responses of the previous ones are ignored (e.g. after changing category)
let loadRequest = 0;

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
const filteredSourceMessages = computed(() => store.state.filteredSourceMessages);
const checkedSourceMessages = computed({
  get: () => store.state.checkedSourceMessages,
  set: value => store.commit('setCheckedSourceMessages', value),
});
// For the rows: looked up in a set, since every row is checked again when the list renders (e.g. on each key typed), and
// the selection can have every result of the category
const checkedIds = computed(() => new Set(checkedSourceMessages.value));

function setChecked (id, checked) {
  if (checked && !checkedIds.value.has(id)) {
    checkedSourceMessages.value = [...checkedSourceMessages.value, id];
  } else if (!checked && checkedIds.value.has(id)) {
    checkedSourceMessages.value = checkedSourceMessages.value.filter(checkedId => checkedId !== id);
  }
}
const checkedLanguages = computed(() => languages.value.filter(lang => lang.checked === true));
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
// The checkbox, the key, the languages and the dates
const columnCount = computed(() => 2 + checkedLanguages.value.length + checkedColumns.value.length);

// The problems of the placeholders of the displayed translations, by "<source message ID>-<language ID>": a text for each
// field
const icuWarnings = computed(() => {
  const warnings = new Map();
  for (const sourceMessage of displayedSourceMessages.value) {
    for (const language of checkedLanguages.value) {
      const problems = icuProblems(sourceMessage.message, sourceMessage.languages[language.id]);
      if (problems.length > 0) {
        warnings.set(`${sourceMessage.id}-${language.id}`, problems.map(problem => icuProblemText(t, problem)).join(' '));
      }
    }
  }
  return warnings;
});

// The displayed messages with an error, by source message ID
const keyWarnings = computed(() => {
  const warnings = new Map();
  for (const sourceMessage of displayedSourceMessages.value) {
    const warning = keyIcuProblemText(t, sourceMessage.message ?? '');
    if (warning) {
      warnings.set(sourceMessage.id, warning);
    }
  }
  return warnings;
});

function selectAllResults () {
  store.commit('setCheckedSourceMessages', filteredSourceMessages.value.map(sourceMessage => sourceMessage.id));
}

function clearSelection () {
  store.commit('setCheckedSourceMessages', []);
}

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

  craft.sendActionRequest('GET', 'translations-admin/messages/get-translations', { params: { category: category.value } })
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
    })
    .catch(() => {
      if (request === loadRequest) {
        craft.cp.displayError(t('Translations could not be loaded'));
      }
    })
    .finally(() => {
      if (request === loadRequest) {
        store.commit('setIsLoading', false);
      }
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
    filtered = filtered.filter(sourceMessage => languageIds.some(id => isBlank(sourceMessage.languages[id])));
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
  const direction = sortProperty.value === property && sortDirection.value === 'asc' ? 'desc' : 'asc';
  store.commit('setSort', { property, direction });
  store.commit('setPage', 1);
}

// Selects the displayed messages (keeping the ones of other pages), or clears the whole selection when some are selected
function toggleCheckedSourceMessages () {
  const displayedIds = displayedSourceMessages.value.map(sourceMessage => sourceMessage.id);
  const displayed = new Set(displayedIds);
  const others = checkedSourceMessages.value.filter(id => !displayed.has(id));
  store.commit('setCheckedSourceMessages', ariaChecked.value === 'false' ? [...others, ...displayedIds] : []);
}

function getNumberOfLines (str) {
  return (str ?? '').split(/\r\n|\r|\n/).length;
}

// Selects the messages between the last checked one and this one with Shift
function onSourceMessageCheckboxClick (event) {
  const checkboxes = Array.from(translateTable.value.querySelectorAll('.source-message-checkbox'));
  const checkbox = event.target.closest('label').previousElementSibling;
  // The click on the label changes the checkbox after this: the state the range gets
  const checked = !checkbox.checked;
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
    // After the checkbox handles the same click. The other selected messages are kept (e.g. of another page).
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

// Keeps the search and filters when messages are loaded, added or deleted
watch(sourceMessages, filterSourceMessages);
watch([search, emptyMessages], () => {
  filterSourceMessages();
  store.commit('setPage', 1);
});
watch(languages, filterSourceMessages, { deep: true });
// The actions apply to the selected messages of every page (the footer tells how many), but not to the ones hidden by the
// search and filters, or deleted
watch(filteredSourceMessages, (filtered) => {
  const filteredIds = new Set(filtered.map(sourceMessage => sourceMessage.id));
  const checked = checkedSourceMessages.value.filter(id => filteredIds.has(id));
  if (checked.length < checkedSourceMessages.value.length) {
    store.commit('setCheckedSourceMessages', checked);
  }
});
watch(category, changeCategory);
watch(page, () => {
  document.documentElement.scrollTop = document.querySelector('#main').getBoundingClientRect().top +
    document.documentElement.scrollTop;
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
}

emitter.on('translations-saved', onTranslationsSaved);
onBeforeUnmount(() => emitter.off('translations-saved', onTranslationsSaved));

// After the watchers: the change of category loads the messages
store.commit('setCategory', props.currentCategory);
</script>

<style lang="scss" scoped>
@use "craftcms-sass/mixins" as *;

.translate-table {
  table-layout: fixed;
}

.translate-table th button {
  overflow: hidden;
  text-overflow: ellipsis;
}

.translate-table tr:nth-child(2n) td {
  background-color: #f8f9fa;
}

table.data.translate-table tr td.modified {
  background-color: $yellow050;
}

.translate-table pre {
  white-space: pre-wrap;
  word-wrap: break-word;
  @include sans-serif-font();
}

.translate-table .date-column {
  width: 190px;
}

.select-all-banner td {
  text-align: center;
  background-color: $grey050;
}

.select-all-banner .btn {
  margin-left: 8px;
}

table.data.translate-table tr td.has-warning textarea {
  border-color: var(--warning-color, #{$yellow700});
}

.icu-warning--key {
  font-weight: normal;
}

table.data.translate-table td.checkbox-cell input.checkbox,
table.data.translate-table td.checkbox-cell input.checkbox + label,
table.data.translate-table th.checkbox-cell input.checkbox,
table.data.translate-table th.checkbox-cell input.checkbox + label {
  position: absolute;
  top: calc(50% - 8px);
}

.message-text {
  position: relative;
}

.message-text textarea {
  overflow-x: hidden;
  min-height: 34px;
  padding-right: 40px;
  color: var(--gray-700);
}

.language-label {
  text-transform: lowercase;
  font-size: 11px;
  line-height: 11px;
  display: inline-block;
  position: absolute;
  top: 1px;
  right: 1px;
  background: $grey050;
  color: $grey800;
  border-radius: 2px;
  padding: 2px 5px 3px;
  pointer-events: none;
}

.cell-label {
  margin-bottom: 4px;
  font-weight: bold;
  color: rgba(0, 0, 0, 0.5);
}

.mobile-only {
  display: none;
}

.mobile-only-inline {
  display: none;
}

@media (max-width: 767px) {
  .mobile-only {
    display: block;
  }

  .mobile-only-inline {
    display: inline;
  }

  .language-label {
    display: none;
  }

  .message-text textarea {
    padding-right: 7px;
  }

  .translate-table thead {
    display: none;
  }

  .translate-table,
  .translate-table tbody,
  .translate-table tr,
  .translate-table td {
    display: block;
  }

  .translate-table tbody,
  .translate-table tr,
  .translate-table td {
    width: 100%;
    border: 0;
  }

  // Craft limits the width and height of the table cells, the content of a row would overlap the next one
  .tableview table.data.translate-table td {
    max-width: none;
    height: auto;
  }

  table.data.translate-table td.checkbox-cell {
    width: 100% !important;
    box-sizing: border-box;
    padding: 18px 12px;
  }

  body.ltr .tablepane table.data.translate-table td:first-child,
  body.ltr .tablepane table.data.translate-table th:first-child {
    padding-left: 12px;
  }

  body.ltr .tablepane table.data.translate-table td:last-child,
  body.ltr .tablepane table.data.translate-table th:last-child {
    padding-right: 12px;
  }

  .translate-table .date-column {
    width: auto;
  }
}
</style>
