import { describe, expect, it } from 'vitest';
import { formatDate, http } from '@craftcms/cp';
import { downloadFile, formatDbDate, getAction, postAction, requestError } from '../../assets/helpers';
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

  it('reads the JSON error of a failed download', async () => {
    const error = { response: { status: 403, data: new Blob([JSON.stringify({ message: 'This action is unauthorized.' })], { type: 'application/json' }) } };
    sendActionRequest.mockRejectedValue(error);

    await expect(downloadFile('translations-admin/export/export', {})).rejects.toBe(error);
    expect(requestError(error, 'Translations could not be exported')).toBe('Translations could not be exported. This action is unauthorized.');
  });

  it('adds the reason the server refused a request to its error, not the error of a server failure', () => {
    const failed = (status, data) => ({ response: { status, data } });

    expect(requestError(failed(403, { message: 'This action is unauthorized.' }), 'Translations not saved')).toBe('Translations not saved. This action is unauthorized.');
    expect(requestError(failed(419, { message: 'CSRF token mismatch.' }), 'The translation with AI couldn’t be queued.')).toBe('The translation with AI couldn’t be queued. CSRF token mismatch.');
    expect(requestError(failed(400, { error: 'Invalid category.' }), 'Translations not saved')).toBe('Translations not saved. Invalid category.');
    expect(requestError(failed(500, { message: 'Server Error' }), 'Translations not saved')).toBe('Translations not saved');
    expect(requestError(failed(403, ''), 'Translations not saved')).toBe('Translations not saved');
    expect(requestError(new Error('Network Error'), 'Translations not saved')).toBe('Translations not saved');
  });
});

describe('the dates', () => {
  it('formats the dates of the database as UTC, like the dates of the control panel', () => {
    formatDbDate('2026-12-01 19:15:40');

    expect(formatDate).toHaveBeenCalledWith('2026-12-01T19:15:40Z', { dateStyle: 'medium', timeStyle: 'short' });
    expect(formatDbDate(null)).toBe('');
  });
});
