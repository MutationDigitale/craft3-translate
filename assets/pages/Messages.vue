<template>
  <CpContainer class="py-lg translations-admin-page">
    <div class="translations-admin-layout" :class="{'translations-admin-layout--categories': categories.length > 1}">
      <aside v-if="categories.length > 1" class="translations-admin-layout__sidebar">
        <!-- On small screens, the categories are behind a toggle, like the sidebar of the control panel -->
        <craft-button type="button" class="categories-toggle" :icon="categoriesOpen ? 'chevron-up' : 'chevron-down'"
                      :aria-expanded="categoriesOpen ? 'true' : 'false'" aria-controls="translations-categories"
                      @click="categoriesOpen = !categoriesOpen">
          {{ t('Categories') }}: {{ category }}
        </craft-button>
        <div id="translations-categories" class="categories-list" :class="{'categories-list--open': categoriesOpen}">
          <TranslationsMenu :categories="categories"></TranslationsMenu>
        </div>
      </aside>
      <div class="translations-admin-layout__main">
        <TranslationsToolbar :add-permission="permissions.add" :save-permission="permissions.save"></TranslationsToolbar>
        <TranslationsList :current-category="category" :save-permission="permissions.save"></TranslationsList>
        <div id="footer">
          <TranslationsFooter :add-permission="permissions.add"
                              :delete-permission="permissions.delete"
                              :export-permission="permissions.export"></TranslationsFooter>
        </div>
      </div>
    </div>
  </CpContainer>
</template>

<script setup>
import { onBeforeUnmount, provide, reactive, ref, watch } from 'vue';
import { router, useRemember } from '@inertiajs/vue3';
import { CpContainer, showNotice, useAppLayout } from '@craftcms/cp';
import { translate as t } from '../helpers';
import { providePageGlobals } from './usePage';
import { keepChanges, resetStore, store } from '../store/TranslationsStore';
import TranslationsFooter from '../components/TranslationsFooter.vue';
import TranslationsList from '../components/TranslationsList.vue';
import TranslationsMenu from '../components/TranslationsMenu.vue';
import TranslationsToolbar from '../components/TranslationsToolbar.vue';

// The messages page: an Inertia page of the control panel, so it's opened without reloading the control panel
const props = defineProps({
  title: String,
  categories: { type: Array, default: () => [] },
  category: String,
  categoriesUrl: String,
  permissions: { type: Object, default: () => ({}) },
});

useAppLayout(() => ({ title: props.title }));

// A new page: the store is kept by the control panel between its pages
resetStore();

// The search and the sort are kept in the history entry: Back and Forward create the page again, and restore them, like the
// previous versions kept them when going back to a category
// (a reactive object: Inertia returns a ref for a plain one)
const remembered = useRemember(reactive({ search: '', sortProperty: 'message', sortDirection: 'asc' }), 'translations-admin:messages');
store.commit('setSearch', remembered.search);
store.commit('setSortProperty', remembered.sortProperty);
store.commit('setSortDirection', remembered.sortDirection);
watch(() => [store.state.search, store.state.sortProperty, store.state.sortDirection], ([search, sortProperty, sortDirection]) => {
  Object.assign(remembered, { search, sortProperty, sortDirection });
});

provide('store', store);
providePageGlobals();

// The categories toggle of the small screens, closed after choosing one
const categoriesOpen = ref(false);

// Another category of the menu (an Inertia visit keeping the page)
watch(() => props.category, (category) => {
  store.commit('setCategory', category);
  categoriesOpen.value = false;
});

// Whether a visit stays on the messages page (another category): the changes being saved aren't lost then
function isMessagesPageUrl (url) {
  const path = new URL(url, window.location.href).pathname.replace(/\/+$/, '');
  const base = new URL(props.categoriesUrl, window.location.href).pathname.replace(/\/+$/, '');
  return path === base || path.startsWith(base + '/') && props.categories.some(cat => path === `${base}/${cat}`);
}

// Whether leaving for a URL would lose changes: the unsaved ones, and also the ones being saved when the page is left
function wouldLoseChanges (url) {
  return isMessagesPageUrl(url) ? store.getters.hasUnsavedChanges : store.getters.hasPendingChanges;
}

function confirmLeave () {
  return window.confirm(t('You have unsaved changes. Are you sure you want to leave?'));
}

// Leaving the unsaved changes was confirmed: they aren't kept when the page is left
let leaveConfirmed = false;

// The links and the menu (Inertia visits)
const removeBeforeListener = router.on('before', (event) => {
  const visit = event.detail.visit;
  // Not the background reloads of the current page (e.g. the Refresh button of the alerts), like Craft's own guards
  if (visit.method !== 'get' || visit.prefetch || visit.async || visit.only?.length || visit.except?.length) {
    return;
  }
  if (!wouldLoseChanges(visit.url)) {
    return;
  }
  if (confirmLeave()) {
    leaveConfirmed = true;
  } else {
    event.preventDefault();
  }
});

// Back and Forward: Inertia shows the page of the history entry without a `before` event (the page is created again), so
// they're confirmed with the Navigation API of the browser. The browser only lets the page cancel them when the user
// interacted with it since the last one (e.g. typed a translation): otherwise, or without the Navigation API, the unsaved
// changes are kept, and restored when the category is opened again.
const navigation = window.navigation;

function onNavigate (event) {
  if (event.navigationType !== 'traverse' || !event.cancelable || !wouldLoseChanges(event.destination.url)) {
    return;
  }
  if (confirmLeave()) {
    leaveConfirmed = true;
  } else {
    event.preventDefault();
  }
}

navigation?.addEventListener('navigate', onNavigate);

// The page stays (e.g. another category of the menu): a confirmation is only for its visit
watch(() => props.category, () => {
  leaveConfirmed = false;
});

// The browser can cancel the request
function onBeforeUnload (event) {
  if (store.getters.hasPendingChanges) {
    event.preventDefault();
    event.returnValue = '';
  }
}
window.addEventListener('beforeunload', onBeforeUnload);

onBeforeUnmount(() => {
  removeBeforeListener();
  navigation?.removeEventListener('navigate', onNavigate);
  window.removeEventListener('beforeunload', onBeforeUnload);

  // Left without confirming (a Back or Forward that couldn't be canceled): the unsaved changes are kept for the category
  if (!leaveConfirmed && store.getters.hasUnsavedChanges && store.state.category) {
    keepChanges(store.state.category, store.state.modifiedMessages);
    showNotice(t('Your unsaved changes are kept: they’ll be restored when you open the “{category}” category again.', { category: store.state.category }));
  }
});
</script>

<style scoped>
.translations-admin-layout--categories {
  display: grid;
  grid-template-columns: 13rem minmax(0, 1fr);
  gap: var(--c-spacing-xl);
  align-items: start;
}

.translations-admin-layout__sidebar {
  position: sticky;
  top: var(--c-spacing-md);
}

.categories-toggle {
  display: none;
}

@media (max-width: 767px) {
  .translations-admin-layout--categories {
    grid-template-columns: minmax(0, 1fr);
  }

  .translations-admin-layout__sidebar {
    position: static;
  }

  .categories-toggle {
    display: inline-flex;
  }

  .categories-list:not(.categories-list--open) {
    display: none;
  }

  .categories-list--open {
    margin-block-start: var(--c-spacing-sm);
  }
}
</style>
