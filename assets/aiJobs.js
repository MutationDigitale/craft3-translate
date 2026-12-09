import { onBeforeUnmount, ref } from 'vue';
import { showError, showSuccess } from '@craftcms/cp';
import { getAction, translate as t } from './helpers';

// The translations with AI being watched, kept for the session: they're still watched after a reload or on another page
const STORAGE_KEY = 'translations-admin:ai-jobs';
// The seconds between two checks of their progress
const POLL_INTERVAL = 3000;
// A job still pending after this delay: the queue is probably not running
const PENDING_HINT_DELAY = 30000;

// The watchJob functions of the mounted pages
const liveWatchers = new Set();

function readStoredJobs () {
  try {
    const jobs = JSON.parse(sessionStorage.getItem(STORAGE_KEY));
    return Array.isArray(jobs) ? jobs.filter(job => typeof job?.uid === 'string') : [];
  } catch {
    return [];
  }
}

function storeJobs (jobs) {
  try {
    if (jobs.length > 0) {
      sessionStorage.setItem(STORAGE_KEY, JSON.stringify(jobs.map(({ uid, category, queuedAt }) => ({ uid, category, queuedAt }))));
    } else {
      sessionStorage.removeItem(STORAGE_KEY);
    }
  } catch {
    // Only watched on this page
  }
}

/**
 * Watches the translations with AI queued by the user (see the ai-jobs action): their progress, and a notice when they're
 * done or failed.
 *
 * @param {{onFinished?: function(object): void}} callbacks onFinished: once a job is done or failed (e.g. to load the
 * translations it saved)
 */
export function useAiJobs ({ onFinished = () => {} } = {}) {
  // {uid, category, queuedAt, status, progress, label}
  const jobs = ref(readStoredJobs().map(job => ({ status: 'pending', progress: 0, label: null, ...job })));
  // Updated with the checks: whether a job is pending since a while
  const now = ref(Date.now());
  let timer = null;
  let stopped = false;
  // A check skipped while the tab is hidden: done when it's shown again
  let pausedWhileHidden = false;

  function schedule () {
    clearTimeout(timer);
    if (!stopped && jobs.value.length > 0) {
      timer = setTimeout(poll, POLL_INTERVAL);
    }
  }

  function poll () {
    // Not while the tab is hidden (e.g. a long translation left running in another tab)
    if (document.hidden) {
      pausedWhileHidden = true;
      return;
    }
    const uids = jobs.value.map(job => job.uid);
    getAction('translations-admin/messages/ai-jobs', { uids: uids.join(',') })
      .then((response) => {
        if (stopped) {
          return;
        }
        now.value = Date.now();
        const statuses = response.data.jobs ?? {};
        const finished = [];
        for (const job of jobs.value) {
          const status = statuses[job.uid];
          if (!status) {
            continue;
          }
          Object.assign(job, { status: status.status, progress: status.progress, label: status.label, error: status.error });
          if (status.status === 'done' || status.status === 'failed') {
            finished.push(job);
          }
        }
        if (finished.length > 0) {
          jobs.value = jobs.value.filter(job => !finished.includes(job));
          storeJobs(jobs.value);
          for (const job of finished) {
            if (job.status === 'done') {
              showSuccess(t('The translation with AI is done.'));
            } else {
              showError(job.error ? t('The translation with AI failed: {error}', { error: job.error }) : t('The translation with AI failed.'));
            }
            onFinished(job);
          }
        }
      })
      .catch((error) => {
        // Not anymore when the user can't check them (e.g. logged out, or without the permission): checked again at the
        // next interval otherwise (e.g. a network error)
        if ([401, 403, 404].includes(error?.response?.status) && !stopped) {
          jobs.value = [];
          storeJobs(jobs.value);
        }
      })
      .finally(schedule);
  }

  function watchJob (uid, category = '') {
    if (!uid || jobs.value.some(job => job.uid === uid)) {
      return;
    }
    // Queued from a page left before the server answered: watched by the page shown now (or the next one), without
    // replacing the jobs it stored meanwhile
    if (stopped) {
      const [current] = [...liveWatchers].slice(-1);
      if (current) {
        current(uid, category);
      } else if (!readStoredJobs().some(job => job.uid === uid)) {
        storeJobs([...readStoredJobs(), { uid, category, queuedAt: Date.now() }]);
      }
      return;
    }
    jobs.value = [...jobs.value, { uid, category, queuedAt: Date.now(), status: 'pending', progress: 0, label: null }];
    storeJobs(jobs.value);
    now.value = Date.now();
    schedule();
  }

  // Whether a job waits for the queue since a while
  function isWaitingForQueue (job) {
    return job.status === 'pending' && now.value - job.queuedAt > PENDING_HINT_DELAY;
  }

  function onVisibilityChange () {
    if (!document.hidden && pausedWhileHidden) {
      pausedWhileHidden = false;
      poll();
    }
  }
  document.addEventListener('visibilitychange', onVisibilityChange);

  schedule();
  liveWatchers.add(watchJob);
  onBeforeUnmount(() => {
    stopped = true;
    liveWatchers.delete(watchJob);
    clearTimeout(timer);
    document.removeEventListener('visibilitychange', onVisibilityChange);
  });

  return { jobs, watchJob, isWaitingForQueue };
}
