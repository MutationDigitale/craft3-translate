<template>
  <div id="translations-toolbar" class="translations-toolbar">
    <!-- Like the status filter of Craft's element indexes -->
    <craft-select-rich class="translations-toolbar__filter" :label="t('Filter')" label-sr-only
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
    <!-- Like the View menu of Craft's element indexes: the sort and the columns -->
    <craft-popover placement="bottom-end" class="view-menu">
      <craft-button slot="invoker" type="button" icon="sliders" class="view-button">{{ t('View') }}</craft-button>
      <!-- A label keeps the focus: the popover closes when the focus leaves it (pressing a label moves it to the page) -->
      <div slot="content" class="translations-menu view-menu__content" @mousedown="keepFocusOnLabel">
        <div class="view-menu__section">
          <div :id="sortLabelId" class="view-menu__heading">{{ t('Sort by') }}</div>
          <div class="view-menu__sort">
            <craft-select class="view-menu__sort-property">
              <select slot="input" class="form-control sort-select" :aria-labelledby="sortLabelId"
                      :value="sortProperty" @change="setSort($event.target.value, sortDirection)">
                <option value="message">{{ t('Key') }}</option>
                <option value="dateCreated">{{ t('Date Created') }}</option>
                <option value="dateUpdated">{{ t('Date Updated') }}</option>
              </select>
            </craft-select>
            <div class="view-menu__directions" role="group" :aria-label="t('Sort direction')">
              <craft-button type="button" size="small" icon="arrow-up-short-wide" class="sort-asc"
                            :variant="sortDirection === 'asc' ? 'fill' : 'plain'" :aria-pressed="sortDirection === 'asc' ? 'true' : 'false'"
                            :aria-label="t('Ascending')" :title="t('Ascending')" @click="setSort(sortProperty, 'asc')"></craft-button>
              <craft-button type="button" size="small" icon="arrow-down-wide-short" class="sort-desc"
                            :variant="sortDirection === 'desc' ? 'fill' : 'plain'" :aria-pressed="sortDirection === 'desc' ? 'true' : 'false'"
                            :aria-label="t('Descending')" :title="t('Descending')" @click="setSort(sortProperty, 'desc')"></craft-button>
            </div>
          </div>
        </div>
        <div class="view-menu__section">
          <div class="view-menu__heading">{{ t('Table Columns') }}</div>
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
        </div>
      </div>
    </craft-popover>
    <div v-if="addPermission || savePermission || exportPermission" class="translations-toolbar__actions">
      <template v-if="addPermission">
        <!-- A textarea, for the messages on several lines: one line high like the other controls, and taller with more lines -->
        <craft-textarea class="translations-toolbar__message"
                        :class="{'translations-toolbar__message--multiline': messageLines > 1}" :rows="messageLines">
          <textarea slot="input" class="form-control" :rows="messageLines" v-model="messageToAdd"
                    :placeholder="t('Message')" :aria-label="t('Message')"></textarea>
        </craft-textarea>
        <craft-button type="button" icon="plus" class="add-button" @click="canAdd && addMessage()"
                      :disabled="!canAdd || null" :loading="isAdding || null">
          {{ t('Add') }}
        </craft-button>
      </template>
      <SaveTranslations v-if="savePermission" class="translations-toolbar__save"></SaveTranslations>
      <!-- The selected messages, or the whole category -->
      <craft-button v-if="exportPermission" type="button" class="export-btn"
                    :disabled="isExporting || null" :loading="isExporting || null" @click="!isExporting && exportMessages()">
        {{ t('Export') }}
      </craft-button>
    </div>
  </div>
</template>

<script setup>
import { computed, onBeforeUnmount, reactive, ref } from 'vue';
import { useRemember } from '@inertiajs/vue3';
import { useStore } from 'vuex';
import { showError, showSuccess } from '@craftcms/cp';
import { downloadFile, postAction, translate as t } from '../helpers';
import SaveTranslations from './SaveTranslations.vue';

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

const sortProperty = computed(() => store.state.sortProperty);
const sortDirection = computed(() => store.state.sortDirection);
const sortLabelId = 'translations-sort-label';

const checkedSourceMessages = computed(() => store.state.checkedSourceMessages);
const isExporting = ref(false);

// The lines of the message to add, at most 6 (then it scrolls)
const messageLines = computed(() => Math.min((messageToAdd.value ?? '').split(/\r\n|\r|\n/).length, 6));

const canAdd = computed(() => !isAdding.value && messageToAdd.value !== null && messageToAdd.value.trim() !== '');

function setFilterValue (value) {
  store.commit('setEmptyMessages', value === '' ? false : (value === '*' ? true : value));
}

function keepFocusOnLabel (event) {
  if (event.target.closest('label')) {
    event.preventDefault();
  }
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
    data.sourceMessageId = [...checkedSourceMessages.value];
  }

  downloadFile('translations-admin/export/export', data)
    .catch(() => {
      showError(t('Translations could not be exported'));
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
        // Kept when it was changed during the request
        if (messageToAdd.value === message) {
          messageToAdd.value = '';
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
    .catch(() => {
      showError(t('Translation not added'));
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
  flex: 1 1 22rem;
  align-items: flex-start;
  gap: var(--c-spacing-md);
}

.translations-toolbar__message {
  flex: 1;
  min-width: 10rem;
}

/* One line high, like the other controls of the toolbar */
.translations-toolbar__message textarea {
  box-sizing: border-box;
  height: var(--c-size-control-md);
  min-height: var(--c-size-control-md);
  padding-block: 0;
  line-height: calc(var(--c-size-control-md) - 2px);
  resize: none;
  overflow: hidden;
}

.translations-toolbar__message--multiline textarea {
  height: auto;
  padding-block: 6px;
  line-height: 1.5;
  overflow-y: auto;
}

.translations-toolbar__save {
  margin-inline-start: auto;
}

.view-menu__content {
  display: grid;
  gap: var(--c-spacing-lg);
  padding: var(--c-spacing-md);
  min-width: 16rem;
}

.view-menu__section {
  display: grid;
  gap: var(--c-spacing-sm);
}

.view-menu__heading {
  font-weight: 600;
}

.view-menu__sort {
  display: flex;
  align-items: center;
  gap: var(--c-spacing-sm);
}

.view-menu__sort-property {
  flex: 1;
}

.view-menu__directions {
  display: flex;
  gap: var(--c-spacing-xs);
}
</style>
