<template>
  <craft-button v-bind="$attrs" type="button" variant="primary" class="save-button"
                :disabled="!isModified || isSaving || null" :loading="isSaving || null" @click="isModified && !isSaving && save()">
    {{ isSaving ? t('Saving') + '…' : t('Save') }}
  </craft-button>
  <!-- The translations someone else changed since the page was loaded: theirs are kept, or replaced by the user's -->
  <Modal :is-active="conflicts.length > 0" :label="t('Changed by someone else')" width="md" @close="conflicts = []">
    <div class="conflicts-modal">
      <h2 class="cp-h2">{{ t('Changed by someone else') }}</h2>
      <p>{{ conflictsIntro }}</p>
      <ul class="conflicts-modal__list">
        <li v-for="conflict in conflicts" :key="`${conflict.id}-${conflict.language}`" class="conflicts-modal__item">
          <div class="conflicts-modal__key"><strong>{{ conflict.key }}</strong> <span class="text-quiet">– {{ conflict.languageName }}</span></div>
          <dl>
            <dt>{{ t('Their translation') }}</dt>
            <dd class="conflict-theirs">{{ conflict.translation || t('(empty)') }}</dd>
            <dt>{{ t('Your translation') }}</dt>
            <dd class="conflict-yours">{{ conflict.yours || t('(empty)') }}</dd>
          </dl>
        </li>
      </ul>
      <div class="conflicts-modal__buttons">
        <craft-button type="button" class="keep-theirs-btn" @click="keepTheirs">{{ t('Keep theirs') }}</craft-button>
        <craft-button type="button" variant="primary" class="overwrite-btn" :disabled="isSaving || null" @click="overwrite">{{ t('Save mine') }}</craft-button>
      </div>
    </div>
  </Modal>
</template>

<script setup>
import { computed, onBeforeUnmount, ref } from 'vue';
import { useStore } from 'vuex';
import { commandShortcut, Modal, showError, showSuccess, useShortcut } from '@craftcms/cp';
import { clone, postAction, requestError, translate as t } from '../helpers';

// The class of the toolbar goes on the button (the dialog is the other root node)
defineOptions({ inheritAttrs: false });

const store = useStore();

const isSaving = ref(false);
// Whether the page is still displayed: a save completing after the page was left (e.g. with Back) mustn't change the next
// page's state
let isMounted = true;
onBeforeUnmount(() => {
  isMounted = false;
});
const isModified = computed(() => store.getters.isModified);

// The translations changed by someone else: {id, language, translation (theirs), key, languageName, yours}
const conflicts = ref([]);
// In the script: the "}}" of the plural would end the template expression
const conflictsIntro = computed(() => t('{count, plural, =1{This translation was} other{These # translations were}} changed by someone else since you loaded the page, so your {count, plural, =1{change wasn’t} other{changes weren’t}} saved.', { count: conflicts.value.length }));

// The translations the changes were made from (the loaded or saved ones), to tell when someone else changed them meanwhile
function originalsOf (messages) {
  const originals = new Map(store.state.originalSourceMessages.map(sourceMessage => [sourceMessage.id, sourceMessage]));
  const result = {};
  for (const [languageId, items] of Object.entries(messages)) {
    for (const id of Object.keys(items)) {
      const original = originals.get(Number(id));
      if (original) {
        (result[languageId] ??= {})[id] = original.languages[languageId] ?? '';
      }
    }
  }
  return result;
}

// Without the conflicts (they stay changed) and the messages deleted by someone else
function withoutUnsaved (messages, responseConflicts, deletedIds) {
  const saved = clone(messages);
  for (const { id, language } of responseConflicts) {
    delete saved[language]?.[id];
  }
  for (const items of Object.values(saved)) {
    for (const id of deletedIds) {
      delete items[id];
    }
  }
  return saved;
}

function countTranslations (messages) {
  return Object.values(messages).reduce((count, items) => count + Object.keys(items).length, 0);
}

