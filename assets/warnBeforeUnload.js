import { store } from './store/TranslationsStore';

// Warn before leaving the page with unsaved changes, also while they're being saved: the browser can cancel the request
export function warnBeforeUnload (event) {
  if (store.getters.hasPendingChanges) {
    event.preventDefault();
    event.returnValue = '';
  }
}
