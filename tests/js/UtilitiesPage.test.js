import { describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { showError, showNotice } from '@craftcms/cp';
import UtilitiesPage from '../../assets/pages/Utilities.vue';
import { sendActionRequest } from './helpers';

const ai = { allowed: true, available: true };
// The categories and languages of the page, also the ones of the AI utility
const aiPage = {
  title: 'Utilities',
  ai,
  categories: [{ value: 'site', label: 'site' }, { value: 'emails', label: 'emails' }],
  languages: [{ value: 'en', label: 'English', primary: true }, { value: 'fr', label: 'French' }, { value: 'de', label: 'German' }],
};

describe('the utilities page', () => {
  it('queues the translation of the empty messages with AI', async () => {
    sendActionRequest.mockResolvedValue({ data: { success: true, message: 'Queued', jobs: [], error: null } });
    const wrapper = mount(UtilitiesPage, { props: aiPage });

    // Every category by default
    expect(wrapper.findAll('input.ai-category-checkbox').map(input => [input.element.value, input.element.checked])).toEqual([['site', true], ['emails', true]]);
    await wrapper.find('input.ai-category-checkbox[value=site]').setValue(false);
    // From the messages themselves by default, to the languages other than the first one
    expect(wrapper.find('select.ai-source-select').element.value).toBe('');
    expect(wrapper.findAll('input.ai-target-checkbox').map(input => [input.element.value, input.element.checked])).toEqual([['en', false], ['fr', true], ['de', true]]);
    // A language that isn't a target anymore once it's the source
    await wrapper.find('select.ai-source-select').setValue('fr');
    expect(wrapper.findAll('input.ai-target-checkbox').map(input => [input.element.value, input.element.checked])).toEqual([['en', false], ['de', true]]);
    // Chosen again with another source
    await wrapper.find('select.ai-source-select').setValue('');
    expect(wrapper.findAll('input.ai-target-checkbox').map(input => [input.element.value, input.element.checked])).toEqual([['en', false], ['fr', true], ['de', true]]);
    await wrapper.find('select.ai-source-select').setValue('fr');
    // Chosen again with another source
    await wrapper.find('select.ai-source-select').setValue('');
    expect(wrapper.findAll('input.ai-target-checkbox').map(input => [input.element.value, input.element.checked])).toEqual([['en', false], ['fr', true], ['de', true]]);
    await wrapper.find('select.ai-source-select').setValue('fr');
    await wrapper.find('input.ai-target-checkbox[value=en]').setValue(true);

    await wrapper.find('form.ai-utility__form').trigger('submit');
    await flushPromises();

    expect(sendActionRequest).toHaveBeenCalledWith('POST', 'translations-admin/utilities/translate-empty', {
      data: { categories: ['emails'], sourceLanguage: 'fr', targetLanguages: ['de', 'en'] },
    });
    expect(showNotice).toHaveBeenCalledWith('Queued');
  });

  it('says which categories failed, with the others queued', async () => {
    sendActionRequest.mockResolvedValue({ data: { success: true, message: 'Queued', jobs: [], error: 'Failed in emails' } });
    const wrapper = mount(UtilitiesPage, { props: aiPage });

    await wrapper.find('form.ai-utility__form').trigger('submit');
    await flushPromises();

    expect(showNotice).toHaveBeenCalledWith('Queued');
    expect(showError).toHaveBeenCalledWith('Failed in emails');
    wrapper.unmount();
  });

  it('watches the job of each category, and can\'t translate without a category', async () => {
    sessionStorage.clear();
    sendActionRequest.mockResolvedValue({ data: { success: true, message: 'Queued', jobs: [{ id: 'job-1', category: 'site' }, { id: 'job-2', category: 'emails' }] } });
    const wrapper = mount(UtilitiesPage, { props: aiPage });

    await wrapper.find('form.ai-utility__form').trigger('submit');
    await flushPromises();
    expect(sendActionRequest).toHaveBeenCalledWith('POST', 'translations-admin/utilities/translate-empty', expect.objectContaining({
      data: expect.objectContaining({ categories: ['site', 'emails'] }),
    }));
    expect(JSON.parse(sessionStorage.getItem('translations-admin:ai-jobs'))).toEqual([
      expect.objectContaining({ uid: 'job-1', category: 'site' }),
      expect.objectContaining({ uid: 'job-2', category: 'emails' }),
    ]);

    await wrapper.find('input.ai-category-checkbox[value=site]').setValue(false);
    await wrapper.find('input.ai-category-checkbox[value=emails]').setValue(false);
    expect(wrapper.find('.ai-translate-btn').attributes('disabled')).toBeDefined();
    wrapper.unmount();
    sessionStorage.clear();
  });

  it('tells when no AI provider is available, and shows an error when it can\'t be queued', async () => {
    const unavailable = mount(UtilitiesPage, { props: { ...aiPage, ai: { ...ai, available: false } } });
    expect(unavailable.find('.ai-utility craft-callout').text()).toContain('No AI provider');
    expect(unavailable.find('form.ai-utility__form').exists()).toBe(false);

    sendActionRequest.mockResolvedValue({ data: { success: false, error: 'No AI provider' } });
    const wrapper = mount(UtilitiesPage, { props: aiPage });
    await wrapper.find('form.ai-utility__form').trigger('submit');
    await flushPromises();
    expect(showError).toHaveBeenCalledWith('No AI provider');
  });

  it('hides the AI utility without the permission', () => {
    const wrapper = mount(UtilitiesPage, { props: { ...aiPage, ai: { ...ai, allowed: false } } });

    expect(wrapper.find('.ai-utility').exists()).toBe(false);
  });
});

describe('the limited languages', () => {
  it('only offers the languages the user can save as AI targets', () => {
    const languages = [aiPage.languages[0], { ...aiPage.languages[1], editable: false }, aiPage.languages[2]];
    const wrapper = mount(UtilitiesPage, { props: { ...aiPage, languages } });

    expect(wrapper.findAll('input.ai-target-checkbox').map(input => [input.element.value, input.element.checked])).toEqual([['en', false], ['de', true]]);
  });
});

describe('the translation files', () => {
  const categories = [{ value: 'site', label: 'site' }, { value: 'emails', label: 'emails' }];
  const languages = [{ value: 'en', label: 'English', editable: true }, { value: 'fr', label: 'French', editable: true }];
  const checked = (wrapper, selector) => wrapper.findAll(selector).filter(input => input.element.checked).map(input => input.element.value);

  it('imports and exports the PHP files of the chosen categories and languages, all of them by default', async () => {
    const { router } = await import('@inertiajs/vue3');
    const wrapper = mount(UtilitiesPage, { props: { title: 'Utilities', ai, categories, languages } });

    expect(checked(wrapper, '.php-category-checkbox')).toEqual(['site', 'emails']);
    expect(checked(wrapper, '.php-language-checkbox')).toEqual(['en', 'fr']);
    await wrapper.find('.php-import-btn').trigger('click');
    expect(router.post).toHaveBeenLastCalledWith(expect.stringContaining('translations-admin/utilities/import'), { categories: ['site', 'emails'], languages: ['en', 'fr'] }, expect.any(Object));

    // Not while an action is running
    router.post.mock.lastCall[2].onStart();
    await flushPromises();
    expect(['.parse-btn', '.php-import-btn', '.php-export-btn', '.ai-translate-btn'].filter(button => wrapper.find(button).attributes('disabled') === undefined)).toEqual([]);
    router.post.mock.lastCall[2].onFinish();
    await wrapper.find('.php-category-checkbox[value=site]').setValue(false);
    await wrapper.find('.php-language-checkbox[value=en]').setValue(false);
    // The files are replaced: only once confirmed
    const confirm = vi.spyOn(window, 'confirm').mockReturnValueOnce(false).mockReturnValueOnce(true);
    await wrapper.find('.php-export-btn').trigger('click');
    expect(router.post.mock.lastCall[0]).not.toContain('utilities/export');
    await wrapper.find('.php-export-btn').trigger('click');
    expect(confirm).toHaveBeenCalledTimes(2);
    expect(router.post).toHaveBeenLastCalledWith(expect.stringContaining('translations-admin/utilities/export'), { categories: ['emails'], languages: ['fr'] }, expect.any(Object));
    router.post.mock.lastCall[2].onFinish();

    // Nothing to do without a category or a language
    await wrapper.find('.php-language-checkbox[value=fr]').setValue(false);
    expect(wrapper.find('.php-import-btn').attributes('disabled')).toBeDefined();
    expect(wrapper.find('.php-export-btn').attributes('disabled')).toBeDefined();
  });

  it('only imports and exports the languages the user can save, and hides the choice of a single category', async () => {
    const limited = [languages[0], { ...languages[1], editable: false }];
    const wrapper = mount(UtilitiesPage, { props: { title: 'Utilities', ai, categories: categories.slice(0, 1), languages: limited } });

    expect(wrapper.find('.php-category-checkbox').exists()).toBe(false);
    // Only the languages the user can save are chosen at first
    expect(wrapper.findAll('.php-language-checkbox').map(input => [input.element.value, input.element.checked])).toEqual([['en', true], ['fr', false]]);
    expect(wrapper.find('.php-import-btn').attributes('disabled')).toBeUndefined();

    // The export replaces the files the site falls back to: like the import
    await wrapper.find('.php-language-checkbox[value=fr]').setValue(true);
    expect(wrapper.find('.php-import-btn').attributes('disabled')).toBeDefined();
    expect(wrapper.find('.php-export-btn').attributes('disabled')).toBeDefined();
    expect(wrapper.find('#php-languages-hint').text()).toContain('French');

    await wrapper.find('.php-language-checkbox[value=fr]').setValue(false);
    expect(wrapper.find('.php-import-btn').attributes('disabled')).toBeUndefined();
    expect(wrapper.find('.php-export-btn').attributes('disabled')).toBeUndefined();
    expect(wrapper.find('#php-languages-hint').exists()).toBe(false);
  });

  it('only exports the PHP files where admin changes are allowed, saying why', () => {
    const phpExportError = 'The PHP translation files can’t be exported here.';
    const wrapper = mount(UtilitiesPage, { props: { title: 'Utilities', ai, categories, languages, phpExportError } });

    expect(wrapper.find('.php-export-btn').attributes('disabled')).toBeDefined();
    expect(wrapper.find('.php-export-btn').attributes('aria-describedby')).toBe('php-export-hint');
    expect(wrapper.find('#php-export-hint').text()).toBe(phpExportError);
    // Still imported
    expect(wrapper.find('.php-import-btn').attributes('disabled')).toBeUndefined();
  });

  it('only shows the utilities of the user\'s permissions', () => {
    const withoutPhpFiles = mount(UtilitiesPage, { props: { title: 'Utilities', ai, categories, languages, canUsePhpFiles: false } });
    expect(withoutPhpFiles.find('.php-utility').exists()).toBe(false);
    expect(withoutPhpFiles.find('.parse-btn').exists()).toBe(true);

    const onlyPhpFiles = mount(UtilitiesPage, { props: { title: 'Utilities', ai: { ...ai, allowed: false }, categories, languages, canParse: false } });
    expect(onlyPhpFiles.find('.parse-utility').exists()).toBe(false);
    expect(onlyPhpFiles.find('.php-utility').exists()).toBe(true);
    // No separator before the first utility
    expect(onlyPhpFiles.find('hr').exists()).toBe(false);
  });

  it('parses the templates for the chosen categories, and keeps the choices after an action', async () => {
    const { router } = await import('@inertiajs/vue3');
    const wrapper = mount(UtilitiesPage, { props: { title: 'Utilities', ai, categories, languages } });

    await wrapper.find('.parse-category-checkbox[value=site]').setValue(false);
    await wrapper.find('.parse-btn').trigger('click');
    expect(router.post).toHaveBeenLastCalledWith(expect.stringContaining('translations-admin/utilities/missing'), { categories: ['emails'] }, expect.any(Object));
    expect(router.post.mock.lastCall[2].preserveState).toBe(true);
  });
});
