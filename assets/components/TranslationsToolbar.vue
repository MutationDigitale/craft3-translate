<template>
  <div id="translations-toolbar" class="translations-toolbar">
    <div class="translations-toolbar__filter">
      <!-- Without a label: the select is named with its current filter (a label of the component would replace it) -->
      <craft-select>
        <select slot="input" class="form-control filter-select" :aria-label="t('Filter: {filter}', { filter: filterLabel })"
                :value="filterValue" @change="setFilter($event.target.value)">
          <option value="">{{ t('All') }}</option>
          <!-- The languages of the displayed columns, like the previous versions -->
          <option value="*">{{ t('Empty in any displayed language') }}</option>
          <!-- The messages without a translation in a language, even when its column is hidden -->
          <option v-for="language in languages" :key="language.id" :value="language.id">
            {{ t('Empty in {language}', { language: language.displayName }) }}
          </option>
        </select>
      </craft-select>
    </div>
    <craft-input-search class="translations-toolbar__search" label-sr-only :label="t('Search')">
      <input type="text" inputmode="search" slot="input" class="form-control" autocomplete="off" enterkeyhint="search"
             :placeholder="t('Search')" :aria-label="t('Search')" v-model="search">
      <craft-icon slot="prefix" name="search" appearance="plain" aria-hidden="true"></craft-icon>
    </craft-input-search>
    <craft-popover placement="bottom-end" class="columns-menu">
      <craft-button slot="invoker" type="button" icon="sliders" :aria-label="t('Columns')">{{ t('Columns') }}</craft-button>
      <div slot="content" class="translations-menu columns-menu__content">
        <craft-checkbox v-for="language in languages" :key="language.id" :label="language.displayName">
          <input :id="`language-checkbox-${language.id}`" type="checkbox" slot="input" class="form-control"
                 :checked="language.checked"
                 @input="setLanguages(language.id, $event.target.checked)">
          <label slot="label" :for="`language-checkbox-${language.id}`">
            <span>{{ language.displayName }}</span>
            <span class="text-quiet" v-if="language.nativeName"> – {{ language.nativeName }}</span>
          </label>
        </craft-checkbox>
        <craft-checkbox v-for="column in columns" :key="column.key" :label="t(column.name)">
          <input :id="`column-checkbox-${column.key}`" type="checkbox" slot="input" class="form-control"
                 :checked="column.checked"
                 @input="setColumns(column.key, $event.target.checked)">
          <label slot="label" :for="`column-checkbox-${column.key}`">{{ t(column.name) }}</label>
        </craft-checkbox>
      </div>
    </craft-popover>
    <div v-if="addPermission || savePermission" class="translations-toolbar__actions">
      <template v-if="addPermission">
        <!-- A textarea, for the messages on several lines: one line high like the other controls, and taller with more lines -->
        <craft-textarea label-sr-only :label="t('Message')" class="translations-toolbar__message"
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
    </div>
  </div>
</template>

<script setup>
import { computed, onBeforeUnmount, ref } from 'vue';
import { useStore } from 'vuex';
import { showError, showSuccess } from '@craftcms/cp';
import { postAction, useCraft } from '../helpers';
import SaveTranslations from './SaveTranslations.vue';

defineProps({
  addPermission: Boolean,
  savePermission: Boolean,
});

const store = useStore();

// Whether the page is still displayed: a request completing after the page was left (e.g. with Back) mustn't change the
// next page's store
let isMounted = true;
onBeforeUnmount(() => {
  isMounted = false;
});
const { t } = useCraft();

const messageToAdd = ref('');

const isAdding = computed(() => store.state.isAdding);
const languages = computed(() => store.state.languages);
const columns = computed(() => store.state.columns);
const category = computed(() => store.state.category);
const emptyMessages = computed(() => store.state.emptyMessages);
const search = computed({
  get: () => store.state.search,
  set: value => store.commit('setSearch', value),
});

const filterLabel = computed(() => {
  if (!emptyMessages.value) {
    return t('All');
  }
  if (emptyMessages.value === true) {
    return t('Empty in any displayed language');
  }
  const language = languages.value.find(language => language.id === emptyMessages.value);
  return t('Empty in {language}', { language: language?.displayName ?? emptyMessages.value });
});

// The value of the filter select: '' for all, '*' for empty in any displayed language, or a language ID
const filterValue = computed(() => {
  if (!emptyMessages.value) {
    return '';
  }
  return emptyMessages.value === true ? '*' : emptyMessages.value;
});

// The lines of the message to add, at most 6 (then it scrolls)
const messageLines = computed(() => Math.min((messageToAdd.value ?? '').split(/\r\n|\r|\n/).length, 6));

const canAdd = computed(() => !isAdding.value && messageToAdd.value !== null && messageToAdd.value.trim() !== '');

function setFilter (value) {
  store.commit('setEmptyMessages', value === '' ? false : (value === '*' ? true : value));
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
  margin-block-end: var(--c-spacing-lg);
}

.translations-toolbar__filter {
  flex: 0 0 auto;
  width: 14rem;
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

.columns-menu__content {
  display: grid;
  gap: var(--c-spacing-sm);
  padding: var(--c-spacing-md);
  min-width: 14rem;
}
</style>
