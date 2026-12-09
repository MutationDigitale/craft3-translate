<template>
  <div id="translations-toolbar" class="translations-toolbar">
    <!-- Like the status filter of Craft's element indexes -->
    <!-- Created again with its options: it ignores a value without an option, e.g. a language before they're loaded -->
    <craft-select-rich :key="filterOptionsKey" class="translations-toolbar__filter" :label="t('Filter')" label-sr-only
                       :value.prop="filterValue" @change="setFilterValue($event.currentTarget.value)">
      <craft-option :value.prop="''">{{ t('All') }}</craft-option>
      <!-- The languages of the displayed columns, like the previous versions -->
      <craft-option :value.prop="'*'">{{ t('Empty in any displayed language') }}</craft-option>
      <!-- The messages without a translation in a language, even when its column is hidden -->
      <craft-option v-for="language in languages" :key="language.id" :value.prop="language.id">
        {{ t('Empty in {language}', { language: language.displayName }) }}
      </craft-option>
    </craft-select-rich>
    <!-- Enter doesn't submit the form of the control panel around the page (it would post the page) -->
    <!-- Named by the component's own label ("Search", translated by Craft) -->
    <craft-input-search class="translations-toolbar__search">
      <input type="text" inputmode="search" slot="input" class="form-control" autocomplete="off" enterkeyhint="search"
             :placeholder="t('Search')" v-model="search"
             @keydown.enter.prevent>
      <craft-icon slot="prefix" name="search" appearance="plain" aria-hidden="true"></craft-icon>
    </craft-input-search>
    <!-- Like the View menu of Craft's element indexes: the sort and the columns, with "Use defaults" and "Close" -->
    <craft-popover ref="viewMenu" placement="bottom-start" class="view-menu">
      <craft-button slot="invoker" type="button" icon="sliders" class="view-button">{{ t('View') }}</craft-button>
      <!-- A label keeps the focus: the popover closes when the focus leaves it (pressing a label moves it to the page) -->
      <div slot="content-body" class="view-menu__body" @mousedown="keepFocusOnLabel">
        <div class="view-menu__sort">
          <craft-select :label="t('Sort by')">
            <select slot="input" class="form-control sort-select"
                    :value="sortProperty" @change="setSort($event.target.value, sortDirection)">
              <option value="message">{{ t('Key') }}</option>
              <option value="dateCreated">{{ t('Date Created') }}</option>
              <option value="dateUpdated">{{ t('Date Updated') }}</option>
            </select>
          </craft-select>
          <craft-button-group role="group" :aria-label="t('Sort direction')">
            <craft-button type="button" variant="fill" icon="arrow-up-short-wide" class="sort-asc"
                          :active="sortDirection === 'asc' || null" :aria-pressed="sortDirection === 'asc' ? 'true' : 'false'"
                          :aria-label="t('Ascending')" :title="t('Ascending')" @click="setSort(sortProperty, 'asc')"></craft-button>
            <craft-button type="button" variant="fill" icon="arrow-down-wide-short" class="sort-desc"
                          :active="sortDirection === 'desc' || null" :aria-pressed="sortDirection === 'desc' ? 'true' : 'false'"
                          :aria-label="t('Descending')" :title="t('Descending')" @click="setSort(sortProperty, 'desc')"></craft-button>
          </craft-button-group>
        </div>
        <fieldset class="view-menu__columns">
          <legend class="view-menu__heading">{{ t('Table Columns') }}</legend>
          <!-- Without a label attribute: it would replace the slotted label, with the native name of the language -->
          <craft-checkbox v-for="language in languages" :key="language.id">
            <input :id="`language-checkbox-${language.id}`" type="checkbox" slot="input" class="form-control"
                   :checked="language.checked"
                   @input="setLanguages(language.id, $event.target.checked)">
            <label slot="label" :for="`language-checkbox-${language.id}`">
              <span>{{ language.displayName }}</span>
              <span class="text-quiet" v-if="language.nativeName"> – {{ language.nativeName }}</span>
            </label>
          </craft-checkbox>
          <craft-checkbox v-for="column in columns" :key="column.key">
            <input :id="`column-checkbox-${column.key}`" type="checkbox" slot="input" class="form-control"
                   :checked="column.checked"
                   @input="setColumns(column.key, $event.target.checked)">
            <label slot="label" :for="`column-checkbox-${column.key}`">{{ t(column.name) }}</label>
          </craft-checkbox>
        </fieldset>
      </div>
      <div slot="content-footer" class="flex items-center gap-md">
        <craft-button v-if="isCustomized" type="button" variant="plain" class="use-defaults-btn" @click="useDefaults">{{ craftT('Use defaults', {}, 'app') }}</craft-button>
        <craft-button type="button" variant="fill" class="ms-auto view-close-btn" @click="closeViewMenu">{{ craftT('Close', {}, 'app') }}</craft-button>
      </div>
    </craft-popover>
    <div v-if="addPermission || savePermission || exportPermission" class="translations-toolbar__actions">
      <!-- A dialog, like Craft's "New entry": the toolbar keeps its room for the search -->
      <craft-button v-if="addPermission" type="button" icon="plus" class="new-message-btn" @click="newMessageOpen = true">
        {{ t('New message') }}
      </craft-button>
      <SaveTranslations v-if="savePermission" class="translations-toolbar__save"></SaveTranslations>
      <!-- The selected messages, or the whole category -->
      <craft-button v-if="exportPermission" type="button" class="export-btn"
                    :disabled="isExporting || null" :loading="isExporting || null" @click="!isExporting && exportMessages()">
        {{ t('Export') }}
      </craft-button>
    </div>
    <NewMessageModal v-if="addPermission" v-model="messageToAdd" :open="newMessageOpen" :busy="isAdding" :category="category"
                     @close="newMessageOpen = false" @submit="addMessage"></NewMessageModal>
  </div>
