<template>
  <!-- Not with one option: it's always that one -->
  <fieldset v-if="options.length > 1" class="choice-checkboxes">
    <legend class="choice-checkboxes__legend">{{ legend }}</legend>
    <craft-checkbox v-for="option in options" :key="option.value" :label="option.label">
      <input v-model="chosen" type="checkbox" slot="input" :class="['form-control', inputClass]" :value="option.value">
    </craft-checkbox>
  </fieldset>
</template>

<script setup>
// Checkboxes choosing some of the options (e.g. categories), all of them checked by default
defineProps({
  legend: { type: String, required: true },
  // {value, label}
  options: { type: Array, default: () => [] },
  // The class of the checkboxes, e.g. "php-category-checkbox"
  inputClass: { type: String, default: null },
});

// The chosen values
const chosen = defineModel({ type: Array, required: true });
</script>

<style scoped>
.choice-checkboxes {
  display: grid;
  align-content: start;
  gap: var(--c-spacing-sm);
  /* The fieldset's own margins, not the ones of the page (e.g. mb-3) */
  margin-inline: 0;
  padding: 0;
  border: 0;
}

.choice-checkboxes__legend {
  margin-block-end: var(--c-spacing-xs);
  padding: 0;
  font-weight: 600;
}
</style>
