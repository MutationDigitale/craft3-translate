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
        <!-- Also a file dropped on it, like the file field of the browser -->
        <div slot="input" class="file-input" :class="{'file-input--dragover': isDragOver}"
             @dragenter.prevent="isDragOver = true" @dragover.prevent="isDragOver = true" @dragleave="onDragLeave" @drop.prevent="onDrop">
          <!-- Chosen with the button: not a stop of the keyboard focus -->
          <input ref="fileInput" type="file" name="file" accept=".csv,text/csv" class="sr-only" tabindex="-1" aria-hidden="true" @change="onFileChange">
          <craft-button type="button" icon="upload" @click="fileInput.click()">{{ t('Choose a file') }}</craft-button>
          <!-- Announced by the screen readers when a file is chosen -->
          <span class="file-name" aria-live="polite">{{ file ? file.name : t('No file chosen') }}</span>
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
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { CpContainer, getActionUrl, showError, useAppLayout } from '@craftcms/cp';
import CategoryField from './CategoryField.vue';
import { translate as t } from '../helpers';

const props = defineProps({
  title: String,
  categories: { type: Array, default: () => [] },
  languageHeaders: { type: Object, default: () => ({}) },
  selectedCategory: String,
});

useAppLayout(() => ({ title: props.title }));


// The category stays selected after an import, or after an import that failed
const category = ref(props.categories.some(option => option.value === props.selectedCategory) ? props.selectedCategory : (props.categories[0]?.value ?? ''));
const fileInput = ref(null);
const file = ref(null);
const isImporting = ref(false);

function onFileChange () {
  file.value = fileInput.value.files[0] ?? null;
}

const isDragOver = ref(false);

function onDragLeave (event) {
  // Not when moving over the button or the file name
  if (!event.currentTarget.contains(event.relatedTarget)) {
    isDragOver.value = false;
  }
}

function onDrop (event) {
  isDragOver.value = false;
  const dropped = event.dataTransfer?.files?.[0];
  if (!dropped) {
    return;
  }
  if (!dropped.name.toLowerCase().endsWith('.csv')) {
    showError(t('The file isn’t a CSV file. Save it as CSV in your spreadsheet app (e.g. “CSV UTF-8” in Excel).'));
    return;
  }
  file.value = dropped;
  // The file of the button isn't the chosen one anymore
  if (fileInput.value) {
    fileInput.value.value = '';
  }
}

// A file dropped beside the field would be opened by the browser, leaving the control panel
function preventDropOutside (event) {
  if (event.dataTransfer?.types?.includes('Files')) {
    event.preventDefault();
  }
}

onMounted(() => {
  window.addEventListener('dragover', preventDropOutside);
  window.addEventListener('drop', preventDropOutside);
});

onBeforeUnmount(() => {
  window.removeEventListener('dragover', preventDropOutside);
  window.removeEventListener('drop', preventDropOutside);
});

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
    // Not after an error (the server gives it as an error of the file): the file is kept to try again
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
  /* Room for the outline of a dragged file */
  padding: var(--c-spacing-xs);
  margin: calc(-1 * var(--c-spacing-xs));
  border: 1px dashed transparent;
  border-radius: var(--c-radius-sm);
}

.file-input--dragover {
  border-color: var(--c-color-accent-border-normal);
  background-color: var(--c-color-accent-fill-quiet);
}

.file-name {
  color: var(--c-text-quiet);
}
</style>
