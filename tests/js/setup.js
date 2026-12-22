import { afterEach, beforeEach, vi } from 'vitest';
import { enableAutoUnmount } from '@vue/test-utils';
import { resetStore } from './helpers';
import { copiedMessages, copiedMessagesCategory } from '../../assets/store/TranslationsStore';

enableAutoUnmount(afterEach);

// Vue ignores an event older than its listener: the clock must not go back during a test (e.g. WSL2 syncing its clock)
const now = Date.now.bind(Date);
let lastNow = 0;
Date.now = () => (lastNow = Math.max(lastNow, now()));

// The downloaded files (not in jsdom)
URL.createObjectURL = vi.fn(() => 'blob:translations');
URL.revokeObjectURL = vi.fn();

beforeEach(() => {
  resetStore();
  // The copied translations of a previous test
  copiedMessages.value = [];
  copiedMessagesCategory.value = '';
  localStorage.clear();
  sessionStorage.clear();
  vi.clearAllMocks();
  // The element of the control panel the list scrolls to when the page changes
  document.body.innerHTML = '<div id="main"></div>';
});
