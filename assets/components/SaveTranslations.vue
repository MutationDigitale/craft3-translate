<template>
  <craft-button type="button" variant="primary" class="save-button"
                :disabled="!isModified || isSaving || null" :loading="isSaving || null" @click="isModified && !isSaving && save()">
    {{ isSaving ? t('Saving') + '…' : t('Save') }}
  </craft-button>
</template>

<script setup>
import { computed, onBeforeUnmount, ref } from 'vue';
import { useStore } from 'vuex';
import { commandShortcut, showError, showSuccess, useShortcut } from '@craftcms/cp';
import { clone, postAction, useCraft } from '../helpers';

const store = useStore();
const { emitter, t } = useCraft();

const isSaving = ref(false);
// Whether the page is still displayed: a save completing after the page was left (e.g. with Back) mustn't change the next
// page's state
let isMounted = true;
onBeforeUnmount(() => {
  isMounted = false;
});
const isModified = computed(() => store.getters.isModified);

function save () {
  isSaving.value = true;

  // Copy the sent translations, they can still be changed during the request
  const savedMessages = clone(store.state.modifiedMessages);
  const loadCount = store.state.loadCount;
  // Not lost by leaving the page during the request
  store.commit('setSavingMessages', savedMessages);

  postAction('translations-admin/messages/save', { translations: savedMessages })
    .then((response) => {
      if (response.data.success) {
        showSuccess(t('Translations saved'));
        if (isMounted) {
          emitter.emit('translations-saved', { messages: savedMessages, loadCount });
        }
      } else {
        showError(response.data.error || t('Translations not saved'));
      }
    })
    .catch(() => {
      showError(t('Translations not saved'));
    })
    .finally(() => {
      isSaving.value = false;
      if (isMounted) {
        store.commit('setSavingMessages', {});
      }
    });
}

// Ctrl+S (Cmd+S on a Mac), registered with the shortcuts of the control panel (listed in its shortcuts help, and not run
// under a modal). Also in the fields, and without the browser's "Save page as" dialog when there's nothing to save.
useShortcut(commandShortcut('S'), save, {
  description: t('Save'),
  ignoreInputs: false,
  isAvailable: () => isModified.value && !isSaving.value,
  preventDefault: 'always',
});
</script>
