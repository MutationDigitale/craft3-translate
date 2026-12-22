import { afterEach, beforeEach, vi } from 'vitest';
import { enableAutoUnmount } from '@vue/test-utils';
import { resetStore } from './helpers';

enableAutoUnmount(afterEach);

// The system clock can go back (e.g. on WSL2): Vue ignores the events older than their listener, so the clicks of the tests
// were sometimes lost
const systemNow = Date.now;
let lastNow = 0;
Date.now = () => (lastNow = Math.max(lastNow, systemNow()));

beforeEach(() => {
  resetStore();
  localStorage.clear();
  vi.clearAllMocks();
  // The element of the control panel the list scrolls to when the page changes
  document.body.innerHTML = '<div id="main"></div>';
});
