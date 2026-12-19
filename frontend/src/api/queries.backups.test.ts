import { beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock('../lib/api', () => ({
    API_BASE: '/api/v1',
    apiDownload: vi.fn(),
    apiFetch: vi.fn(),
}));

import { api } from './queries';
import { apiFetch } from '../lib/api';

describe('backup API helpers', () => {
    const mockedApiFetch = vi.mocked(apiFetch);

    beforeEach(() => {
        mockedApiFetch.mockReset();
        mockedApiFetch.mockResolvedValue(undefined);
    });

    it('deletes a backup with DELETE', async () => {
        await api.deleteBackup('backup-1');

        expect(mockedApiFetch).toHaveBeenCalledWith('/backups/backup-1', {
            method: 'DELETE',
            body: undefined,
        });
    });

    it('prunes retention with POST', async () => {
        await api.pruneBackups();

        expect(mockedApiFetch).toHaveBeenCalledWith('/backups/prune', {
            method: 'POST',
            body: undefined,
        });
    });

    it('tests the R2 connection with POST', async () => {
        await api.testR2();

        expect(mockedApiFetch).toHaveBeenCalledWith('/backup-settings/test-r2', {
            method: 'POST',
            body: undefined,
        });
    });
});
