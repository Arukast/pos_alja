import type { ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import type { UserRecord } from '../../api/types';
import { ApiError } from '../../lib/errors';

type ButtonProps = {
    children?: ReactNode;
    onClick?: () => void;
    loading?: boolean;
    disabled?: boolean;
    variant?: string;
};

type MutationConfig = {
    mutationFn: (data: { password: string; password_confirmation: string }) => Promise<unknown>;
    onSuccess: (response: { message: string; user: UserRecord }) => void;
    onError: (error: unknown) => void;
};

const note =
    'Pengguna akan dikeluarkan dari semua perangkat dan wajib mengganti kata sandi saat masuk berikutnya.';

const state = vi.hoisted(() => ({
    call: 0,
    overrides: {} as Record<number, unknown>,
    writes: new Map<number, unknown>(),
    pending: false,
    mutated: [] as unknown[],
    mutation: null as MutationConfig | null,
    buttons: [] as ButtonProps[],
    resetUserPassword: vi.fn(),
    onClose: vi.fn(),
    onSuccess: vi.fn(),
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

vi.mock('@tanstack/react-query', () => ({
    useMutation: (config: MutationConfig) => {
        state.mutation = config;

        return {
            isPending: state.pending,
            mutate: (data: { password: string; password_confirmation: string }) => {
                state.mutated.push(data);
            },
        };
    },
}));

vi.mock('../../api/queries', () => ({
    api: {
        admin: {
            resetUserPassword: (...args: unknown[]) => state.resetUserPassword(...args),
        },
    },
}));

vi.mock('../ui/Modal', () => ({
    Modal: (props: {
        title: string;
        description?: string;
        children?: ReactNode;
        footer?: ReactNode;
    }) => (
        <div>
            <h2>{props.title}</h2>
            {props.description ? <p>{props.description}</p> : null}
            {props.children}
            {props.footer}
        </div>
    ),
}));

vi.mock('../ui/Button', () => ({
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

import { ResetUserPasswordModal } from './ResetUserPasswordModal';

const user = (overrides: Partial<UserRecord> = {}): UserRecord => ({
    id: 'u2',
    name: 'Staf Cabang',
    username: 'staf',
    email: 'staf@example.test',
    email_verified_at: null,
    role: 'cashier',
    is_active: true,
    phone: null,
    address: null,
    branch: { id: 'b1', name: 'Cabang Satu', code: 'CBG-1' },
    must_change_password: false,
    last_login_at: null,
    ...overrides,
});

function renderModal(overrides: Record<number, unknown> = {}): string {
    state.call = 0;
    state.overrides = overrides;
    state.writes.clear();
    state.buttons = [];

    return renderToStaticMarkup(
        <ResetUserPasswordModal
            user={user()}
            open
            onClose={state.onClose}
            onSuccess={state.onSuccess}
        />
    );
}

function resetButtonProps(): ButtonProps {
    const found = state.buttons.find((props) => props.children === 'Reset kata sandi');

    expect(found, 'reset submit button').toBeDefined();

    return found!;
}

beforeEach(() => {
    state.call = 0;
    state.overrides = {};
    state.writes.clear();
    state.pending = false;
    state.mutated = [];
    state.mutation = null;
    state.buttons = [];
    state.resetUserPassword.mockReset();
    state.resetUserPassword.mockResolvedValue({
        message: 'Kata sandi pengguna berhasil direset.',
        user: user({ must_change_password: true }),
    });
    state.onClose.mockReset();
    state.onSuccess.mockReset();
});

afterEach(() => {
    vi.restoreAllMocks();
});

describe('ResetUserPasswordModal', () => {
    it('renders the reset copy, note, and password fields', () => {
        const html = renderModal();

        expect(html).toContain('Reset kata sandi');
        expect(html).toContain(note);
        expect(html).toContain('Kata sandi baru');
        expect(html).toContain('Konfirmasi kata sandi baru');
        expect(html).toContain('type="password"');
        expect(html).toContain('border-warning/20');
        expect(html).toContain('bg-warning-container');
        expect(html).toContain('text-on-warning-container');
        expect(html).not.toContain('amber');
        expect(html).not.toContain('text-red-');
    });

    it('validates a mismatched confirmation before calling the API', () => {
        renderModal({ 0: 'baru-12345', 1: 'berbeda-12345' });

        resetButtonProps().onClick?.();

        expect(state.mutated).toEqual([]);

        const errorState = Object.fromEntries(state.writes.entries());
        const html = renderModal(errorState);

        expect(html).toContain('Konfirmasi kata sandi tidak cocok.');
    });

    it('submits password and confirmation through the reset API and forwards the message', async () => {
        const html = renderModal({ 0: 'baru-12345', 1: 'baru-12345' });

        expect(html).toContain(note);
        resetButtonProps().onClick?.();

        expect(state.mutated).toEqual([
            { password: 'baru-12345', password_confirmation: 'baru-12345' },
        ]);
        expect(state.mutation).not.toBeNull();

        await state.mutation!.mutationFn(state.mutated[0] as {
            password: string;
            password_confirmation: string;
        });

        expect(state.resetUserPassword).toHaveBeenCalledWith('u2', {
            password: 'baru-12345',
            password_confirmation: 'baru-12345',
        });

        state.mutation!.onSuccess({
            message: 'Kata sandi pengguna berhasil direset.',
            user: user({ must_change_password: true }),
        });

        expect(state.onSuccess).toHaveBeenCalledWith('Kata sandi pengguna berhasil direset.');
    });

    it('maps API field errors and does not call onSuccess on failure', () => {
        renderModal({ 0: 'pendek', 1: 'pendek' });
        resetButtonProps().onClick?.();

        state.mutation!.onError(
            new ApiError(422, {
                message: 'Data tidak valid.',
                errors: { password: ['Kata sandi minimal 8 karakter.'] },
            })
        );

        expect(state.onSuccess).not.toHaveBeenCalled();

        const errorState = Object.fromEntries(state.writes.entries());
        const html = renderModal(errorState);

        expect(html).toContain('Kata sandi minimal 8 karakter.');
    });

    it('disables the controls while the reset is pending', () => {
        state.pending = true;

        const html = renderModal();

        expect(resetButtonProps().loading).toBe(true);
        expect(html.match(/disabled/g)?.length).toBeGreaterThanOrEqual(3);
        expect(state.buttons.find((props) => props.children === 'Batal')?.disabled).toBe(true);
    });
});
