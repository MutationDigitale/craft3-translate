import { describe, expect, it, vi } from 'vitest';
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

  it('imports the file chosen with the button in the chosen category, and clears it once sent', async () => {
    const categories = [...props.categories, { label: 'emails', value: 'emails' }];
    const wrapper = mount(ImportPage, { props: { ...props, categories }, attachTo: document.getElementById('main') });
    const [chooseButton, importButton] = wrapper.findAll('craft-button');
    const input = wrapper.find('input[type=file]');
    const file = new File(['Key,fr\nHome,Accueil'], 'translations.csv', { type: 'text/csv' });

    const click = vi.spyOn(input.element, 'click');
    await chooseButton.trigger('click');
    expect(click).toHaveBeenCalled();
    Object.defineProperty(input.element, 'files', { value: [file] });
    await input.trigger('change');
    expect(wrapper.find('.file-name').text()).toBe('translations.csv');

    await wrapper.find('select').setValue('emails');
    await importButton.trigger('click');
    expect(router.post).toHaveBeenCalledWith(expect.stringContaining('translations-admin/import/import'), { category: 'emails', file }, expect.anything());

    // Not twice
    const { onStart, onFinish } = router.post.mock.lastCall[2];
    onStart();
    await importButton.trigger('click');
    expect(importButton.attributes('disabled')).toBeDefined();
    expect(router.post).toHaveBeenCalledTimes(1);

    // Also after an error: the file has to be chosen again, the browsers can't send it once it's changed
    onFinish();
    await wrapper.vm.$nextTick();
    expect(wrapper.find('.file-name').text()).toBe('No file chosen');
    expect(wrapper.find('select').element.value).toBe('emails');

    // The fixed file, chosen again
    const fixedFile = new File(['Key,fr\nHome,Accueil!'], 'translations.csv', { type: 'text/csv' });
    drop(wrapper.find('.file-input').element, fixedFile);
    await wrapper.vm.$nextTick();
    await importButton.trigger('click');
    expect(router.post.mock.lastCall[1]).toEqual({ category: 'emails', file: fixedFile });
  });

  it('refuses a dropped file that is not a CSV file', async () => {
    const wrapper = mount(ImportPage, { props, attachTo: document.getElementById('main') });

    drop(wrapper.find('.file-input').element, new File(['x'], 'translations.xlsx'));
    await wrapper.vm.$nextTick();

    expect(showError).toHaveBeenCalledWith(expect.stringContaining('isn’t a CSV file'));
    expect(wrapper.find('.file-name').text()).toBe('No file chosen');
  });
});