function save (messages = null, overwriteConflicts = false) {
  isSaving.value = true;

  // Copy the sent translations, they can still be changed during the request
  const savedMessages = messages ?? clone(store.state.modifiedMessages);
  const loadCount = store.state.loadCount;
  // Not lost by leaving the page during the request
  store.commit('setSavingMessages', savedMessages);

  const data = { translations: savedMessages, originals: originalsOf(savedMessages) };
  if (overwriteConflicts) {
    data.overwrite = true;
  }

  postAction('translations-admin/messages/save', data)
    .then((response) => {
      if (response.data.success) {
        const responseConflicts = response.data.conflicts ?? [];
        const deletedIds = response.data.deleted ?? [];
        const saved = withoutUnsaved(savedMessages, responseConflicts, deletedIds);
        if (countTranslations(saved) > 0) {
          showSuccess(t('Translations saved'));
        }
        if (deletedIds.length > 0) {
          showError(t('{count, plural, =1{A message was} other{# messages were}} deleted by someone else since you loaded the page, so your changes to {count, plural, =1{it} other{them}} weren’t saved.', { count: deletedIds.length }));
        }
        if (isMounted) {
          store.commit('setLastSave', { messages: saved, loadCount });
          if (deletedIds.length > 0) {
            store.dispatch('forgetModifiedMessages', { sourceMessageIds: deletedIds });
            store.dispatch('removeSourceMessages', deletedIds);
          }
          showConflicts(responseConflicts, savedMessages);
        }
      } else {
        showError(response.data.error || t('Translations not saved'));
      }
    })
    .catch((error) => {
      showError(requestError(error, t('Translations not saved')));
    })
    .finally(() => {
      isSaving.value = false;
      if (isMounted) {
        store.commit('setSavingMessages', {});
      }
    });
}

function showConflicts (responseConflicts, savedMessages) {
  const sourceMessages = new Map(store.state.sourceMessages.map(sourceMessage => [sourceMessage.id, sourceMessage]));
  const languages = new Map(store.state.languages.map(language => [language.id, language]));
  conflicts.value = responseConflicts.map(conflict => ({
    ...conflict,
    key: sourceMessages.get(conflict.id)?.message ?? '',
    languageName: languages.get(conflict.language)?.displayName ?? conflict.language,
    // What "Save mine" saves: changed again since the save, or the saved value
    yours: store.state.modifiedMessages[conflict.language]?.[conflict.id] ?? savedMessages[conflict.language]?.[conflict.id] ?? '',
  }));
}

// Their translations replace the user's changes
function keepTheirs () {
  store.dispatch('acceptTranslations', conflicts.value.map(({ id, language, translation }) => ({ id, language, translation })));
  conflicts.value = [];
}

// The user's translations replace theirs: the ones still changed (they could be changed again meanwhile)
function overwrite () {
  const messages = {};
  for (const { id, language } of conflicts.value) {
    const translation = store.state.modifiedMessages[language]?.[id];
    if (translation !== undefined) {
      (messages[language] ??= {})[id] = translation;
    }
  }
  conflicts.value = [];
  if (Object.keys(messages).length > 0) {
    save(messages, true);
  }
}

// Ctrl+S (Cmd+S on a Mac), registered with the shortcuts of the control panel (listed in its shortcuts help, and not run
// under a modal). Also in the fields, and without the browser's "Save page as" dialog when there's nothing to save.
useShortcut(commandShortcut('S'), () => save(), {
  description: t('Save'),
  ignoreInputs: false,
  isAvailable: () => isModified.value && !isSaving.value,
  preventDefault: 'always',
});
</script>

<style scoped>
.conflicts-modal {
  display: grid;
  gap: var(--c-spacing-lg);
  padding: var(--c-spacing-xl);
}

.conflicts-modal .cp-h2,
.conflicts-modal p {
  margin: 0;
}

.conflicts-modal__list {
  display: grid;
  gap: var(--c-spacing-md);
  max-height: 50vh;
  margin: 0;
  padding: 0;
  overflow-y: auto;
  list-style: none;
}

.conflicts-modal__item dl {
  display: grid;
  grid-template-columns: max-content 1fr;
  gap: var(--c-spacing-xs) var(--c-spacing-md);
  margin: var(--c-spacing-xs) 0 0;
}

.conflicts-modal__item dt {
  color: var(--c-text-quiet);
}

.conflicts-modal__item dd {
  margin: 0;
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}

.conflicts-modal__buttons {
  display: flex;
  justify-content: flex-end;
  gap: var(--c-spacing-sm);
}
</style>
