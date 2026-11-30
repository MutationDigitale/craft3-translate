<template>
  <div>
    <nav>
      <ul>
        <li v-for="cat in categories" v-bind:key="cat">
          <a :href="categoryUrl(cat)" :class="{'sel': cat === category}"
             :aria-current="cat === category ? 'page' : null"
             @click="onCategoryClick($event, cat)">
            {{ cat }}
          </a>
        </li>
      </ul>
    </nav>
  </div>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted } from 'vue';
import { useStore } from 'vuex';
import { useCraft } from '../helpers';

defineProps({
  categories: Array,
});

const store = useStore();
const { craft, t } = useCraft();

const category = computed(() => store.state.category);

// The slashes of a category (e.g. `forms/contact`) are kept: Apache refuses the encoded ones (%2F) by default
function categoryUrl (cat) {
  return craft.getCpUrl(`translations-admin/${cat.split('/').map(encodeURIComponent).join('/')}`);
}

// The position of the current history entry, to go back to it when a Back or Forward is canceled
let historyIndex = 0;

function pushCategoryState (cat) {
  historyIndex++;
  window.history.pushState({ translationsCategory: cat, translationsIndex: historyIndex }, '', categoryUrl(cat));
}

function confirmLeave () {
  // The changes being saved aren't lost: the request goes on in the page
  return !store.getters.hasUnsavedChanges ||
    confirm(t('You have unsaved changes. Are you sure you want to leave?'));
}

function changeCategory (cat, pushState = true) {
  store.commit('setCategory', cat);
  if (pushState) {
    pushCategoryState(cat);
  }
}

function onCategoryClick (event, cat) {
  // Opened in a new tab or window by the browser
  if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || event.button !== 0) {
    return;
  }
  event.preventDefault();
  if (cat !== category.value && confirmLeave()) {
    changeCategory(cat);
  }
}

// Back or Forward to the entry of a category
function onPopState (event) {
  const cat = event.state?.translationsCategory;
  if (!cat) {
    return;
  }
  const index = event.state.translationsIndex;
  if (cat !== category.value && !confirmLeave()) {
    // Go back to the entry of the current category, keeping the next entries (a new entry would remove the Forward ones)
    if (Number.isInteger(index) && index !== historyIndex) {
      window.history.go(historyIndex - index);
    } else {
      pushCategoryState(category.value);
    }
    return;
  }
  if (Number.isInteger(index)) {
    historyIndex = index;
  }
  changeCategory(cat, false);
}

onMounted(() => {
  // The category is kept in the history state, the URL format depends on the site config (e.g. without clean URLs)
  historyIndex = window.history.state?.translationsIndex ?? 0;
  window.history.replaceState({ ...window.history.state, translationsCategory: category.value, translationsIndex: historyIndex }, '');

  window.addEventListener('popstate', onPopState);
});
onBeforeUnmount(() => window.removeEventListener('popstate', onPopState));
</script>

