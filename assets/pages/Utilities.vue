<template>
  <CpContainer class="py-lg">
    <!-- Adds the missing messages of the templates, in the chosen categories -->
    <div v-if="canParse" class="parse-utility">
      <h2 class="cp-h2 mb-3">{{ t('Parse templates') }}</h2>
      <p class="mb-3">{{ t('Parse all site templates to add missing translations') }}</p>
      <ChoiceCheckboxes v-model="parseCategories" class="mb-3" :legend="t('Categories')" :options="categories" input-class="parse-category-checkbox"></ChoiceCheckboxes>
      <craft-button type="button" variant="accent" class="parse-btn" :loading="running === parseAction || null"
                    :disabled="running !== null || parseCategories.length === 0 || null" @click="parse">{{ t('Parse') }}</craft-button>
    </div>
    <template v-if="canUsePhpFiles">
      <hr v-if="canParse" class="my-lg">
      <!-- The PHP translation files (e.g. lang/fr/site.php): Craft 6 falls back to the ones of the site category -->
      <craft-callout v-if="ignoredTranslationsFolder" variant="warning" class="mb-3">{{ t('The PHP translation files are in the lang folder. Craft 6 doesn’t read the ones of the @translations folder ({folder}): move them to the lang folder.', { folder: ignoredTranslationsFolder }) }}</craft-callout>
      <div class="py-4 files-utility php-utility">
        <h2 class="cp-h2 mb-3">{{ t('PHP translation files') }}</h2>
        <p class="mb-3">{{ t('Import the translations of the PHP files of the lang folder (e.g. lang/fr/site.php) to the database, or export the translations of the database to them. The import fills the empty translations of the database. The export replaces the files of the chosen categories and languages.') }}</p>
        <div class="files-utility__choices mb-3">
          <ChoiceCheckboxes v-model="phpCategories" :legend="t('Categories')" :options="categories" input-class="php-category-checkbox"></ChoiceCheckboxes>
          <ChoiceCheckboxes v-model="phpLanguages" :legend="t('Languages')" :options="languages" input-class="php-language-checkbox"></ChoiceCheckboxes>
        </div>
        <p v-if="phpReadOnlyLanguages.length > 0" id="php-languages-hint" class="files-utility__hint mb-3">
          {{ t('Uncheck the languages you aren’t allowed to change: {languages}.', { languages: phpReadOnlyLanguages.join(', ') }) }}
        </p>
        <!-- Only where admin changes are allowed (e.g. in development) -->
        <p v-if="phpExportError" id="php-export-hint" class="files-utility__hint mb-3">{{ phpExportError }}</p>
        <div class="flex gap-sm">
          <craft-button type="button" variant="accent" class="php-import-btn" :loading="running === phpImportAction || null"
                        :disabled="running !== null || !canRunPhp || null" :aria-describedby="phpReadOnlyLanguages.length > 0 ? 'php-languages-hint' : null"
                        @click="runPhp(phpImportAction)">{{ t('Import') }}</craft-button>
          <craft-button type="button" class="php-export-btn" :loading="running === phpExportAction || null"
                        :disabled="running !== null || !canRunPhp || phpExportError || null" :aria-describedby="phpExportHints || null"
                        @click="confirmPhpExport">{{ t('Export') }}</craft-button>
        </div>
      </div>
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
          <ChoiceCheckboxes v-model="aiCategories" :legend="t('Categories')" :options="categories" input-class="ai-category-checkbox"></ChoiceCheckboxes>
          <AiLanguagesFields v-model:source="aiSource" v-model:targets="aiTargets" :languages="aiLanguages"></AiLanguagesFields>
          <div class="ai-utility__submit">
            <craft-button type="submit" variant="accent" class="ai-translate-btn" :loading="running === aiAction || null"
                          :disabled="running !== null || aiCategories.length === 0 || aiTargetLanguages.length === 0 || null">{{ t('Translate') }}</craft-button>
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
import { CpContainer, getActionUrl, showError, showNotice, useAppLayout } from '@craftcms/cp';
import { defaultAiTargets, postAction, requestError, translate as t } from '../helpers';
import AiLanguagesFields from '../components/AiLanguagesFields.vue';
import AiJobsStatus from '../components/AiJobsStatus.vue';
import ChoiceCheckboxes from '../components/ChoiceCheckboxes.vue';
import { useAiJobs } from '../aiJobs';

