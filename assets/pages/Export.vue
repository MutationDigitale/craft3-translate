<template>
  <CpContainer class="py-lg">
    <form class="translations-admin-form" @submit.prevent="submit">
      <CategoryField v-model="category" :categories="categories"
                     :instructions="t('Choose which category to export your translations')"></CategoryField>
      <div>
        <craft-button type="button" variant="accent" icon="download" :loading="isExporting || null"
                      :disabled="isExporting || null" @click="submit">{{ t('Export') }}</craft-button>
      </div>
    </form>
  </CpContainer>
</template>

<script setup>
import { ref } from 'vue';
import { CpContainer, showError, useAppLayout } from '@craftcms/cp';
import CategoryField from './CategoryField.vue';
import { downloadFile, requestError, translate as t } from '../helpers';

const props = defineProps({
  title: String,
  categories: { type: Array, default: () => [] },
});

useAppLayout(() => ({ title: props.title }));


const category = ref(props.categories[0]?.value ?? '');
const isExporting = ref(false);

// Downloaded without leaving the page
function submit () {
  if (isExporting.value) {
    return;
  }
  isExporting.value = true;
  downloadFile('translations-admin/export/export', { category: category.value })
    .catch(error => showError(requestError(error, t('Translations could not be exported'))))
    .finally(() => {
      isExporting.value = false;
    });
}
</script>

<style scoped>
.translations-admin-form {
  display: grid;
  gap: var(--c-spacing-xl);
  max-width: 52rem;
}
</style>
