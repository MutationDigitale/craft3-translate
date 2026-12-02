import { afterEach, beforeEach, vi } from 'vitest';
import { enableAutoUnmount } from '@vue/test-utils';
import { resetStore } from './helpers';
import { takeKeptChanges } from '../../assets/store/TranslationsStore';

enableAutoUnmount(afterEach);

// The downloaded files (not in jsdom)
URL.createObjectURL = vi.fn(() => 'blob:translations');
URL.revokeObjectURL = vi.fn();

beforeEach(() => {
  resetStore();
  // The changes kept by a previous test (see keepChanges())
  takeKeptChanges('site');
  takeKeptChanges('emails');
  localStorage.clear();
  vi.clearAllMocks();
  // The element of the control panel the list scrolls to when the page changes
  document.body.innerHTML = '<div id="main"></div>';
});