const props = defineProps({
  title: String,
  categories: { type: Array, default: () => [] },
  // The site languages, of the PHP files and the AI translation: {value, label, editable, primary}
  languages: { type: Array, default: () => [] },
  // The folder of the @translations alias of a Craft 5 project, when it isn't lang/ (Craft 6 doesn't read it)
  ignoredTranslationsFolder: { type: String, default: null },
  // The utilities the user can use, with their permissions (and ai.allowed)
  canParse: { type: Boolean, default: true },
  canUsePhpFiles: { type: Boolean, default: true },
  // Why the PHP files can't be exported (where admin changes aren't allowed), or null
  phpExportError: { type: String, default: null },
  // The translation of the empty messages with AI (see UtilitiesController)
  ai: { type: Object, default: () => ({ allowed: false, available: false }) },
});

useAppLayout(() => ({ title: props.title }));

const parseAction = 'translations-admin/utilities/missing';
const parseCategories = ref(props.categories.map(option => option.value));

function parse () {
  run(parseAction, { categories: parseCategories.value });
}

// The import and export of the PHP translation files, for the chosen categories and languages (both need the "Save
// translations" permission: the import saves translations, the export replaces the files the site falls back to)
const phpImportAction = 'translations-admin/utilities/import';
const phpExportAction = 'translations-admin/utilities/export';
const phpCategories = ref(props.categories.map(option => option.value));
// The languages the user can save: the import and the export are refused with the others
const phpLanguages = ref(props.languages.filter(option => option.editable !== false).map(option => option.value));

// The chosen languages the user can't save translations in (see the "Only some languages" permission): not imported or
// exported
const phpReadOnlyLanguages = computed(() => props.languages
  .filter(option => option.editable === false && phpLanguages.value.includes(option.value))
  .map(option => option.label));

const phpExportHints = computed(() => [phpReadOnlyLanguages.value.length > 0 && 'php-languages-hint', props.phpExportError && 'php-export-hint'].filter(Boolean).join(' '));
const canRunPhp = computed(() => phpCategories.value.length > 0 && phpLanguages.value.length > 0 && phpReadOnlyLanguages.value.length === 0);

// The files are replaced: the translations only in them would be lost
function confirmPhpExport () {
  if (window.confirm(t('The export replaces the files of the chosen categories and languages: their translations that aren’t in the database will be lost. Export anyway?'))) {
    runPhp(phpExportAction);
  }
}

// In the order of the clicks: the server puts them in the order of the settings and of the sites
function runPhp (action) {
  run(action, { categories: phpCategories.value, languages: phpLanguages.value });
}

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
const { jobs: aiJobs, watchJob, isWaitingForQueue } = useAiJobs();
const aiLanguages = computed(() => props.languages.map(language => ({ id: language.value, label: language.label, editable: language.editable !== false, primary: language.primary === true })));
const aiCategories = ref(props.categories.map(option => option.value));
// The messages themselves as the source, and the languages other than the primary site's as the targets
const aiSource = ref('');
const aiTargets = ref(defaultAiTargets(aiLanguages.value));
// The source stays chosen as a target, for when another source is chosen
const aiTargetLanguages = computed(() => aiTargets.value.filter(id => id !== aiSource.value));

// Queued: the server answers right away, the translations are saved by the jobs
function translateEmpty () {
  if (running.value !== null || aiCategories.value.length === 0 || aiTargetLanguages.value.length === 0) {
    return;
  }
  running.value = aiAction;
  postAction(aiAction, { categories: aiCategories.value, sourceLanguage: aiSource.value, targetLanguages: aiTargetLanguages.value })
    .then((response) => {
      if (response.data.success) {
        showNotice(response.data.message);
        // Some categories failed (with a queue that runs the jobs right away)
        if (response.data.error) {
          showError(response.data.error);
        }
        // A job per category
        for (const job of response.data.jobs) {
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
.files-utility__choices {
  display: flex;
  flex-wrap: wrap;
  gap: var(--c-spacing-xl);
}

.files-utility__hint {
  color: var(--c-text-quiet);
}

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
