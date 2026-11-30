<template>
  <div>
    <button type="button" class="btn submit" @click="save()"
            :disabled="!isModified || isSaving">
      <span v-if="isSaving">{{ t('Saving') }}...</span>
      <span v-else>{{ t('Save') }}</span>
    </button>
  </div>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useStore } from 'vuex';
import { clone, postAction, useCraft } from '../helpers';

const store = useStore();
const { craft, garnish, emitter, t } = useCraft();

const isSaving = ref(false);
const isModified = computed(() => store.getters.isModified);

function save () {
  isSaving.value = true;

  // Copy the sent translations, they can still be changed during the request
  const savedMessages = clone(store.state.modifiedMessages);
  const loadCount = store.state.loadCount;
  // Not lost by leaving the page during the request
  store.commit('setSavingMessages', savedMessages);

  postAction(craft, 'translations-admin/messages/save', { translations: savedMessages })
    .then((response) => {
      if (response.data.success) {
        craft.cp.displaySuccess(t('Translations saved'));
        emitter.emit('translations-saved', { messages: savedMessages, loadCount });
      } else {
        craft.cp.displayError(t('Translations not saved'));
      }
    })
    .catch(() => {
      craft.cp.displayError(t('Translations not saved'));
    })
    .finally(() => {
      isSaving.value = false;
      store.commit('setSavingMessages', {});
    });
}

// Ctrl+S (Cmd+S on a Mac), like the save shortcut of the other control panel pages: the shortcuts of Craft only work on the
// top layer (e.g. not while a modal is open), and the browser doesn't open its "Save page as" dialog
const saveShortcut = { keyCode: garnish.S_KEY, ctrl: true };
let shortcutLayer = null;

function onSaveShortcut () {
  if (isModified.value && !isSaving.value) {
    save();
  }
}

// Also while the Filter or Columns menu is open: it's a layer of its own (removed with its shortcuts when it closes)
function onAddLayer (event) {
  if (event.$container?.hasClass?.('translations-menu')) {
    garnish.uiLayerManager.registerShortcut(saveShortcut, onSaveShortcut, event.layer);
  }
}

onMounted(() => {
  shortcutLayer = garnish.uiLayerManager.layer;
  garnish.uiLayerManager.registerShortcut(saveShortcut, onSaveShortcut, shortcutLayer);
  garnish.uiLayerManager.on('addLayer', onAddLayer);
});
onBeforeUnmount(() => {
  garnish.uiLayerManager.unregisterShortcut(saveShortcut, shortcutLayer);
  garnish.uiLayerManager.off('addLayer', onAddLayer);
});
</script>

<style lang="scss" scoped>
.btn:disabled {
  opacity: 0.5;
  pointer-events: none;
}
</style>
