<template>
  <div>
    <button type="button" class="btn submit" @click="save()"
            :disabled="!isModified || isSaving">
      <span v-if="isSaving">{{ t('Saving') }}...</span>
      <span v-else>{{ t('Save') }}</span>
    </button>
    <!-- The translations someone else changed since the page was loaded: theirs are kept, or replaced by the user's. A modal
         of Craft (see showConflictsModal()) -->
    <Teleport to="body">
      <div ref="conflictsModal" class="modal fitted conflicts-modal" role="dialog" :aria-label="t('Changed by someone else')"
           style="display: none">
        <div class="body">
          <h2>{{ t('Changed by someone else') }}</h2>
          <p>{{ conflictsIntro }}</p>
          <ul class="conflicts-modal__list">
            <li v-for="conflict in conflicts" :key="`${conflict.id}-${conflict.language}`" class="conflicts-modal__item">
              <div><strong>{{ conflict.key }}</strong> <span class="light">– {{ conflict.languageName }}</span></div>
              <dl>
                <dt>{{ t('Their translation') }}</dt>
                <dd class="conflict-theirs">{{ conflict.translation || t('(empty)') }}</dd>
                <dt>{{ t('Your translation') }}</dt>
                <dd class="conflict-yours">{{ conflict.yours || t('(empty)') }}</dd>
              </dl>
            </li>
          </ul>
        </div>
        <div class="footer">
          <div class="buttons right">
            <button type="button" class="btn keep-theirs-btn" @click="keepTheirs">{{ t('Keep theirs') }}</button>
            <button type="button" class="btn submit overwrite-btn" :disabled="isSaving" @click="overwrite">{{ t('Save mine') }}</button>
          </div>
        </div>
      </div>
    </Teleport>
  </div>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useStore } from 'vuex';
import { clone, postAction, useCraft } from '../helpers';

const store = useStore();
const { craft, garnish, emitter, t } = useCraft();

const isSaving = ref(false);
const isModified = computed(() => store.getters.isModified);

// The translations changed by someone else: {id, language, translation (theirs), key, languageName, yours}
const conflicts = ref([]);
const conflictsModal = ref(null);
// In the script: the "}}" of the plural would end the template expression
const conflictsIntro = computed(() => t('{count, plural, =1{This translation was} other{These # translations were}} changed by someone else since you loaded the page, so your {count, plural, =1{change wasn’t} other{changes weren’t}} saved.', { count: conflicts.value.length }));
let modal = null;
let isUnmounted = false;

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

  postAction(craft, 'translations-admin/messages/save', data)
    .then((response) => {
      if (response.data.success) {
        const responseConflicts = response.data.conflicts ?? [];
        const deletedIds = response.data.deleted ?? [];
        const saved = withoutUnsaved(savedMessages, responseConflicts, deletedIds);
        if (countTranslations(saved) > 0) {
          craft.cp.displaySuccess(t('Translations saved'));
        }
        if (deletedIds.length > 0) {
          craft.cp.displayError(t('{count, plural, =1{A message was} other{# messages were}} deleted by someone else since you loaded the page, so your changes to {count, plural, =1{it} other{them}} weren’t saved.', { count: deletedIds.length }));
        }
        emitter.emit('translations-saved', { messages: saved, loadCount });
        if (deletedIds.length > 0) {
          store.dispatch('forgetModifiedMessages', { sourceMessageIds: deletedIds });
          store.dispatch('removeSourceMessages', deletedIds);
        }
        if (!isUnmounted) {
          showConflicts(responseConflicts, savedMessages);
        }
      } else {
        // Why the server refused them, when it says (e.g. a language or HTML the user isn't allowed to save)
        craft.cp.displayError(response.data.error || t('Translations not saved'));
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

// A modal of Craft: its own UI layer (the page's shortcuts, like Ctrl+S, don't run under it), closed with Esc or the shade
// (the conflicts then stay changed, like after "Save mine" is canceled)
watch(conflicts, (value) => {
  if (value.length > 0) {
    modal ??= new garnish.Modal(conflictsModal.value, {
      autoShow: false,
      onHide: () => {
        conflicts.value = [];
      },
    });
    modal.show();
  } else if (modal?.visible) {
    modal.hide();
  }
});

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
  isUnmounted = true;
  if (modal) {
    modal.hide();
    modal.$shade?.remove();
    modal.destroy();
  }
  garnish.uiLayerManager.unregisterShortcut(saveShortcut, shortcutLayer);
  garnish.uiLayerManager.off('addLayer', onAddLayer);
});
</script>

<style lang="scss" scoped>
.btn:disabled {
  opacity: 0.5;
  pointer-events: none;
}

.conflicts-modal {
  max-width: 600px;
}

.conflicts-modal h2,
.conflicts-modal p {
  margin: 0 0 14px;
}

.conflicts-modal__list {
  display: grid;
  gap: 14px;
  max-height: 50vh;
  margin: 0;
  padding: 0;
  overflow-y: auto;
  list-style: none;
}

.conflicts-modal__item dl {
  display: grid;
  grid-template-columns: max-content 1fr;
  gap: 4px 14px;
  margin: 4px 0 0;
}

.conflicts-modal__item dt {
  color: var(--light-text-color, #606d7b);
}

.conflicts-modal__item dd {
  margin: 0;
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}
</style>
