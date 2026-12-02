<template>
  <CpContainer class="py-lg">
    <template v-for="(utility, index) in utilities" :key="utility.action">
      <div :class="{'py-4': index > 0}">
        <h2 class="cp-h2 mb-3">{{ utility.heading }}</h2>
        <p class="mb-3">{{ utility.instructions }}</p>
        <craft-button type="button" variant="accent" :loading="running === utility.action || null"
                      :disabled="running !== null || null" @click="run(utility.action)">{{ utility.label }}</craft-button>
      </div>
      <hr class="my-lg">
    </template>

    <div class="py-4">
      <h2 class="cp-h2 mb-3">{{ t('Delete all database translations') }}</h2>
      <!-- The callout is `display: contents`: the margin goes on its wrapper -->
      <div class="mb-3">
        <craft-callout variant="danger">{{ t('Warning! This action is irreversible!') }}</craft-callout>
      </div>
      <craft-button type="button" variant="danger" icon="trash" :loading="running === deleteAction || null"
                    :disabled="running !== null || null" @click="deleteAll()">{{ t('Delete all') }}</craft-button>
    </div>
  </CpContainer>
</template>

<script setup>
import { ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { CpContainer, getActionUrl, useAppLayout } from '@craftcms/cp';
import { translate as t } from '../helpers';
import { providePageGlobals } from './usePage';

const props = defineProps({
  title: String,
});

useAppLayout(() => ({ title: props.title }));

providePageGlobals();

const utilities = [
  {
    heading: t('Parse templates'),
    instructions: t('Parse all site templates to add missing translations'),
    action: 'translations-admin/utilities/missing',
    label: t('Parse'),
  },
  {
    heading: t('Import PHP translations to DB'),
    instructions: t('Import all your PHP translations files to your database'),
    action: 'translations-admin/utilities/import',
    label: t('Import'),
  },
  {
    heading: t('Export DB translations to PHP'),
    instructions: t('Export all your database translations to PHP files'),
    action: 'translations-admin/utilities/export',
    label: t('Export'),
  },
];
const deleteAction = 'translations-admin/utilities/delete';

// The action that is running
const running = ref(null);

// Sent by the control panel (its notifications tell the result), without reloading it
function run (action) {
  if (running.value !== null) {
    return;
  }
  // The router sends the CSRF token
  router.post(getActionUrl(action), {}, {
    preserveScroll: true,
    onStart: () => {
      running.value = action;
    },
    onFinish: () => {
      running.value = null;
    },
  });
}

function deleteAll () {
  if (window.confirm(t('Are you sure you want to delete all database translations? This action is irreversible.'))) {
    run(deleteAction);
  }
}
</script>
