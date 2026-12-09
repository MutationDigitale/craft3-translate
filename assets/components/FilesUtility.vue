<template>
  <div :class="['py-4', 'files-utility', `${name}-utility`]">
    <h2 class="cp-h2 mb-3">{{ heading }}</h2>
    <p class="mb-3">{{ instructions }}</p>
    <div class="files-utility__choices mb-3">
      <ChoiceCheckboxes v-model="chosenCategories" :legend="t('Categories')" :options="categories" :input-class="`${name}-category-checkbox`"></ChoiceCheckboxes>
      <ChoiceCheckboxes v-model="chosenLanguages" :legend="t('Languages')" :options="languages" :input-class="`${name}-language-checkbox`"></ChoiceCheckboxes>
    </div>
    <p v-if="readOnlyLanguages.length > 0" :id="`${name}-languages-hint`" class="files-utility__hint mb-3">
      {{ t('Uncheck the languages you aren’t allowed to change: {languages}.', { languages: readOnlyLanguages.join(', ') }) }}
    </p>
    <div class="flex gap-sm">
      <craft-button type="button" variant="accent" :class="`${name}-import-btn`" :loading="running === importAction || null"
                    :disabled="running !== null || !canRun || null" :aria-describedby="readOnlyLanguages.length > 0 ? `${name}-languages-hint` : null"
                    @click="run(importAction)">{{ t('Import') }}</craft-button>
      <craft-button type="button" :class="`${name}-export-btn`" :loading="running === exportAction || null"
                    :disabled="running !== null || !canRun || null" :aria-describedby="readOnlyLanguages.length > 0 ? `${name}-languages-hint` : null"
                    @click="confirmExport">{{ t('Export') }}</craft-button>
    </div>
  </div>
</template>

<script setup>
import { computed, ref } from 'vue';
import { translate as t } from '../helpers';
import ChoiceCheckboxes from './ChoiceCheckboxes.vue';

// The import and export of translation files, for the chosen categories and languages (both need the "Save translations"
// permission: the import saves translations, the export replaces the files the site falls back to)
const props = defineProps({
  // For the classes, e.g. "php"
  name: { type: String, required: true },
  heading: { type: String, required: true },
  instructions: { type: String, required: true },
  // {value, label}
  categories: { type: Array, default: () => [] },
  // {value, label, editable}
  languages: { type: Array, default: () => [] },
  importAction: { type: String, required: true },
  exportAction: { type: String, required: true },
  // The action that is running, or null
  running: { type: String, default: null },
});

const emit = defineEmits(['run']);

const chosenCategories = ref(props.categories.map(option => option.value));
// The languages the user can save: the import and the export are refused with the others
const chosenLanguages = ref(props.languages.filter(option => option.editable !== false).map(option => option.value));

const hasChoice = computed(() => chosenCategories.value.length > 0 && chosenLanguages.value.length > 0);

// The chosen languages the user can't save translations in (see the "Only some languages" permission): not imported or
// exported
const readOnlyLanguages = computed(() => props.languages
  .filter(option => option.editable === false && chosenLanguages.value.includes(option.value))
  .map(option => option.label));

const canRun = computed(() => hasChoice.value && readOnlyLanguages.value.length === 0);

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

.files-utility__hint {
  color: var(--c-text-quiet);
}
</style>
