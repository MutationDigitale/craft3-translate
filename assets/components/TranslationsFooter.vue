<template>
  <div class="translations-footer">
    <div id="count-container" class="translations-footer__count page-info">{{ pageInfo }}</div>

    <!-- Also with a single page, like the previous versions (the buttons are disabled) -->
    <nav class="translations-footer__pagination" :aria-label="t('Pagination')">
        <craft-button type="button" variant="plain" size="small" icon="angles-left" class="page-first"
                      :aria-label="t('First Page')" :title="t('First Page')"
                      :disabled="page === 1 || null" @click="page !== 1 && setPage(1)"></craft-button>
        <craft-button type="button" variant="plain" size="small" icon="chevron-left" class="prev-page"
                      :aria-label="t('Previous Page')" :title="t('Previous Page')"
                      :disabled="page === 1 || null" @click="page !== 1 && setPage(page - 1)"></craft-button>
        <craft-button v-for="pageNumber in visiblePages"
                      v-bind:key="pageNumber"
                      type="button"
                      size="small"
                      class="page-number"
                      :variant="pageNumber === page ? 'fill' : 'plain'"
                      :class="{'active': pageNumber === page}"
                      :aria-current="pageNumber === page ? 'page' : null"
                      @click="setPage(pageNumber)">{{ pageNumber }}</craft-button>
        <craft-button type="button" variant="plain" size="small" icon="chevron-right" class="next-page"
                      :aria-label="t('Next Page')" :title="t('Next Page')"
                      :disabled="page >= lastPage || null" @click="page < lastPage && setPage(page + 1)"></craft-button>
        <craft-button type="button" variant="plain" size="small" icon="angles-right" class="page-last"
                      :aria-label="t('Last Page')" :title="t('Last Page')"
                      :disabled="page >= lastPage || null" @click="page < lastPage && setPage(lastPage)"></craft-button>
    </nav>

    <div class="translations-footer__actions">
      <craft-button v-show="checkedSourceMessages.length === 0 && copiedMessages.length > 0 && copiedMessagesCategory !== category"
                    v-if="addPermission"
                    type="button"
                    icon="paste"
                    class="paste-btn"
                    :disabled="isAdding || null"
                    @click="!isAdding && pasteMessages()">
        {{ t('Paste translations') }}
      </craft-button>
      <craft-button v-show="checkedSourceMessages.length > 0"
                    v-if="addPermission"
                    type="button"
                    icon="copy"
                    class="copy-btn"
                    @click="copyMessages()">
        {{ t('Copy translations') }}
      </craft-button>
      <craft-button v-show="checkedSourceMessages.length > 0"
                    v-if="deletePermission"
                    type="button"
                    variant="danger"
                    icon="trash"
                    class="delete-btn"
                    :disabled="isDeleting || null"
                    @click="!isDeleting && deleteMessages()">
        {{ t('Delete') }}
      </craft-button>
      <craft-button v-if="exportPermission" type="button" icon="download" class="export-btn"
                    :disabled="isExporting || null" :loading="isExporting || null" @click="!isExporting && exportMessages()">
        {{ t('Export') }}
      </craft-button>
    </div>

  </div>
</template>

<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { useStore } from 'vuex';
import { showError, showNotice, showSuccess } from '@craftcms/cp';
import { clone, downloadFile, postAction, useCraft } from '../helpers';

defineProps({
  addPermission: Boolean,
  deletePermission: Boolean,
  exportPermission: Boolean,
});

const store = useStore();

// Whether the page is still displayed: a request completing after the page was left (e.g. with Back) mustn't change the
// next page's store
let isMounted = true;
onBeforeUnmount(() => {
  isMounted = false;
});
const { t } = useCraft();

const copiedMessages = ref([]);
const copiedMessagesCategory = ref('');
const isExporting = ref(false);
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
// One text, so translators can change the word order (e.g. "41-80 of 100 translations")
const pageInfo = computed(() => t('{first}-{last} of {total, plural, =1{# translation} other{# translations}}', {
  first: firstDisplayed.value,
  last: lastDisplayed.value,
  total: filteredSourceMessages.value.length,
}));
const pageCount = computed(() => Math.ceil(filteredSourceMessages.value.length / perPage.value));
// The first page is shown even when no message matches the filters
const lastPage = computed(() => Math.max(pageCount.value, 1));
// The 2 pages before the current one and the 3 after it
const visiblePages = computed(() => {
  const pages = [];
  for (let pageNumber = Math.max(page.value - 2, 1); pageNumber <= Math.min(page.value + 3, pageCount.value); pageNumber++) {
    pages.push(pageNumber);
  }
  return pages;
});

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
      if (response.data.success) {
        showSuccess(t('{count, plural, =1{Translation deleted} other{# translations deleted}}', { count: sourceMessageIds.length }));
        // Not the list and selection of another category, if it was changed during the request
        if (isMounted && deleteCategory === category.value) {
          store.dispatch('removeSourceMessages', sourceMessageIds);
          // The changes of the deleted messages can't be saved anymore
          store.dispatch('forgetModifiedMessages', { sourceMessageIds });
          store.commit('setCheckedSourceMessages', []);
        }
      } else {
        showError(t('{count, plural, =1{Translation not deleted} other{Translations not deleted}}', { count: sourceMessageIds.length }));
      }
    })
    .catch(() => {
      showError(t('{count, plural, =1{Translation not deleted} other{Translations not deleted}}', { count: sourceMessageIds.length }));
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
    .catch(() => {
      // The copied messages are kept, to try again
      showError(t('Translations not pasted'));
    })
    .finally(() => {
      if (isMounted) {
        store.commit('setIsAdding', false);
      }
    });
}

function exportMessages () {
  isExporting.value = true;

  const data = {
    category: category.value,
  };

  // The selected messages, or the whole category
  if (checkedSourceMessages.value.length > 0) {
    data.sourceMessageId = [...checkedSourceMessages.value];
  }

  downloadFile('translations-admin/export/export', data)
    .catch(() => {
      showError(t('Translations could not be exported'));
    })
    .finally(() => {
      isExporting.value = false;
    });
}
</script>

<style scoped>
.translations-footer {
  /* Like the footer of Craft's indexes: the count, the pagination in the middle, and the actions */
  display: grid;
  grid-template-columns: minmax(max-content, 1fr) auto minmax(max-content, 1fr);
  align-items: center;
  gap: var(--c-spacing-md) var(--c-spacing-lg);
  width: 100%;
  min-height: var(--c-size-control-md);
}

.translations-footer__count {
  justify-self: start;
  font-variant-numeric: tabular-nums;
}

.translations-footer__pagination {
  display: flex;
  margin: 0;
  align-items: center;
  justify-self: center;
  gap: var(--c-spacing-xs);
}

.translations-footer__pagination craft-button {
  min-width: var(--c-size-control-sm);
}

.translations-footer__actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: flex-end;
  justify-self: end;
  gap: var(--c-spacing-md);
}

@media (max-width: 767px) {
  .translations-footer {
    grid-template-columns: 1fr;
    justify-items: center;
  }

  .translations-footer__count,
  .translations-footer__actions {
    justify-self: center;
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
