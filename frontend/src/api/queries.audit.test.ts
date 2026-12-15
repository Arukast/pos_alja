import { beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock('../lib/api', () => ({
    API_BASE: '/api/v1',
    apiFetch: vi.fn(),
    apiDownload: vi.fn(),
}));

import { api } from './queries';
import { apiDownload, apiFetch } from '../lib/api';

describe('api.auditLog', () => {
    const mockedApiFetch = vi.mocked(apiFetch);

    beforeEach(() => {
        mockedApiFetch.mockReset();
        mockedApiFetch.mockResolvedValue({ activity_log: {} });
    });

    it('fetches a single audit log detail', async () => {
        await api.auditLog('log-1');

        expect(mockedApiFetch).toHaveBeenCalledWith('/audit-logs/log-1');
    });
});

describe('api.exportAuditLogs', () => {
    const mockedApiDownload = vi.mocked(apiDownload);

    beforeEach(() => {
        mockedApiDownload.mockReset();
        mockedApiDownload.mockResolvedValue('jejak-audit-cabang.xlsx');
    });

    it('downloads a branch-scoped xlsx export with the active filters', async () => {
        await api.exportAuditLogs({
            from: '2026-12-01',
            branch_id: 'b1',
            format: 'xlsx',
        });

        expect(mockedApiDownload).toHaveBeenCalledWith(
            '/audit-logs/export?from=2026-12-01&branch_id=b1&format=xlsx',
            'jejak-audit-cabang.xlsx'
        );
    });

    it('downloads a global csv export with the global fallback filename', async () => {
        await api.exportAuditLogs({ search: 'kertas', format: 'csv' });

        expect(mockedApiDownload).toHaveBeenCalledWith(
            '/audit-logs/export?search=kertas&format=csv',
            'jejak-audit-all.csv'
        );
    });
});
