<template>
  <CpContainer class="py-lg">
    <form class="translations-admin-form" @submit.prevent="submit">
      <craft-callout variant="info">
        <p>{{ t('The first row must be the headers: the key, then a column for each language. It should follow the same format as the exported CSV from the export section.') }}</p>
        <!-- The headers accepted for the languages of the sites -->
        <p class="mt-2">{{ t('The language columns can be named:') }}</p>
        <ul class="language-headers">
          <li v-for="(headers, localeId) in languageHeaders" :key="localeId">
            <template v-for="(header, index) in headers" :key="header"><code>{{ header }}</code>{{ index < headers.length - 1 ? ', ' : '' }}</template>
          </li>
        </ul>
      </craft-callout>

      <CategoryField v-model="category" :categories="categories"
                     :instructions="t('Choose which category to import your translations')"></CategoryField>

      <craft-field :label="t('Upload your CSV file')" :help-text="t('One column for the key and one column for each language is needed')">
        <div slot="input" class="file-input">
          <!-- Chosen with the button: not a stop of the keyboard focus -->
          <input ref="fileInput" type="file" name="file" accept=".csv,text/csv" class="sr-only" tabindex="-1" aria-hidden="true" @change="onFileChange">
          <craft-button type="button" icon="upload" @click="fileInput.click()">{{ t('Choose a file') }}</craft-button>
          <span class="file-name">{{ file ? file.name : t('No file chosen') }}</span>
        </div>
      </craft-field>

      <div>
        <craft-button type="button" variant="accent" :loading="isImporting || null"
                      :disabled="!file || isImporting || null" @click="submit">{{ t('Import') }}</craft-button>
      </div>
    </form>
  </CpContainer>
</template>

<script setup>
import { ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { CpContainer, getActionUrl, useAppLayout } from '@craftcms/cp';
import CategoryField from './CategoryField.vue';
import { translate as t } from '../helpers';
import { providePageGlobals } from './usePage';

const props = defineProps({
  title: String,
  categories: { type: Array, default: () => [] },
  languageHeaders: { type: Object, default: () => ({}) },
  selectedCategory: String,
});

useAppLayout(() => ({ title: props.title }));

providePageGlobals();

// The category stays selected after an import, or after an import that failed
const category = ref(props.categories.some(option => option.value === props.selectedCategory) ? props.selectedCategory : (props.categories[0]?.value ?? ''));
const fileInput = ref(null);
const file = ref(null);
const isImporting = ref(false);

function onFileChange () {
  file.value = fileInput.value.files[0] ?? null;
}

// Sent by the control panel (its notifications tell the result), without reloading it
function submit () {
  if (!file.value || isImporting.value) {
    return;
  }
  // The router sends the CSRF token
  router.post(getActionUrl('translations-admin/import/import'), { category: category.value, file: file.value }, {
    forceFormData: true,
    preserveScroll: true,
    // After an error, the page shows the error without being created again: the chosen category is kept for the next try
    preserveState: true,
    onStart: () => {
      isImporting.value = true;
    },
    onSuccess: () => {
      file.value = null;
      if (fileInput.value) {
        fileInput.value.value = '';
      }
    },
    onFinish: () => {
      isImporting.value = false;
    },
  });
}
</script>

<style scoped>
.translations-admin-form {
  display: grid;
  gap: var(--c-spacing-xl);
  max-width: 52rem;
}

.language-headers {
  margin-block-start: var(--c-spacing-sm);
  padding-inline-start: 1.25em;
  list-style: disc;
}

.language-headers li + li {
  margin-block-start: 4px;
}

.file-input {
  display: flex;
  gap: var(--c-spacing-sm);
  align-items: center;
}

.file-name {
  color: var(--c-text-quiet);
}
</style>
