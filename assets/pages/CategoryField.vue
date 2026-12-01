<template>
  <!-- A category select, like the fields of Craft's UI (`craft-field` with a native select) -->
  <craft-field :label="t('Category')" :help-text="instructions">
    <craft-select slot="input">
      <select slot="input" name="category" :value="modelValue" @change="$emit('update:modelValue', $event.target.value)">
        <option v-for="option in categories" :key="option.value" :value="option.value">{{ option.label }}</option>
      </select>
    </craft-select>
  </craft-field>
</template>

<script setup>
import { useCraft } from '../helpers';

defineProps({
  categories: { type: Array, default: () => [] },
  instructions: String,
  modelValue: String,
});
defineEmits(['update:modelValue']);

const { t } = useCraft();
</script>
