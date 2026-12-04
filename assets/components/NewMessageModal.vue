<template>
  <Modal :is-active="open" :label="t('New message')" width="sm" @close="emit('close')">
    <form class="new-message-modal" @submit.prevent="submit">
      <h2 class="cp-h2">{{ t('New message') }}</h2>
      <p class="text-quiet">{{ t('The message is added to the “{category}” category.', { category }) }}</p>
      <!-- Enter adds a line (a message can have several): Ctrl/Cmd + Enter adds the message -->
      <craft-textarea :label="t('Message')" :help-text="t('Ctrl/Cmd + Enter to add it.')">
        <textarea ref="textarea" slot="input" class="form-control new-message-input" rows="4" :value="modelValue"
                  :aria-describedby="icuError ? 'new-message-icu-warning' : null"
                  @input="emit('update:modelValue', $event.target.value)"
                  @keydown.ctrl.enter.prevent="submit" @keydown.meta.enter.prevent="submit"></textarea>
      </craft-textarea>
      <p v-if="icuError" id="new-message-icu-warning" class="new-message-modal__warning">
        <craft-icon name="triangle-exclamation" aria-hidden="true"></craft-icon>
        <span>{{ icuError }}</span>
      </p>
      <div class="new-message-modal__buttons">
        <craft-button type="button" class="new-message-cancel" @click="emit('close')">{{ t('Cancel') }}</craft-button>
        <craft-button type="submit" variant="primary" class="new-message-submit" :disabled="!canAdd || null"
                      :loading="busy || null">{{ t('Add') }}</craft-button>
      </div>
    </form>
  </Modal>
</template>

<script setup>
import { computed, nextTick, ref, watch } from 'vue';
import { Modal } from '@craftcms/cp';
import { translate as t } from '../helpers';
import { messageIcuProblemText } from '../icu';

const props = defineProps({
  open: Boolean,
  busy: Boolean,
  category: { type: String, default: '' },
  modelValue: { type: String, default: '' },
});

const emit = defineEmits(['close', 'submit', 'update:modelValue']);

const textarea = ref(null);

// Only a warning: the message is the text of the templates, it can be added anyway
const icuError = computed(() => messageIcuProblemText(props.modelValue ?? ''));

const canAdd = computed(() => !props.busy && (props.modelValue ?? '').trim() !== '');

// The message field has the focus when it opens, to type right away
watch(() => props.open, async (open) => {
  if (open) {
    await nextTick();
    textarea.value?.focus();
  }
});

function submit () {
  if (canAdd.value) {
    emit('submit');
  }
}
</script>

<style scoped>
.new-message-modal {
  display: grid;
  gap: var(--c-spacing-lg);
  padding: var(--c-spacing-xl);
}

.new-message-modal .cp-h2,
.new-message-modal p {
  margin: 0;
}

.new-message-input {
  resize: vertical;
}

.new-message-modal__warning {
  display: flex;
  gap: var(--c-spacing-xs);
  color: var(--c-color-warning-on-quiet, var(--c-text-quiet));
  font-size: 12px;
  line-height: 1.4;
}

.new-message-modal__warning craft-icon {
  flex: none;
  margin-block-start: 2px;
}

.new-message-modal__buttons {
  display: flex;
  justify-content: flex-end;
  gap: var(--c-spacing-sm);
}
</style>
