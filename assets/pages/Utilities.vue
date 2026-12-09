<template>
  <CpContainer class="py-lg">
    <!-- Adds the missing messages of the templates, in the chosen categories -->
    <div v-if="canParse" class="parse-utility">
      <h2 class="cp-h2 mb-3">{{ t('Parse templates') }}</h2>
      <p class="mb-3">{{ t('Parse all site templates to add missing translations') }}</p>
      <div v-if="categories.length > 1" class="mb-3">
        <ChoiceCheckboxes v-model="parseCategories" :legend="t('Categories')" :options="categories" input-class="parse-category-checkbox"></ChoiceCheckboxes>
      </div>
      <craft-button type="button" variant="accent" class="parse-btn" :loading="running === parseAction || null"
                    :disabled="running !== null || parseCategories.length === 0 || null" @click="parse">{{ t('Parse') }}</craft-button>
    </div>
    <template v-if="canUsePhpFiles">
      <hr v-if="canParse" class="my-lg">
      <!-- The PHP translation files (e.g. lang/fr/site.php): Craft 6 falls back to the ones of the site category -->
      <craft-callout v-if="ignoredTranslationsFolder" variant="warning" class="mb-3">{{ t('The PHP translation files are in the lang folder. Craft 6 doesn’t read the ones of the @translations folder ({folder}): move them to the lang folder.', { folder: ignoredTranslationsFolder }) }}</craft-callout>
      <FilesUtility name="php" :heading="t('PHP translation files')"
                    :instructions="t('Import the translations of the PHP files of the lang folder (e.g. lang/fr/site.php) to the database, or export the translations of the database to them. The import fills the empty translations of the database. The export replaces the files of the chosen categories and languages.')"
                    :categories="categories" :languages="languages" :import-action="phpImportAction" :export-action="phpExportAction"
                    :running="running" @run="run"></FilesUtility>
    </template>

    <template v-if="ai.allowed">
      <hr v-if="canParse || canUsePhpFiles" class="my-lg">
      <!-- Translates the empty messages with AI, in the queue -->
      <div class="py-4 ai-utility">
        <h2 class="cp-h2 mb-3">{{ t('Translate empty messages with AI') }}</h2>
        <p class="mb-3">{{ t('Translate the messages without a translation in the chosen languages, with the AI provider of Settings → AI. The translations are saved in the queue.') }}</p>
        <div v-if="!ai.available" class="mb-3">
          <craft-callout variant="warning">{{ t('No AI provider is available for translating: choose one in Settings → AI.') }}</craft-callout>
        </div>
        <form v-else class="ai-utility__form" @submit.prevent="translateEmpty">
          <ChoiceCheckboxes v-if="ai.categories.length > 1" v-model="aiCategories" :legend="t('Categories')" :options="ai.categories" input-class="ai-category-checkbox"></ChoiceCheckboxes>
          <AiLanguagesFields v-model:source="aiSource" v-model:targets="aiTargets" :languages="aiLanguages"></AiLanguagesFields>
          <div class="ai-utility__submit">
            <craft-button type="submit" variant="accent" class="ai-translate-btn" :loading="running === aiAction || null"
                          :disabled="running !== null || aiCategories.length === 0 || aiTargets.length === 0 || null">{{ t('Translate') }}</craft-button>
            <AiJobsStatus :jobs="aiJobs" :is-waiting-for-queue="isWaitingForQueue"></AiJobsStatus>
          </div>
        </form>
      </div>
    </template>
  </CpContainer>
</template>

<script setup>
import { computed, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { CpContainer, getActionUrl, showError, showNotice, showSuccess, useAppLayout } from '@craftcms/cp';
import { defaultAiTargets, postAction, requestError, translate as t } from '../helpers';
import AiLanguagesFields from '../components/AiLanguagesFields.vue';
import AiJobsStatus from '../components/AiJobsStatus.vue';
import ChoiceCheckboxes from '../components/ChoiceCheckboxes.vue';
import FilesUtility from '../components/FilesUtility.vue';
import { useAiJobs } from '../aiJobs';

const props = defineProps({
  title: String,
  categories: { type: Array, default: () => [] },
  // The site languages, of the PHP files: {value, label, editable}
  languages: { type: Array, default: () => [] },
  // The folder of the @translations alias of a Craft 5 project, when it isn't lang/ (Craft 6 doesn't read it)
  ignoredTranslationsFolder: { type: String, default: null },
  // The utilities the user can use, with their permissions (and ai.allowed)
  canParse: { type: Boolean, default: true },
  canUsePhpFiles: { type: Boolean, default: true },
  // The translation of the empty messages with AI (see UtilitiesController)
  ai: { type: Object, default: () => ({ allowed: false, available: false, categories: [], languages: [] }) },
});

useAppLayout(() => ({ title: props.title }));


const parseAction = 'translations-admin/utilities/missing';
const parseCategories = ref(props.categories.map(option => option.value));

// The chosen categories, in the order of the options
function chosenCategories (options, chosen) {
  return options.map(option => option.value).filter(value => chosen.includes(value));
}

function parse () {
  run(parseAction, { categories: chosenCategories(props.categories, parseCategories.value) });
}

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
    // Keeps the chosen categories and languages for the next action (the response redirects back to the page)
    preserveState: true,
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
const aiLanguages = computed(() => props.ai.languages.map(language => ({ id: language.value, label: language.label, editable: language.editable !== false, primary: language.primary === true })));
const aiCategories = ref(props.ai.categories.map(option => option.value));
// The messages themselves as the source, and the languages other than the primary site's as the targets
const aiSource = ref('');
const aiTargets = ref(defaultAiTargets(aiLanguages.value));

// Queued: the server answers right away, the translations are saved by the jobs
function translateEmpty () {
  if (running.value !== null || aiCategories.value.length === 0 || aiTargets.value.length === 0) {
    return;
  }
  running.value = aiAction;
  postAction(aiAction, { categories: chosenCategories(props.ai.categories, aiCategories.value), sourceLanguage: aiSource.value, targetLanguages: aiTargets.value })
    .then((response) => {
      if (response.data.success) {
        showNotice(response.data.message);
        // Some categories failed (with a queue that runs the jobs right away)
        if (response.data.error) {
          showError(response.data.error);
        }
        // A job per category
        for (const job of response.data.jobs ?? []) {
          watchJob(job.id, job.category);
        }
      } else {
        showError(response.data.error || t('The translation with AI couldn’t be queued.'));
      }
    })
    .catch((error) => {
      showError(requestError(error, t('The translation with AI couldn’t be queued.')));
    })
    .finally(() => {
      running.value = null;
    });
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
