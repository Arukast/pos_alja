import type { ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { ApiError } from '../../lib/errors';

type TestUser = {
    id: string;
    name: string;
    username: string;
    email: string | null;
    role: string;
    phone: string | null;
    address: string | null;
    branch: null;
    must_change_password: boolean;
};

type ButtonProps = {
    children?: ReactNode;
    onClick?: () => void;
    loading?: boolean;
    disabled?: boolean;
    variant?: string;
};

const bannerCopy =
    'Kata sandi Anda telah direset. Ganti kata sandi Anda sekarang untuk melanjutkan.';

const state = vi.hoisted(() => ({
    user: null as TestUser | null,
    refresh: vi.fn(),
    navigate: vi.fn(),
    apiFetch: vi.fn(),
    call: 0,
    overrides: {} as Record<number, unknown>,
    writes: new Map<number, unknown>(),
    buttons: [] as ButtonProps[],
}));

vi.mock('react', async (importOriginal) => {
    const actual = await importOriginal<typeof import('react')>();

    return {
        ...actual,
        useState: (initial: unknown) => {
            const index = state.call++;
            const resolved = typeof initial === 'function' ? (initial as () => unknown)() : initial;
            const value = index in state.overrides ? state.overrides[index] : resolved;

            return [
                value,
                (next: unknown) => {
                    const updated =
                        typeof next === 'function'
                            ? (next as (current: unknown) => unknown)(value)
                            : next;

                    state.writes.set(index, updated);
                },
            ];
        },
    };
});

vi.mock('../../auth/useAuth', () => ({
    useAuth: () => ({
        user: state.user,
        refresh: state.refresh,
    }),
}));

vi.mock('react-router', () => ({
    useNavigate: () => state.navigate,
}));

vi.mock('../../lib/api', () => ({
    apiFetch: (...args: unknown[]) => state.apiFetch(...args),
}));

vi.mock('../../components/ui/Button', () => ({
    Button: (props: ButtonProps) => {
        state.buttons.push(props);

        return (
            <button
                type="button"
                disabled={Boolean(props.disabled) || Boolean(props.loading)}
                onClick={props.onClick}
            >
                {props.children}
            </button>
        );
    },
}));

import { ProfilePage } from './ProfilePage';

const user = (overrides: Partial<TestUser> = {}): TestUser => ({
    id: 'u1',
    name: 'Pemilik Utama',
    username: 'owner',
    email: 'owner@example.test',
    role: 'owner',
    phone: null,
    address: null,
    branch: null,
    must_change_password: false,
    ...overrides,
});

function renderPage(overrides: Record<number, unknown> = {}): string {
    state.call = 0;
    state.overrides = overrides;
    state.writes.clear();
    state.buttons = [];

    return renderToStaticMarkup(<ProfilePage />);
}

function button(label: string): ButtonProps {
    const found = state.buttons.find((props) => props.children === label);

    expect(found, `button ${label}`).toBeDefined();

    return found!;
}

beforeEach(() => {
    state.user = user();
    state.refresh.mockReset();
    state.refresh.mockResolvedValue(undefined);
    state.navigate.mockReset();
    state.apiFetch.mockReset();
    state.call = 0;
    state.overrides = {};
    state.writes.clear();
    state.buttons = [];
});

afterEach(() => {
    vi.restoreAllMocks();
});

describe('ProfilePage forced password change', () => {
    it('shows the forced warning banner and hides profile edit and deactivation cards', () => {
        state.user = user({ must_change_password: true });

        const html = renderPage();

        expect(html).toContain(bannerCopy);
        expect(html).toContain('Ubah kata sandi');
        expect(html).toContain('Kata sandi saat ini');
        expect(html).not.toContain('Informasi profil');
        expect(html).not.toContain('Nonaktifkan akun');
        expect(html).toContain('Kata sandi baru tidak boleh sama dengan kata sandi saat ini.');
    });

    it('shows profile edit and deactivation cards for a normal user', () => {
        state.user = user({ must_change_password: false });

        const html = renderPage();

        expect(html).toContain('Informasi profil');
        expect(html).toContain('Nonaktifkan akun');
        expect(html).not.toContain(bannerCopy);
    });

    it('refreshes auth and navigates to the role home after a successful password change', async () => {
        state.user = user({ must_change_password: true, role: 'owner' });
        state.apiFetch.mockResolvedValue(undefined);

        renderPage({
            3: { current_password: 'lama-12345', password: 'baru-12345', password_confirmation: 'baru-12345' },
        });

        button('Perbarui kata sandi').onClick?.();

        await vi.waitFor(() => expect(state.refresh).toHaveBeenCalledTimes(1));
        await vi.waitFor(() =>
            expect(state.navigate).toHaveBeenCalledWith('/owner', { replace: true })
        );
        expect(state.apiFetch).toHaveBeenCalledWith('/auth/password', {
            method: 'PUT',
            body: JSON.stringify({
                current_password: 'lama-12345',
                password: 'baru-12345',
                password_confirmation: 'baru-12345',
            }),
        });
    });

    it('stays on the profile page and shows the success toast after a voluntary password change', async () => {
        state.user = user({ must_change_password: false, role: 'owner' });
        state.apiFetch.mockResolvedValue(undefined);

        renderPage({
            3: { current_password: 'lama-12345', password: 'baru-12345', password_confirmation: 'baru-12345' },
        });

        button('Perbarui kata sandi').onClick?.();

        await vi.waitFor(() => expect(state.writes.get(5)).toBe(false));
        expect(state.refresh).toHaveBeenCalledTimes(1);
        expect(state.navigate).not.toHaveBeenCalled();
        expect(state.apiFetch).toHaveBeenCalledWith('/auth/password', {
            method: 'PUT',
            body: JSON.stringify({
                current_password: 'lama-12345',
                password: 'baru-12345',
                password_confirmation: 'baru-12345',
            }),
        });
        expect([...state.writes.values()]).toContain('Kata sandi diperbarui.');

        const html = renderPage(Object.fromEntries(state.writes.entries()));
        expect(html).toContain('Kata sandi diperbarui.');
    });

    it('maps current password and same-as-current errors with mapApiErrors', async () => {
        state.user = user({ must_change_password: true });
        state.apiFetch.mockRejectedValue(
            new ApiError(422, {
                message: 'Data tidak valid.',
                errors: {
                    current_password: ['Kata sandi saat ini salah.'],
                    password: ['Kata sandi baru tidak boleh sama dengan kata sandi saat ini.'],
                },
            })
        );

        renderPage({
            3: { current_password: 'salah', password: 'lama-12345', password_confirmation: 'lama-12345' },
        });

        button('Perbarui kata sandi').onClick?.();

        await vi.waitFor(() => expect(state.apiFetch).toHaveBeenCalledTimes(1));
        await vi.waitFor(() =>
            expect(
                [...state.writes.values()].some(
                    (value) =>
                        typeof value === 'object' &&
                        value !== null &&
                        'current_password' in value
                )
            ).toBe(true)
        );

        const html = renderPage(Object.fromEntries(state.writes.entries()));

        expect(html).toContain('Kata sandi saat ini salah.');
        expect(html).toContain('Kata sandi baru tidak boleh sama dengan kata sandi saat ini.');
        expect(state.navigate).not.toHaveBeenCalled();
    });
});
