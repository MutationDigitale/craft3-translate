<template>
  <Modal :is-active="open" :label="t('Translate with AI')" width="sm" @close="emit('close')">
    <form class="ai-modal" @submit.prevent="submit">
      <h2 class="cp-h2">{{ t('Translate with AI') }}</h2>
      <p class="text-quiet">{{ intro }}</p>
      <AiLanguagesFields v-model:source="source" v-model:targets="targets" :languages="languages"></AiLanguagesFields>
      <craft-checkbox :label="t('Replace the existing translations')">
        <input type="checkbox" slot="input" class="form-control ai-overwrite-checkbox" :checked="overwrite"
               @change="overwrite = $event.target.checked">
      </craft-checkbox>
      <div class="ai-modal__buttons">
        <craft-button type="button" class="ai-cancel" @click="emit('close')">{{ t('Cancel') }}</craft-button>
        <craft-button type="submit" variant="primary" class="ai-submit" :disabled="targetLanguages.length === 0 || busy || null"
                      :loading="busy || null">{{ t('Translate') }}</craft-button>
      </div>
    </form>
  </Modal>
</template>

<script setup>
import { computed, ref, watch } from 'vue';
import { Modal } from '@craftcms/cp';
import { defaultAiTargets, translate as t } from '../helpers';
import AiLanguagesFields from './AiLanguagesFields.vue';

const props = defineProps({
  open: Boolean,
  busy: Boolean,
  count: { type: Number, default: 0 },
  languages: { type: Array, default: () => [] },
});

const emit = defineEmits(['close', 'submit']);

const intro = computed(() => t('{count, plural, =1{The selected message is} other{The # selected messages are}} translated in the queue, with the AI provider of Settings → AI.', { count: props.count }));

const source = ref('');
const targets = ref([]);
// The source stays chosen as a target, for when another source is chosen
const targetLanguages = computed(() => targets.value.filter(id => id !== source.value));
// Only the empty translations are filled by default
const overwrite = ref(false);

// When it opens: the messages themselves as the source by default, and the languages other than the primary site's as the
// targets. Only the empty translations are filled, whatever was chosen for other messages
watch(() => props.open, (open) => {
  if (!open) {
    return;
  }
  overwrite.value = false;
  if (targets.value.length === 0) {
    targets.value = defaultAiTargets(props.languages, source.value);
  }
});

function submit () {
  if (targetLanguages.value.length > 0 && !props.busy) {
    emit('submit', { sourceLanguage: source.value, targetLanguages: targetLanguages.value, overwrite: overwrite.value });
  }
}
</script>

<style scoped>
.ai-modal {
  display: grid;
  gap: var(--c-spacing-lg);
  padding: var(--c-spacing-xl);
}

.ai-modal .cp-h2 {
  margin: 0;
}

.ai-modal p {
  margin: 0;
}

.ai-modal__buttons {
  display: flex;
  justify-content: flex-end;
  gap: var(--c-spacing-sm);
}
</style>
