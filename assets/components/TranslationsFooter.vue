<template>
  <!-- Like the footer of Craft's element indexes: the selection and its actions, or the count, with the pagination -->
  <div class="translations-footer">
    <AiJobsStatus v-if="aiPermission" class="translations-footer__ai" :jobs="aiJobs" :is-waiting-for-queue="isWaitingForQueue"></AiJobsStatus>
    <BulkActionsBar v-if="checkedSourceMessages.length > 0" :selected-count="checkedSourceMessages.length" :actions="bulkActions"
                    @clear="clearSelection">
      <template #center>
        <PaginationControls controls-only v-bind="pagination" @page-change="setPage($event + 1)"></PaginationControls>
      </template>
    </BulkActionsBar>
    <div v-else class="translations-footer__bar">
      <PaginationControls class="translations-footer__pagination" v-bind="pagination"
                          :item-label="t('translation')" :items-label="t('translations')"
                          enable-adjust-page-size :page-size-options="PER_PAGE_OPTIONS" :page-size-label="t('Translations per page')"
                          @page-change="setPage($event + 1)" @page-size-change="store.dispatch('updatePerPage', $event)"></PaginationControls>
      <craft-button v-if="addPermission && copiedMessages.length > 0 && copiedMessagesCategory !== category"
                    type="button" size="small" icon="paste" class="paste-btn"
                    :disabled="isAdding || null" @click="!isAdding && pasteMessages()">
        {{ t('Paste translations') }}
      </craft-button>
    </div>
    <AiTranslateModal v-if="aiPermission" :open="aiModalOpen" :busy="isQueuingAi" :count="checkedSourceMessages.length"
                      :languages="aiLanguages" @close="aiModalOpen = false" @submit="translateWithAi"></AiTranslateModal>
  </div>
</template>

<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { useStore } from 'vuex';
import { BulkActionsBar, PaginationControls, showError, showNotice, showSuccess } from '@craftcms/cp';
import { clone, postAction, requestError, translate as t } from '../helpers';
import { copiedMessages, copiedMessagesCategory, PER_PAGE_OPTIONS } from '../store/TranslationsStore';
import AiTranslateModal from './AiTranslateModal.vue';
import AiJobsStatus from './AiJobsStatus.vue';
import { useAiJobs } from '../aiJobs';

const props = defineProps({
  // Also pastes copied messages with their translations
  addPermission: Boolean,
  deletePermission: Boolean,
  // Translate with AI: the permissions, and an AI provider for the plugin's task
  aiPermission: Boolean,
});

const store = useStore();

// Whether the page is still displayed: a request completing after the page was left (e.g. with Back) mustn't change the
// next page's store
let isMounted = true;
onBeforeUnmount(() => {
  isMounted = false;
});

const isAdding = computed(() => store.state.isAdding);
const isDeleting = computed(() => store.state.isDeleting);

const page = computed(() => store.state.page);
const perPage = computed(() => store.state.perPage);
const category = computed(() => store.state.category);
const filteredSourceMessages = computed(() => store.state.filteredSourceMessages);
const checkedSourceMessages = computed(() => store.state.checkedSourceMessages);
const displayedSourceMessages = computed(() => store.getters.displayedSourceMessages);

// The positions of the first and last displayed messages (e.g. 41-80 on the second page)
const firstDisplayed = computed(() => displayedSourceMessages.value.length > 0 ? (page.value - 1) * perPage.value + 1 : 0);
const lastDisplayed = computed(() => (page.value - 1) * perPage.value + displayedSourceMessages.value.length);
const pageCount = computed(() => Math.ceil(filteredSourceMessages.value.length / perPage.value));
// The first page is shown even when no message matches the filters
const lastPage = computed(() => Math.max(pageCount.value, 1));
// The props of Craft's pagination (its page index starts at 0)
const pagination = computed(() => ({
  pageIndex: page.value - 1,
  pageSize: perPage.value,
  pageCount: lastPage.value,
  from: firstDisplayed.value,
  to: lastDisplayed.value,
  total: filteredSourceMessages.value.length,
}));

// The actions of the selected messages, in the menu of the selection bar
const bulkActions = computed(() => [
  ...(props.aiPermission ? [{ label: t('Translate with AI…'), icon: 'language', onClick: openAiModal }] : []),
  ...(props.addPermission ? [{ label: t('Copy translations'), icon: 'copy', onClick: copyMessages }] : []),
  ...(props.deletePermission ? [{ label: t('Delete'), icon: 'trash', variant: 'danger', disabled: isDeleting.value, onClick: deleteMessages }] : []),
]);

