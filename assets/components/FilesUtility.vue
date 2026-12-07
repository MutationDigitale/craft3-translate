<template>
  <div :class="['py-4', 'files-utility', `${name}-utility`]">
    <h2 class="cp-h2 mb-3">{{ heading }}</h2>
    <p class="mb-3">{{ instructions }}</p>
    <div class="files-utility__choices mb-3">
      <!-- Not with one category or language: it's always that one -->
      <fieldset v-if="categories.length > 1" class="files-utility__choice">
        <legend class="files-utility__legend">{{ t('Categories') }}</legend>
        <craft-checkbox v-for="option in categories" :key="option.value" :label="option.label">
          <input v-model="chosenCategories" type="checkbox" slot="input" :class="['form-control', `${name}-category-checkbox`]" :value="option.value">
        </craft-checkbox>
      </fieldset>
      <fieldset v-if="languages.length > 1" class="files-utility__choice">
        <legend class="files-utility__legend">{{ t('Languages') }}</legend>
        <craft-checkbox v-for="option in languages" :key="option.value" :label="option.label">
          <input v-model="chosenLanguages" type="checkbox" slot="input" :class="['form-control', `${name}-language-checkbox`]" :value="option.value">
        </craft-checkbox>
      </fieldset>
    </div>
    <p v-if="importAllowed && readOnlyLanguages.length > 0" :id="`${name}-import-hint`" class="files-utility__hint mb-3">
      {{ t('To import, uncheck the languages you aren’t allowed to change: {languages}.', { languages: readOnlyLanguages.join(', ') }) }}
    </p>
    <div class="flex gap-sm">
      <craft-button v-if="importAllowed" type="button" variant="accent" :class="`${name}-import-btn`" :loading="running === importAction || null"
                    :disabled="running !== null || !canImport || null" :aria-describedby="readOnlyLanguages.length > 0 ? `${name}-import-hint` : null"
                    @click="run(importAction)">{{ t('Import') }}</craft-button>
      <craft-button type="button" :variant="importAllowed ? null : 'accent'" :class="`${name}-export-btn`" :loading="running === exportAction || null"
                    :disabled="running !== null || !hasChoice || null" @click="confirmExport">{{ t('Export') }}</craft-button>
    </div>
  </div>
</template>

<script setup>
import { computed, ref } from 'vue';
import { translate as t } from '../helpers';

// The import and export of translation files, for the chosen categories and languages
const props = defineProps({
  // For the classes, e.g. "php"
  name: { type: String, required: true },
  heading: { type: String, required: true },
  instructions: { type: String, required: true },
  // {value, label}
  categories: { type: Array, default: () => [] },
  // {value, label, editable}
  languages: { type: Array, default: () => [] },
  // Whether the user can import (it saves translations)
  importAllowed: { type: Boolean, default: true },
  importAction: { type: String, required: true },
  exportAction: { type: String, required: true },
  // The action that is running, or null
  running: { type: String, default: null },
});

const emit = defineEmits(['run']);

const chosenCategories = ref(props.categories.map(option => option.value));
const chosenLanguages = ref(props.languages.map(option => option.value));

const hasChoice = computed(() => chosenCategories.value.length > 0 && chosenLanguages.value.length > 0);

// The chosen languages the user can't save translations in (see the "Only some languages" permission): not imported
const readOnlyLanguages = computed(() => props.languages
  .filter(option => option.editable === false && chosenLanguages.value.includes(option.value))
  .map(option => option.label));

const canImport = computed(() => hasChoice.value && readOnlyLanguages.value.length === 0);

// The files are replaced: the translations only in them would be lost
function confirmExport () {
  if (window.confirm(t('The export replaces the files of the chosen categories and languages: their translations that aren’t in the database will be lost. Export anyway?'))) {
    run(props.exportAction);
  }
}

// In the order of the options
function run (action) {
  emit('run', action, {
    categories: props.categories.map(option => option.value).filter(value => chosenCategories.value.includes(value)),
    languages: props.languages.map(option => option.value).filter(value => chosenLanguages.value.includes(value)),
  });
}
</script>

<style scoped>
.files-utility__choices {
  display: flex;
  flex-wrap: wrap;
  gap: var(--c-spacing-xl);
}

.files-utility__choice {
  display: grid;
  align-content: start;
  gap: var(--c-spacing-sm);
  margin: 0;
  padding: 0;
  border: 0;
}

.files-utility__legend {
  margin-block-end: var(--c-spacing-xs);
  padding: 0;
  font-weight: 600;
}

.files-utility__hint {
  color: var(--c-text-quiet);
}
</style>
