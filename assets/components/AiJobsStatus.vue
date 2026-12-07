<template>
  <div class="ai-jobs">
    <!-- Announced by the screen readers when the state changes, not at each progress (checked every few seconds). Always
         in the page: a live region added with its text isn't always announced. -->
    <span class="sr-only" role="status">{{ announcement }}</span>
    <!-- The progress of the translations with AI being watched, like the job progress of Craft's sidebar -->
    <div v-if="jobs.length > 0" v-bind="$attrs" class="ai-jobs-status">
      <craft-spinner v-if="!waiting"></craft-spinner>
      <craft-icon v-else name="clock" aria-hidden="true"></craft-icon>
      <span>
        {{ text }}
        <a v-if="waiting && queueManagerUrl" :href="queueManagerUrl">{{ craftT('Queue Manager', {}, 'app') }}</a>
      </span>
    </div>
  </div>
</template>

<script setup>
import { computed } from 'vue';
import { getCpUrl, t as craftT } from '@craftcms/cp';
import { translate as t } from '../helpers';

// The class of the parent goes on the progress (the root only holds it and the announcement)
defineOptions({ inheritAttrs: false });

const props = defineProps({
  jobs: { type: Array, default: () => [] },
  isWaitingForQueue: { type: Function, default: () => false },
});

// The running one first, otherwise the first queued
const job = computed(() => props.jobs.find(job => job.status === 'running') ?? props.jobs[0]);
const waiting = computed(() => job.value?.status !== 'running' && props.jobs.every(job => props.isWaitingForQueue(job)));
const queueManagerUrl = computed(() => getCpUrl('utilities/queue-manager'));

// Without the progress, which changes every few seconds
const announcement = computed(() => {
  if (!job.value) {
    return '';
  }
  if (job.value.status === 'running') {
    return t('Translating with AI…');
  }
  return waiting.value ? t('The translation with AI is waiting for the queue to run.') : t('The translation with AI is queued.');
});

const text = computed(() => {
  if (!job.value) {
    return '';
  }
  const others = props.jobs.length - 1;
  let text;
  if (job.value.status === 'running') {
    text = job.value.label
      ? t('Translating with AI: {progress}', { progress: job.value.label })
      : t('Translating with AI: {percent}%', { percent: job.value.progress });
  } else if (waiting.value) {
    text = t('The translation with AI is waiting for the queue to run.');
  } else {
    text = t('The translation with AI is queued.');
  }
  return others > 0 ? `${text} ${t('{count, plural, =1{One more is queued.} other{# more are queued.}}', { count: others })}` : text;
});
</script>

<style scoped>
/* Only the progress takes space in the layout (e.g. no gap when nothing is watched) */
.ai-jobs {
  display: contents;
}

.ai-jobs-status {
  display: flex;
  align-items: center;
  gap: var(--c-spacing-sm);
  color: var(--c-text-quiet);
  font-size: 13px;
}

/* Like the spinner of Craft's job progress in the sidebar */
.ai-jobs-status craft-spinner {
  flex: none;
  --size: 1em;
}
</style>