// The translations with AI queued by the user: once one is done, the translations are loaded again (the changes are kept)
const { jobs: aiJobs, watchJob, isWaitingForQueue } = useAiJobs({
  onDone (job) {
    showSuccess(t('The translation with AI is done.'));
    if (!job.category || job.category === category.value) {
      store.commit('requestRefresh');
    }
  },
  onFailed (job) {
    showError(job.error ? t('The translation with AI failed: {error}', { error: job.error }) : t('The translation with AI failed.'));
    // The translations saved before the failure
    if (!job.category || job.category === category.value) {
      store.commit('requestRefresh');
    }
  },
});

const aiModalOpen = ref(false);

// The AI translates the saved translations, and saves its own: not the selected messages with unsaved changes (they'd be
// translated from the old text, and the AI's translations would then look changed by someone else)
function openAiModal () {
  const ids = new Set(checkedSourceMessages.value.map(String));
  const hasChanges = [store.state.modifiedMessages, store.state.savingMessages]
    .some(messages => Object.values(messages).some(items => Object.keys(items).some(id => ids.has(id))));
  if (hasChanges) {
    showError(t('Save the changes of the selected messages before translating them with AI.'));
    return;
  }
  aiModalOpen.value = true;
}
const isQueuingAi = ref(false);
const aiLanguages = computed(() => store.state.languages.map(language => ({ id: language.id, label: language.displayName, editable: language.editable !== false, primary: language.primary === true })));

// Queued: the server answers right away, the translations are saved by the job
function translateWithAi ({ sourceLanguage, targetLanguages, overwrite }) {
  isQueuingAi.value = true;
  // The category of the messages, also when another one is shown before the answer
  const aiCategory = category.value;
  postAction('translations-admin/messages/translate-with-ai', {
    category: aiCategory,
    sourceMessageId: [...checkedSourceMessages.value],
    sourceLanguage,
    targetLanguages,
    overwrite,
  })
    .then((response) => {
      if (response.data.success) {
        showNotice(response.data.message);
        aiModalOpen.value = false;
        if (response.data.jobId) {
          watchJob(response.data.jobId, aiCategory);
        } else if (isMounted && aiCategory === category.value) {
          // Not tracked (e.g. run right away by the sync queue): the translations it saved are loaded
          store.commit('requestRefresh');
        }
      } else {
        showError(response.data.error || t('The translation with AI couldn’t be queued.'));
      }
    })
    .catch((error) => {
      showError(requestError(error, t('The translation with AI couldn’t be queued.')));
    })
    .finally(() => {
      isQueuingAi.value = false;
    });
}

function clearSelection () {
  store.commit('setCheckedSourceMessages', []);
}

watch(lastPage, () => {
  if (page.value > lastPage.value) {
    setPage(lastPage.value);
  }
});

function setPage (value) {
  store.commit('setPage', value);
}

function deleteMessages () {
  if (isDeleting.value) {
    return;
  }
  const sourceMessageIds = [...checkedSourceMessages.value];
  if (!confirm(t('Are you sure you want to delete {count, plural, =1{the selected translation} other{the # selected translations}}?', { count: sourceMessageIds.length }))) {
    return;
  }

  store.commit('setIsDeleting', true);
  const deleteCategory = category.value;

  postAction('translations-admin/messages/delete', { sourceMessageId: sourceMessageIds })
    .then((response) => {
      // The ones deleted, also when some weren't (e.g. with translations in languages the user can't change)
      const deletedIds = response.data.deleted ?? (response.data.success ? sourceMessageIds : []);
      if (response.data.success) {
        showSuccess(t('{count, plural, =1{Translation deleted} other{# translations deleted}}', { count: deletedIds.length }));
      } else {
        showError(response.data.error || t('{count, plural, =1{Translation not deleted} other{Translations not deleted}}', { count: sourceMessageIds.length }));
      }
      // Not the list and selection of another category, if it was changed during the request
      if (deletedIds.length > 0 && isMounted && deleteCategory === category.value) {
        store.dispatch('removeSourceMessages', deletedIds);
        // The changes of the deleted messages can't be saved anymore
        store.dispatch('forgetModifiedMessages', { sourceMessageIds: deletedIds });
        const deleted = new Set(deletedIds);
        store.commit('setCheckedSourceMessages', store.state.checkedSourceMessages.filter(id => !deleted.has(id)));
      }
    })
    .catch((error) => {
      showError(requestError(error, t('{count, plural, =1{Translation not deleted} other{Translations not deleted}}', { count: sourceMessageIds.length })));
    })
    .finally(() => {
      if (isMounted) {
        store.commit('setIsDeleting', false);
      }
    });
}

