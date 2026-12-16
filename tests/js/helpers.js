import { mount } from '@vue/test-utils';
import { clone } from '../../assets/helpers';
import { store } from '../../assets/store/TranslationsStore';

export { resetStore } from '../../assets/store/TranslationsStore';

export const languages = [
  { id: 'en', displayName: 'English', nativeName: false },
  { id: 'fr', displayName: 'French', nativeName: 'français' },
];

// The action requests of the components (see mocks/craft-cp.js)
export { sendActionRequest } from '@craftcms/cp';

export function mountComponent (component, props = {}) {
  const wrapper = mount(component, {
    props,
    attachTo: document.getElementById('main'),
    global: {
      plugins: [store],
    },
  });

  return { wrapper };
}

export function sourceMessage (id, message, translations = {}, dateCreated = '2026-01-01 00:00:00') {
  return { id, message, dateCreated, languages: { en: '', fr: '', ...translations } };
}

// The messages of a category, as if they were loaded and filtered by the list. The original messages are the saved values,
// used to know which translations are modified
export function setSourceMessages (sourceMessages) {
  store.dispatch('updateLanguages', languages.map(language => ({ ...language, checked: true })));
  store.commit('setSourceMessages', sourceMessages);
  store.commit('setOriginalSourceMessages', clone(sourceMessages));
  store.commit('setFilteredSourceMessages', [...store.state.sourceMessages]);
}

// Messages named "Item 001", "Item 002"…
export function items (count, translations = () => ({})) {
  return Array.from({ length: count }, (_, i) => sourceMessage(i + 1, `Item ${String(i + 1).padStart(3, '0')}`, translations(i + 1)));
}