</template>

<script setup>
import { computed, onBeforeUnmount, reactive, ref } from 'vue';
import { useRemember } from '@inertiajs/vue3';
import { useStore } from 'vuex';
import { showError, showSuccess, t as craftT } from '@craftcms/cp';
import { downloadFile, postAction, requestError, translate as t } from '../helpers';
import { DEFAULT_LANGUAGE_COUNT, DEFAULT_SORT, defaultColumns } from '../store/TranslationsStore';
import SaveTranslations from './SaveTranslations.vue';
import NewMessageModal from './NewMessageModal.vue';

defineProps({
  addPermission: Boolean,
  savePermission: Boolean,
  exportPermission: Boolean,
});

const store = useStore();

// Whether the page is still displayed: a request completing after the page was left (e.g. with Back) mustn't change the
// next page's store
let isMounted = true;
onBeforeUnmount(() => {
  isMounted = false;
});

// The message being added: kept in the history entry, so Back and Forward (which create the page again) restore it
const remembered = useRemember(reactive({ messageToAdd: '' }), 'translations-admin:add');
const messageToAdd = computed({
  get: () => remembered.messageToAdd,
  set: (value) => {
    remembered.messageToAdd = value;
  },
});

const isAdding = computed(() => store.state.isAdding);
const languages = computed(() => store.state.languages);
const columns = computed(() => store.state.columns);
const category = computed(() => store.state.category);
const emptyMessages = computed(() => store.state.emptyMessages);
const search = computed({
  get: () => store.state.search,
  set: value => store.commit('setSearch', value),
});

// The value of the filter: '' for all, '*' for empty in any displayed language, or a language ID
const filterValue = computed(() => {
  if (!emptyMessages.value) {
    return '';
  }
  return emptyMessages.value === true ? '*' : emptyMessages.value;
});

// The options of the filter (see its key)
const filterOptionsKey = computed(() => languages.value.map(language => language.id).join(','));

const sortProperty = computed(() => store.state.sortProperty);
const sortDirection = computed(() => store.state.sortDirection);

// Whether the view isn't the default one (see useDefaults())
const isCustomized = computed(() => sortProperty.value !== DEFAULT_SORT.property || sortDirection.value !== DEFAULT_SORT.direction ||
  languages.value.some((language, index) => language.checked !== index < DEFAULT_LANGUAGE_COUNT) ||
  Object.entries(defaultColumns()).some(([key, column]) => columns.value[key]?.checked !== column.checked));

const viewMenu = ref(null);

const checkedSourceMessages = computed(() => store.state.checkedSourceMessages);
const isExporting = ref(false);

const newMessageOpen = ref(false);

function setFilterValue (value) {
  store.commit('setEmptyMessages', value === '' ? false : (value === '*' ? true : value));
}

function keepFocusOnLabel (event) {
  if (event.target.closest('label')) {
    event.preventDefault();
  }
}

