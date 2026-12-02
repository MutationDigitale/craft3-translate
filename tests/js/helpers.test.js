import { describe, expect, it } from 'vitest';
import { http } from '@craftcms/cp';
import { downloadFile, getAction, postAction } from '../../assets/helpers';
import { sendActionRequest } from './helpers';

describe('the helpers of the action requests', () => {
  it('sends the actions with the HTTP client of the control panel', () => {
    postAction('translations-admin/messages/save', { translations: {} });
    getAction('translations-admin/messages/get-translations', { category: 'site' });

    expect(http.post).toHaveBeenCalledWith('/actions/translations-admin/messages/save', { translations: {} });
    expect(http.get).toHaveBeenCalledWith('/actions/translations-admin/messages/get-translations?category=site');
  });

  it('downloads a file named by the response', async () => {
    sendActionRequest.mockResolvedValue({ data: new Blob(['Key']), headers: { 'content-disposition': 'attachment; filename="translations-forms.csv"; filename*=UTF-8\'\'traductions-%C3%A9t%C3%A9.csv' } });
    const names = [];
    const click = HTMLAnchorElement.prototype.click;
    HTMLAnchorElement.prototype.click = function () {
      names.push(this.download);
    };

    try {
      await downloadFile('translations-admin/export/export', { category: 'forms' });
    } finally {
      HTMLAnchorElement.prototype.click = click;
    }

    expect(http.post).toHaveBeenCalledWith('/actions/translations-admin/export/export', { category: 'forms' }, { responseType: 'blob' });
    // The UTF-8 name when there's one
    expect(names).toEqual(['traductions-été.csv']);
  });
});
