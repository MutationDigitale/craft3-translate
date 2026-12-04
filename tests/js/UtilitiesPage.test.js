import { describe, expect, it } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { showError, showNotice } from '@craftcms/cp';
import UtilitiesPage from '../../assets/pages/Utilities.vue';
import { sendActionRequest } from './helpers';

const ai = {
  allowed: true,
  available: true,
  categories: [{ value: 'site', label: 'site' }, { value: 'emails', label: 'emails' }],
  languages: [{ value: 'en', label: 'English' }, { value: 'fr', label: 'French' }, { value: 'de', label: 'German' }],
};

describe('the utilities page', () => {
  it('queues the translation of the empty messages with AI', async () => {
    sendActionRequest.mockResolvedValue({ data: { success: true, message: 'Queued' } });
    const wrapper = mount(UtilitiesPage, { props: { title: 'Utilities', ai } });

    await wrapper.find('select.ai-category-select').setValue('emails');
    // From the messages themselves by default, to the languages other than the first one
    expect(wrapper.find('select.ai-source-select').element.value).toBe('');
    expect(wrapper.findAll('input.ai-target-checkbox').map(input => [input.element.value, input.element.checked])).toEqual([['en', false], ['fr', true], ['de', true]]);
    // A language that isn't a target anymore once it's the source
    await wrapper.find('select.ai-source-select').setValue('fr');
    expect(wrapper.findAll('input.ai-target-checkbox').map(input => [input.element.value, input.element.checked])).toEqual([['en', false], ['de', true]]);
    await wrapper.find('input.ai-target-checkbox[value=en]').setValue(true);

    await wrapper.find('form.ai-utility__form').trigger('submit');
    await flushPromises();

    expect(sendActionRequest).toHaveBeenCalledWith('POST', 'translations-admin/utilities/translate-empty', {
      data: { category: 'emails', sourceLanguage: 'fr', targetLanguages: ['de', 'en'] },
    });
    expect(showNotice).toHaveBeenCalledWith('Queued');
  });

  it('tells when no AI provider is available, and shows an error when it can\'t be queued', async () => {
    const unavailable = mount(UtilitiesPage, { props: { title: 'Utilities', ai: { ...ai, available: false } } });
    expect(unavailable.find('.ai-utility craft-callout').text()).toContain('No AI provider');
    expect(unavailable.find('form.ai-utility__form').exists()).toBe(false);

    sendActionRequest.mockResolvedValue({ data: { success: false, error: 'No AI provider' } });
    const wrapper = mount(UtilitiesPage, { props: { title: 'Utilities', ai } });
    await wrapper.find('form.ai-utility__form').trigger('submit');
    await flushPromises();
    expect(showError).toHaveBeenCalledWith('No AI provider');
  });

  it('hides the AI utility without the permission', () => {
    const wrapper = mount(UtilitiesPage, { props: { title: 'Utilities', ai: { ...ai, allowed: false } } });

    expect(wrapper.find('.ai-utility').exists()).toBe(false);
  });
});