// The default sort, languages and columns, like "Use defaults" of Craft's View menu
function useDefaults () {
  setSort(DEFAULT_SORT.property, DEFAULT_SORT.direction);
  store.dispatch('updateLanguages', languages.value.map((language, index) => ({ ...language, checked: index < DEFAULT_LANGUAGE_COUNT })));
  store.dispatch('updateColumns', defaultColumns());
}

function closeViewMenu () {
  viewMenu.value?.hide?.() ?? (viewMenu.value.open = false);
}

function setSort (property, direction) {
  store.commit('setSortProperty', property);
  store.commit('setSortDirection', direction);
  store.commit('setPage', 1);
}

function exportMessages () {
  isExporting.value = true;

  const data = {
    category: category.value,
  };

  // The selected messages, or the whole category
  if (checkedSourceMessages.value.length > 0) {
    // In the order of the list (the rows of the file are in the order of the IDs)
    const checked = new Set(checkedSourceMessages.value);
    const sorted = store.getters.sortedSourceMessages.map(sourceMessage => sourceMessage.id).filter(id => checked.has(id));
    data.sourceMessageId = [...sorted, ...checkedSourceMessages.value.filter(id => !sorted.includes(id))];
  }

  downloadFile('translations-admin/export/export', data)
    .catch((error) => {
      showError(requestError(error, t('Translations could not be exported')));
    })
    .finally(() => {
      isExporting.value = false;
    });
}

function setLanguages (languageId, checked) {
  store.dispatch('updateLanguages', languages.value.map(language => language.id === languageId ? { ...language, checked } : language));
}

function setColumns (columnKey, checked) {
  store.dispatch('updateColumns', { ...columns.value, [columnKey]: { ...columns.value[columnKey], checked } });
}

function addMessage () {
  store.commit('setIsAdding', true);

  const message = messageToAdd.value;
  const addCategory = category.value;

  postAction('translations-admin/messages/add', { message, category: addCategory })
    .then((response) => {
      if (response.data.success) {
        showSuccess(t('Translation added'));
        // Kept when it was changed during the request (the dialog stays open, with it)
        if (messageToAdd.value === message) {
          messageToAdd.value = '';
          newMessageOpen.value = false;
        }
        // Not in the list of another category, if it was changed during the request
        if (isMounted && addCategory === category.value) {
          store.dispatch('addSourceMessages', [response.data.sourceMessage]);
        }
      } else {
        // The message is kept, to change it or try again
        showError(response.data.error || t('Translation not added'));
      }
    })
    .catch((error) => {
      showError(requestError(error, t('Translation not added')));
    })
    .finally(() => {
      if (isMounted) {
        store.commit('setIsAdding', false);
      }
    });
}
</script>

<style scoped>
.translations-toolbar {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-start;
  gap: var(--c-spacing-md);
  /* Stays at the top while scrolling, with the Save button, like the header of the previous versions. The messages slide
     under it. */
  position: sticky;
  top: 0;
  z-index: 2;
  padding-block: var(--c-spacing-md);
  margin-block: calc(-1 * var(--c-spacing-md)) var(--c-spacing-sm);
  background-color: var(--c-surface-default);
}

/* Not on small screens: the toolbar wraps on several lines, it would take too much of the screen */
@media (max-width: 767px) {
  .translations-toolbar {
    position: static;
  }
}

.translations-toolbar__filter {
  /* As wide as the chosen filter, like the status filter of Craft's element indexes */
  flex: 0 0 auto;
  width: max-content;
  max-width: 100%;
}

.translations-toolbar__search {
  flex: 1 1 14rem;
}

.translations-toolbar__actions {
  display: flex;
  flex: 0 1 auto;
  align-items: flex-start;
  margin-inline-start: auto;
  gap: var(--c-spacing-md);
}

.translations-toolbar__save {
  margin-inline-start: auto;
}

.view-menu__body {
  display: grid;
  gap: var(--c-spacing-lg);
}

/* Like Craft's View menu: the select and the direction buttons on the same line */
.view-menu__sort {
  display: flex;
  align-items: flex-end;
  gap: var(--c-spacing-md);
}

.view-menu__columns {
  display: grid;
  gap: var(--c-spacing-sm);
  margin: 0;
  padding: 0;
  border: 0;
}

.view-menu__heading {
  padding: 0;
  font-weight: 600;
}
</style>
