<template>
  <CpContainer class="py-lg translations-admin-page">
    <div class="translations-admin-layout" :class="{'translations-admin-layout--categories': categories.length > 1}">
      <aside v-if="categories.length > 1" class="translations-admin-layout__sidebar">
        <TranslationsMenu :categories="categories"></TranslationsMenu>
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
import { onBeforeUnmount, provide, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import { CpContainer, useAppLayout } from '@craftcms/cp';
import { translate as t } from '../helpers';
import { providePageGlobals } from './usePage';
import { resetStore, store } from '../store/TranslationsStore';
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

provide('store', store);
providePageGlobals();

// Another category of the menu (an Inertia visit keeping the page)
watch(() => props.category, (category) => {
  store.commit('setCategory', category);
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

// The links and the menu (Inertia visits)
const removeBeforeListener = router.on('before', (event) => {
  const visit = event.detail.visit;
  // Not the background reloads of the current page (e.g. the Refresh button of the alerts), like Craft's own guards
  if (visit.method !== 'get' || visit.prefetch || visit.async || visit.only?.length || visit.except?.length) {
    return;
  }
  if (wouldLoseChanges(visit.url) && !confirmLeave()) {
    event.preventDefault();
  }
});

// Back and Forward: Inertia shows the page of the history entry without a `before` event (the page is created again, and
// the changes lost), so they're confirmed with the Navigation API of the browser. Its event can cancel the traversal when
// the user interacted with the page (e.g. typed a translation); otherwise the `popstate` event is caught before Inertia's,
// and the browser is moved back to the page's entry.
const navigation = window.navigation;
// The history entry of the page, to go back to it
let entryIndex = navigation?.currentEntry?.index ?? null;
// A traversal confirmed by the `navigate` event, and the move back to the page's entry: their `popstate` isn't confirmed
let confirmedTraversal = false;
let restoringEntry = false;

const removeNavigateListener = router.on('navigate', () => {
  entryIndex = navigation?.currentEntry?.index ?? entryIndex;
});

function onNavigate (event) {
  if (event.navigationType !== 'traverse' || !event.cancelable || !wouldLoseChanges(event.destination.url)) {
    return;
  }
  if (confirmLeave()) {
    confirmedTraversal = true;
  } else {
    event.preventDefault();
  }
}

function onPopState (event) {
  if (restoringEntry) {
    // Back on the page's entry: nothing to show
    restoringEntry = false;
    event.stopImmediatePropagation();
    return;
  }
  if (confirmedTraversal) {
    confirmedTraversal = false;
    return;
  }
  if (!wouldLoseChanges(window.location.href) || confirmLeave()) {
    return;
  }
  const currentIndex = navigation?.currentEntry?.index;
  if (entryIndex === null || currentIndex === undefined || currentIndex === entryIndex) {
    // The entry can't be found: the traversal goes on
    return;
  }
  // Before Inertia's listener: the page stays, and the browser goes back to its entry
  event.stopImmediatePropagation();
  restoringEntry = true;
  window.history.go(entryIndex - currentIndex);
}

navigation?.addEventListener('navigate', onNavigate);
window.addEventListener('popstate', onPopState, { capture: true });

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
  removeNavigateListener();
  navigation?.removeEventListener('navigate', onNavigate);
  window.removeEventListener('popstate', onPopState, { capture: true });
  window.removeEventListener('beforeunload', onBeforeUnload);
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

@media (max-width: 767px) {
  .translations-admin-layout--categories {
    grid-template-columns: minmax(0, 1fr);
  }

  .translations-admin-layout__sidebar {
    position: static;
  }
}
</style>
