import { beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock('../lib/api', () => ({
    API_BASE: '/api/v1',
    apiFetch: vi.fn(),
}));

import { api } from './queries';
import { apiFetch } from '../lib/api';

describe('api.admin.toggleUser', () => {
    const mockedApiFetch = vi.mocked(apiFetch);

    beforeEach(() => {
        mockedApiFetch.mockReset();
        mockedApiFetch.mockResolvedValue({});
    });

    it('toggles a user status with PATCH', async () => {
        await api.admin.toggleUser('user-1');

        expect(mockedApiFetch).toHaveBeenCalledWith('/users/user-1/status', {
            method: 'PATCH',
            body: undefined,
        });
    });
});

describe('api.admin.resetUserPassword', () => {
    const mockedApiFetch = vi.mocked(apiFetch);

    beforeEach(() => {
        mockedApiFetch.mockReset();
        mockedApiFetch.mockResolvedValue({ message: 'Kata sandi pengguna berhasil direset.' });
    });

    it('posts the new password and confirmation to the reset endpoint', async () => {
        const data = { password: 'baru-12345', password_confirmation: 'baru-12345' };

        await api.admin.resetUserPassword('user-1', data);

        expect(mockedApiFetch).toHaveBeenCalledWith('/users/user-1/reset-password', {
            method: 'POST',
            body: JSON.stringify(data),
        });
    });
});

describe('api.admin.revokeUserSessions', () => {
    const mockedApiFetch = vi.mocked(apiFetch);

    beforeEach(() => {
        mockedApiFetch.mockReset();
        mockedApiFetch.mockResolvedValue({ message: 'Semua sesi pengguna telah diakhiri.' });
    });

    it('posts to the revoke sessions endpoint', async () => {
        await api.admin.revokeUserSessions('user-1');

        expect(mockedApiFetch).toHaveBeenCalledWith('/users/user-1/revoke-sessions', {
            method: 'POST',
            body: undefined,
        });
    });
});
