import { describe, expect, it } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import ExportPage from '../../assets/pages/Export.vue';
import { sendActionRequest } from './helpers';

describe('the export page', () => {
  it('downloads the translations of the chosen category', async () => {
    sendActionRequest.mockResolvedValue({ data: new Blob(['Key']), headers: {} });
    const wrapper = mount(ExportPage, { props: { title: 'Export', categories: [{ label: 'site', value: 'site' }, { label: 'emails', value: 'emails' }] } });

    await wrapper.find('select').setValue('emails');
    await wrapper.find('craft-button').trigger('click');
    await flushPromises();

    expect(sendActionRequest).toHaveBeenCalledWith('POST', 'translations-admin/export/export', { data: { category: 'emails' }, responseType: 'blob' });
    expect(URL.createObjectURL).toHaveBeenCalled();
  });
});
