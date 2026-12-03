import { describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import { router } from '@inertiajs/vue3';
import { showError } from '@craftcms/cp';
import ImportPage from '../../assets/pages/Import.vue';

const props = {
  title: 'Import',
  categories: [{ label: 'site', value: 'site' }],
  languageHeaders: {},
  selectedCategory: 'site',
};

// A file dropped on an element (jsdom has no DataTransfer)
function drop (element, file) {
  const event = new Event('drop', { bubbles: true, cancelable: true });
  Object.defineProperty(event, 'dataTransfer', { value: { files: [file], types: ['Files'] } });
  element.dispatchEvent(event);
  return event;
}

describe('the import page', () => {
  it('imports a CSV file dropped on the file field', async () => {
    const wrapper = mount(ImportPage, { props, attachTo: document.getElementById('main') });
    const file = new File(['Key,fr\nHome,Accueil'], 'translations.csv', { type: 'text/csv' });

    const event = drop(wrapper.find('.file-input').element, file);
    await wrapper.vm.$nextTick();

    // Not opened by the browser
    expect(event.defaultPrevented).toBe(true);
    expect(wrapper.find('.file-name').text()).toBe('translations.csv');

    const importButton = wrapper.findAll('craft-button').find(button => button.text() === 'Import');
    await importButton.trigger('click');
    expect(router.post).toHaveBeenCalledWith(expect.stringContaining('translations-admin/import/import'), { category: 'site', file }, expect.anything());
  });

  it('refuses a dropped file that is not a CSV file', async () => {
    const wrapper = mount(ImportPage, { props, attachTo: document.getElementById('main') });

    drop(wrapper.find('.file-input').element, new File(['x'], 'translations.xlsx'));
    await wrapper.vm.$nextTick();

    expect(showError).toHaveBeenCalledWith(expect.stringContaining('isn’t a CSV file'));
    expect(wrapper.find('.file-name').text()).toBe('No file chosen');
  });
});
