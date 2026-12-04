<template>
  <div class="ai-languages">
    <craft-select :label="t('Translate from')">
      <select slot="input" class="form-control ai-source-select" :value="source" @change="setSource($event.target.value)">
        <option value="">{{ t('The message (its key)') }}</option>
        <option v-for="language in languages" :key="language.id" :value="language.id">{{ language.label }}</option>
      </select>
    </craft-select>
    <fieldset class="ai-languages__targets">
      <legend class="ai-languages__legend">{{ t('Translate to') }}</legend>
      <craft-checkbox v-for="language in targetLanguages" :key="language.id" :label="language.label">
        <input type="checkbox" slot="input" class="form-control ai-target-checkbox" :value="language.id"
               :checked="targets.includes(language.id)" @change="toggleTarget(language.id, $event.target.checked)">
      </craft-checkbox>
    </fieldset>
  </div>
</template>

<script setup>
import { computed } from 'vue';
import { translate as t } from '../helpers';

// The languages of a translation with AI: the source (a language, or the messages themselves) and the targets
const props = defineProps({
  languages: { type: Array, default: () => [] },
});

const source = defineModel('source', { type: String, default: '' });
const targets = defineModel('targets', { type: Array, default: () => [] });

// Not the source language, nor the languages the user can't save translations in (see the "Only some languages" permission)
const targetLanguages = computed(() => props.languages.filter(language => language.id !== source.value && language.editable !== false));

function setSource (value) {
  source.value = value;
  targets.value = targets.value.filter(id => id !== value);
}

function toggleTarget (id, checked) {
  targets.value = checked ? [...targets.value.filter(target => target !== id), id] : targets.value.filter(target => target !== id);
}
</script>

<style scoped>
.ai-languages {
  display: grid;
  gap: var(--c-spacing-lg);
}

.ai-languages__targets {
  display: grid;
  gap: var(--c-spacing-sm);
  margin: 0;
  padding: 0;
  border: 0;
}

.ai-languages__legend {
  margin-block-end: var(--c-spacing-xs);
  padding: 0;
  font-weight: 600;
}
</style>
