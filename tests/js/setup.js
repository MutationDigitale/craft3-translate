import { afterEach, beforeEach, vi } from 'vitest';
import { enableAutoUnmount } from '@vue/test-utils';
import { resetStore } from './helpers';
import { copiedMessages, copiedMessagesCategory } from '../../assets/store/TranslationsStore';

enableAutoUnmount(afterEach);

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
