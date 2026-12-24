<template>
  <CpContainer class="pb-lg translations-admin-page">
    <!-- The category is chosen in the breadcrumbs, like Craft's site menu (see MessagesController::categoryCrumb()) -->
    <div ref="layoutMain" class="translations-admin-layout__main">
      <TranslationsToolbar :add-permission="permissions.add" :save-permission="permissions.save" :export-permission="permissions.export"></TranslationsToolbar>
      <TranslationsList :current-category="category" :save-permission="permissions.save"></TranslationsList>
      <div id="footer">
        <TranslationsFooter :add-permission="permissions.add"
                            :delete-permission="permissions.delete"
                            :ai-permission="permissions.translateWithAi"></TranslationsFooter>
      </div>
    </div>
  </CpContainer>
</template>

<script>
// The search and the sort of the page being left, for the page of another category
let leftPage = null;
</script>

<script setup>
import { onBeforeUnmount, provide, reactive, ref, watch } from 'vue';
import { router, useRemember } from '@inertiajs/vue3';
import { CpContainer, t as craftT, useAppLayout } from '@craftcms/cp';
import { DEFAULT_SORT, resetStore, store } from '../store/TranslationsStore';
import TranslationsFooter from '../components/TranslationsFooter.vue';
import TranslationsList from '../components/TranslationsList.vue';
import TranslationsToolbar from '../components/TranslationsToolbar.vue';

// The messages page: an Inertia page of the control panel, so it's opened without reloading the control panel
const props = defineProps({
  title: String,
  categories: { type: Array, default: () => [] },
  category: String,
  permissions: { type: Object, default: () => ({}) },
  // A language: the messages with an empty translation in it (e.g. from the "Missing translations" widget)
  empty: { type: String, default: null },
});

useAppLayout(() => ({ title: props.title }));

// A new page: the store is kept by the control panel between its pages
resetStore();

// The search and the sort are kept in the history entry (Back and Forward create the page again, and restore them), and when
// choosing another category
// (a reactive object: Inertia returns a ref for a plain one)
const { category: leftCategory, ...leftView } = leftPage ?? {};
const remembered = useRemember(reactive({
  search: '', sortProperty: DEFAULT_SORT.property, sortDirection: DEFAULT_SORT.direction, ...(leftCategory !== props.category && leftView),
}), 'translations-admin:messages');
onBeforeUnmount(() => {
  leftPage = { ...remembered, category: props.category };
  // The next page is created right away
  Promise.resolve().then(() => { leftPage = null; });
});
store.commit('setSearch', remembered.search);
store.commit('setSort', { property: remembered.sortProperty, direction: remembered.sortDirection });
if (props.empty) {
  store.commit('setEmptyMessages', props.empty);
}
watch(() => [store.state.search, store.state.sortProperty, store.state.sortDirection], ([search, sortProperty, sortDirection]) => {
  Object.assign(remembered, { search, sortProperty, sortDirection });
});

provide('store', store);

// Leaving would lose the pending changes (hasPendingChanges): the unsaved ones, and also the ones being saved (also for
// another category: the changes would be lost if the save failed, and its conflicts couldn't be resolved). The message of
// Craft's own pages (e.g. the entries).
function confirmLeave () {
  return window.confirm(craftT('Any changes will be lost if you leave this page.', {}, 'app'));
}

// The links and the menu (Inertia visits)
const removeBeforeListener = router.on('before', (event) => {
  const visit = event.detail.visit;
  // Not the background reloads of the current page (e.g. the Refresh button of the alerts), like Craft's own guards
  if (visit.method !== 'get' || visit.prefetch || visit.async || visit.only?.length || visit.except?.length) {
    return;
  }
  if (store.getters.hasPendingChanges && !confirmLeave()) {
    event.preventDefault();
  }
});

// Back and Forward: Inertia shows the page of the history entry without a `before` event (the page is created again), so
// they're confirmed with the Navigation API of the browser, when it lets the page cancel them (the user interacted with the
// page since the last one, e.g. typed a translation).
const navigation = window.navigation;

function onNavigate (event) {
  if (event.navigationType !== 'traverse' || !event.cancelable || !store.getters.hasPendingChanges) {
    return;
  }
  if (!confirmLeave()) {
    event.preventDefault();
  }
}

navigation?.addEventListener('navigate', onNavigate);

// The browser can cancel the request
function onBeforeUnload (event) {
  if (store.getters.hasPendingChanges) {
    event.preventDefault();
    event.returnValue = '';
  }
}
window.addEventListener('beforeunload', onBeforeUnload);

// The sticky toolbar and footer cover the top and the bottom of the scrolling area: its scroll padding keeps the focused
// fields and the top of the list (e.g. after changing page) out from under them
let stickyObserver = null;
let scrollContainer = null;
const layoutMain = ref(null);

function scrollParent (element) {
  for (let parent = element.parentElement; parent; parent = parent.parentElement) {
    if (/(auto|scroll)/.test(getComputedStyle(parent).overflowY)) {
      return parent;
    }
  }
  return document.scrollingElement;
}

function clearScrollPadding () {
  if (scrollContainer) {
    scrollContainer.style.scrollPaddingTop = '';
    scrollContainer.style.scrollPaddingBottom = '';
  }
}

function updateScrollPadding () {
  const toolbar = layoutMain.value?.querySelector('.translations-toolbar');
  const footer = layoutMain.value?.querySelector('#footer');
  // Not before the page is in the document (Inertia creates it before showing it)
  if (!toolbar?.isConnected) {
    return;
  }
  const container = scrollParent(toolbar);
  if (container !== scrollContainer) {
    clearScrollPadding();
    scrollContainer = container;
  }
  const isSticky = element => getComputedStyle(element).position === 'sticky';
  scrollContainer.style.scrollPaddingTop = isSticky(toolbar) ? `${toolbar.offsetHeight}px` : '';
  scrollContainer.style.scrollPaddingBottom = isSticky(footer) ? `${footer.offsetHeight}px` : '';
}

// Once the content is rendered (Craft's container renders it after the page is mounted)
watch(layoutMain, (element) => {
  stickyObserver?.disconnect();
  const toolbar = element?.querySelector('.translations-toolbar');
  if (!toolbar || typeof ResizeObserver === 'undefined') {
    return;
  }
  // Also when the toolbar or the footer change height, or stop being sticky (small screens)
  stickyObserver = new ResizeObserver(updateScrollPadding);
  stickyObserver.observe(toolbar);
  stickyObserver.observe(element.querySelector('#footer'));
  requestAnimationFrame(updateScrollPadding);
}, { flush: 'post' });

onBeforeUnmount(() => {
  stickyObserver?.disconnect();
  clearScrollPadding();
  removeBeforeListener();
  navigation?.removeEventListener('navigate', onNavigate);
  window.removeEventListener('beforeunload', onBeforeUnload);
});
</script>
