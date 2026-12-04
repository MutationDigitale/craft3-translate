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

    <!-- The PHP translation files (e.g. lang/fr/site.php): Craft 6 falls back to the ones of the site category -->
    <FilesUtility name="php" :heading="t('PHP translation files')"
                  :instructions="t('Import the translations of the PHP files of the lang folder (e.g. lang/fr/site.php) to the database, or export the translations of the database to them. The import fills the empty translations of the database. The export replaces the files of the chosen categories and languages.')"
                  :categories="categories" :languages="languages" :import-action="phpImportAction" :export-action="phpExportAction"
                  :running="running" @run="run"></FilesUtility>
    <hr class="my-lg">

    <template v-if="ai.allowed">
      <!-- Translates the empty messages with AI, in the queue -->
      <div class="py-4 ai-utility">
        <h2 class="cp-h2 mb-3">{{ t('Translate empty messages with AI') }}</h2>
        <p class="mb-3">{{ t('Translate the messages without a translation in the chosen languages, with the AI provider of Settings → AI. The translations are saved in the queue.') }}</p>
        <div v-if="!ai.available" class="mb-3">
          <craft-callout variant="warning">{{ t('No AI provider is available for translating: choose one in Settings → AI.') }}</craft-callout>
        </div>
        <form v-else class="ai-utility__form" @submit.prevent="translateEmpty">
          <craft-select :label="t('Category')">
            <select slot="input" class="form-control ai-category-select" v-model="aiCategory">
              <option value="">{{ t('All categories') }}</option>
              <option v-for="option in ai.categories" :key="option.value" :value="option.value">{{ option.label }}</option>
            </select>
          </craft-select>
          <AiLanguagesFields v-model:source="aiSource" v-model:targets="aiTargets" :languages="aiLanguages"></AiLanguagesFields>
          <div class="ai-utility__submit">
            <craft-button type="submit" variant="accent" class="ai-translate-btn" :loading="running === aiAction || null"
                          :disabled="running !== null || aiTargets.length === 0 || null">{{ t('Translate') }}</craft-button>
            <AiJobsStatus :jobs="aiJobs" :is-waiting-for-queue="isWaitingForQueue"></AiJobsStatus>
          </div>
        </form>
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
import { computed, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { CpContainer, getActionUrl, showError, showNotice, showSuccess, useAppLayout } from '@craftcms/cp';
import { postAction, translate as t } from '../helpers';
import AiLanguagesFields from '../components/AiLanguagesFields.vue';
import AiJobsStatus from '../components/AiJobsStatus.vue';
import FilesUtility from '../components/FilesUtility.vue';
import { useAiJobs } from '../aiJobs';

const props = defineProps({
  title: String,
  categories: { type: Array, default: () => [] },
  // The site languages, of the PHP files: {value, label, editable}
  languages: { type: Array, default: () => [] },
  // The translation of the empty messages with AI (see UtilitiesController)
  ai: { type: Object, default: () => ({ allowed: false, available: false, categories: [], languages: [] }) },
});

useAppLayout(() => ({ title: props.title }));


const utilities = [
  {
    heading: t('Parse templates'),
    instructions: t('Parse all site templates to add missing translations'),
    action: 'translations-admin/utilities/missing',
    label: t('Parse'),
  },
];
const deleteAction = 'translations-admin/utilities/delete';
const phpImportAction = 'translations-admin/utilities/import';
const phpExportAction = 'translations-admin/utilities/export';

// The action that is running
const running = ref(null);

// Sent by the control panel (its notifications tell the result), without reloading it
function run (action, data = {}) {
  if (running.value !== null) {
    return;
  }
  // The router sends the CSRF token
  router.post(getActionUrl(action), data, {
    preserveScroll: true,
    onStart: () => {
      running.value = action;
    },
    onFinish: () => {
      running.value = null;
    },
  });
}

const aiAction = 'translations-admin/utilities/translate-empty';
// The progress of the queued translations, and a notice once they're done
const { jobs: aiJobs, watchJob, isWaitingForQueue } = useAiJobs({
  onDone () {
    showSuccess(t('The translation with AI is done.'));
  },
  onFailed (job) {
    showError(job.error ? t('The translation with AI failed: {error}', { error: job.error }) : t('The translation with AI failed.'));
  },
});
const aiLanguages = computed(() => props.ai.languages.map(language => ({ id: language.value, label: language.label, editable: language.editable !== false })));
const aiCategory = ref('');
// The messages themselves as the source, and the languages other than the first one (usually the language of the
// messages) as the targets
const aiSource = ref('');
const aiTargets = ref(aiLanguages.value.slice(1).filter(language => language.editable).map(language => language.id));

// Queued: the server answers right away, the translations are saved by the jobs
function translateEmpty () {
  if (running.value !== null || aiTargets.value.length === 0) {
    return;
  }
  running.value = aiAction;
  postAction(aiAction, { category: aiCategory.value, sourceLanguage: aiSource.value, targetLanguages: aiTargets.value })
    .then((response) => {
      if (response.data.success) {
        showNotice(response.data.message);
        const category = aiCategory.value;
        for (const jobId of response.data.jobIds ?? []) {
          watchJob(jobId, category);
        }
      } else {
        showError(response.data.error || t('The translation with AI couldn’t be queued.'));
      }
    })
    .catch(() => {
      showError(t('The translation with AI couldn’t be queued.'));
    })
    .finally(() => {
      running.value = null;
    });
}

function deleteAll () {
  if (window.confirm(t('Are you sure you want to delete all database translations? This action is irreversible.'))) {
    run(deleteAction);
  }
}
</script>

<style scoped>
.ai-utility__submit {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--c-spacing-md);
}

.ai-utility__form {
  display: grid;
  gap: var(--c-spacing-lg);
  max-width: 32rem;
}
</style>