function copyMessages () {
  // The saved translations: the unsaved changes can still be discarded (e.g. by changing category)
  const checkedIds = new Set(checkedSourceMessages.value);
  copiedMessages.value = clone(store.state.originalSourceMessages.filter(s => checkedIds.has(s.id)));
  copiedMessagesCategory.value = category.value;
  showNotice(t('Translations copied'));
}

function pasteMessages () {
  // Not twice: the second request would report the messages as already in the category
  if (isAdding.value) {
    return;
  }
  store.commit('setIsAdding', true);

  const pasteCategory = category.value;
  const sourceMessages = copiedMessages.value.map(s => ({ message: s.message, languages: s.languages }));

  postAction('translations-admin/messages/add-multiple', { category: pasteCategory, sourceMessages })
    .then((response) => {
      if (response.data.success) {
        // The messages already in the category are skipped
        const skipped = sourceMessages.length - response.data.sourceMessages.length;
        showSuccess(skipped > 0
          ? t('Translations pasted, except {count, plural, =1{one message} other{# messages}} already in the category.', { count: skipped })
          : t('Translations pasted'));
        // The translations of the languages the user can't save aren't pasted
        const skippedLanguages = (response.data.skippedLanguages ?? [])
          .map(id => store.state.languages.find(language => language.id === id)?.displayName ?? id);
        if (skippedLanguages.length > 0) {
          showNotice(t('The translations in {languages} weren’t pasted: you aren’t allowed to save them.', { languages: skippedLanguages.join(', ') }));
        }
        // Not in the list of another category, if it was changed during the request
        if (isMounted && pasteCategory === category.value) {
          store.dispatch('addSourceMessages', response.data.sourceMessages);
        }
      } else {
        showError(response.data.error || t('Translations not pasted, the messages are already in the category.'));
      }
      // Pasting them again would give the same result (e.g. when they're all in the category already)
      copiedMessages.value = [];
      copiedMessagesCategory.value = '';
    })
    .catch((error) => {
      // The copied messages are kept, to try again
      showError(requestError(error, t('Translations not pasted')));
    })
    .finally(() => {
      if (isMounted) {
        store.commit('setIsAdding', false);
      }
    });
}

</script>

<style scoped>
.translations-footer {
  width: 100%;
  min-height: var(--c-size-control-md);
  font-variant-numeric: tabular-nums;
}

.translations-footer__ai {
  padding-block-end: var(--c-spacing-sm);
}

.translations-footer__bar {
  display: flex;
  align-items: center;
  gap: var(--c-spacing-md);
}

.translations-footer__pagination {
  flex: 1;
}

/* On small screens, Craft's bars wrap instead of overflowing: the selection and the actions, then the pagination */
@media (max-width: 767px) {
  .translations-footer :deep(.bulk-actions-bar) {
    grid-template-columns: minmax(0, 1fr) auto;
    row-gap: var(--c-spacing-sm);
  }

  .translations-footer :deep(.bulk-actions-bar__center) {
    grid-row: 2;
    grid-column: 1 / -1;
    justify-self: center;
  }

  .translations-footer__bar {
    flex-wrap: wrap;
  }

  /* With a gap between the parts on a line (e.g. the count and "Translations per page" with a single page) */
  .translations-footer__pagination {
    flex-wrap: wrap;
    justify-content: center;
    gap: var(--c-spacing-sm) var(--c-spacing-md);
  }
}
</style>

<style>
/* The footer of the page, pinned at the bottom like the footer of the element indexes */
#footer:has(.translations-footer) {
  display: block;
  position: sticky;
  bottom: 0;
  z-index: 1;
  margin-block-start: var(--c-spacing-lg);
  padding-block: var(--c-spacing-md);
  background-color: var(--c-surface-default);
  border-top: 1px solid var(--c-color-border-quiet);
}
</style>
