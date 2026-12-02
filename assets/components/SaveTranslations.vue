<template>
  <craft-button type="button" variant="primary" class="save-button"
                :disabled="!isModified || isSaving || null" :loading="isSaving || null" @click="isModified && !isSaving && save()">
    {{ isSaving ? t('Saving') + '…' : t('Save') }}
  </craft-button>
</template>

<script setup>
import { computed, onBeforeUnmount, ref } from 'vue';
import { useStore } from 'vuex';
import { commandShortcut, showError, showNotice, showSuccess, useShortcut } from '@craftcms/cp';
import { clone, postAction, useCraft } from '../helpers';
import { keepChanges } from '../store/TranslationsStore';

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
  const category = store.state.category;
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
        keepIfLeft(category, savedMessages);
      }
    })
    .catch(() => {
      showError(t('Translations not saved'));
      keepIfLeft(category, savedMessages);
    })
    .finally(() => {
      isSaving.value = false;
      if (isMounted) {
        store.commit('setSavingMessages', {});
      }
    });
}

// Not saved after leaving the category (or the page), or coming back to it: the changes aren't in the list anymore, so
// they're kept, and restored when the category is loaded (right away when it's displayed)
function keepIfLeft (category, savedMessages) {
  const isDisplayed = isMounted && store.state.category === category;
  const isListed = Object.entries(savedMessages).every(([languageId, translations]) =>
    Object.keys(translations).every(id => id in (store.state.modifiedMessages[languageId] ?? {}))
  );
  if (isDisplayed && isListed) {
    return;
  }
  keepChanges(category, savedMessages);
  if (isDisplayed && !store.state.isLoading) {
    emitter.emit('restore-kept-changes');
  } else {
    showNotice(t('Your unsaved changes are kept: they’ll be restored when you open the “{category}” category again.', { category }));
  }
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
