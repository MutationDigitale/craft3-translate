<template>
  <nav class="translations-categories" :aria-label="t('Categories')">
    <craft-nav-list appearance="list">
      <craft-nav-item v-for="cat in categories" v-bind:key="cat"
                      :href="categoryUrl(cat)"
                      :current="cat === category || null"
                      :active="cat === category || null"
                      :aria-current="cat === category ? 'page' : null"
                      @click="onCategoryClick($event, cat)">
        {{ cat }}
      </craft-nav-item>
    </craft-nav-list>
  </nav>
</template>

<script setup>
import { computed } from 'vue';
import { useStore } from 'vuex';
import { router } from '@inertiajs/vue3';
import { getCpUrl } from '@craftcms/cp';
import { useCraft } from '../helpers';

defineProps({
  categories: Array,
});

const store = useStore();
const { t } = useCraft();

const category = computed(() => store.state.category);

// The slashes of a category (e.g. `forms/contact`) are kept: Apache refuses the encoded ones (%2F) by default
function categoryUrl (cat) {
  return getCpUrl(`translations-admin/${cat.split('/').map(encodeURIComponent).join('/')}`);
}

// Another category is a visit of the control panel keeping the page (and its search, filters and columns), so it's in the
// history like the other pages. The page asks to confirm leaving the unsaved changes.
function onCategoryClick (event, cat) {
  // Opened in a new tab or window by the browser
  if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || event.button !== 0) {
    return;
  }
  event.preventDefault();
  if (cat !== category.value) {
    router.visit(categoryUrl(cat), { preserveState: true, preserveScroll: true });
  }
}
</script>

