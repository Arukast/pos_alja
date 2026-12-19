import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import type { ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import type { UserRecord } from '../../api/types';
import type { RowAction } from '../../components/ui/RowActions';
import { formatLocalDateTime } from '../../lib/dates';

type CapturedButton = {
    children?: ReactNode;
    onClick?: () => void;
    'aria-label'?: string;
    disabled?: boolean;
    loading?: boolean;
    [key: string]: unknown;
};

type ConfirmProps = {
    open: boolean;
    onClose: () => void;
    onConfirm: () => void;
    title: string;
    description?: string;
    confirmLabel: string;
    loading?: boolean;
};

type ResetModalProps = {
    user: UserRecord | null;
    open: boolean;
    onClose: () => void;
    onSuccess: (message: string) => void;
};

type MutationConfig = {
    mutationFn: (variables: string) => Promise<unknown>;
    onSuccess?: (data: unknown) => void;
    onError?: (error: unknown) => void;
};

type MutationEntry = {
    config: MutationConfig;
    mutate: ReturnType<typeof vi.fn>;
};

const state = vi.hoisted(() => ({
    authUser: { id: 'm1', role: 'manager', branch: { id: 'b1', name: 'Cabang Satu' } },
    users: [] as UserRecord[],
    invalidateQueries: vi.fn(),
    createUser: vi.fn(),
    updateUser: vi.fn(),
    resetUserPassword: vi.fn(),
    revokeUserSessions: vi.fn(),
    usersApi: vi.fn(),
    crudProps: null as Record<string, unknown> | null,
    mutations: [] as MutationEntry[],
    confirmProps: [] as ConfirmProps[],
    resetModalProps: [] as ResetModalProps[],
    buttons: [] as CapturedButton[],
    react: {
        call: 0,
        overrides: {} as Record<number, unknown>,
        writes: new Map<number, unknown>(),
    },
}));

vi.mock('react', async (importOriginal) => {
    const actual = await importOriginal<typeof import('react')>();

    return {
        ...actual,
        useState: (initial: unknown) => {
            const index = state.react.call++;
            const resolved = typeof initial === 'function' ? (initial as () => unknown)() : initial;
            const value = index in state.react.overrides ? state.react.overrides[index] : resolved;

            return [
                value,
                (next: unknown) => {
                    const updated =
                        typeof next === 'function'
                            ? (next as (current: unknown) => unknown)(value)
                            : next;

                    state.react.writes.set(index, updated);
                },
            ];
        },
    };
});

vi.mock('../../auth/useAuth', () => ({
    useAuth: () => ({ user: state.authUser }),
}));

vi.mock('../../api/queries', () => ({
    api: {
        users: (...args: unknown[]) => state.usersApi(...args),
        materials: vi.fn(),
        stockLedgers: vi.fn(),
        categories: vi.fn(),
        admin: {
            toggleUser: vi.fn().mockResolvedValue({
                user: { name: 'Staf Cabang', is_active: false },
            }),
            createUser: (...args: unknown[]) => state.createUser(...args),
            updateUser: (...args: unknown[]) => state.updateUser(...args),
            resetUserPassword: (...args: unknown[]) => state.resetUserPassword(...args),
            revokeUserSessions: (...args: unknown[]) => state.revokeUserSessions(...args),
            createMaterial: vi.fn(),
            updateMaterial: vi.fn(),
            setMaterialBranchPrice: vi.fn(),
        },
    },
}));

vi.mock('@tanstack/react-query', async (importOriginal) => {
    const actual = await importOriginal<typeof import('@tanstack/react-query')>();

    return {
        ...actual,
        useQueryClient: () => ({ invalidateQueries: state.invalidateQueries }),
        useMutation: (config: MutationConfig) => {
            const entry: MutationEntry = {
                config,
                mutate: vi.fn((variables: string) => {
                    const result = config.mutationFn(variables);

                    void result.then(
                        (data) => config.onSuccess?.(data),
                        (error: unknown) => config.onError?.(error)
                    );

                    return result;
                }),
            };
            state.mutations.push(entry);

            return { ...entry, isPending: false, variables: undefined };
        },
    };
});

vi.mock('../../components/admin/CrudPage', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../../components/admin/CrudPage')>();

    return {
        ...actual,
        CrudPage: (props: Record<string, unknown>) => {
            state.crudProps = props;

            return (actual.CrudPage as unknown as (props: Record<string, unknown>) => ReactNode)(props);
        },
    };
});

vi.mock('../../components/admin/ResetUserPasswordModal', () => ({
    ResetUserPasswordModal: (props: ResetModalProps) => {
        state.resetModalProps.push(props);

        return (
            <div
                data-reset-modal={props.user?.id ?? ''}
                data-reset-open={String(props.open)}
            />
        );
    },
}));

vi.mock('../../components/ui/Button', () => ({
    Button: (props: CapturedButton) => {
        state.buttons.push(props);

        return (
            <button
                type="button"
                aria-label={props['aria-label']}
                disabled={Boolean(props.disabled) || Boolean(props.loading)}
                onClick={props.onClick}
            >
                {props.children}
            </button>
        );
    },
}));

vi.mock('../../components/ui/ConfirmDialog', () => ({
    ConfirmDialog: (props: ConfirmProps) => {
        state.confirmProps.push(props);

        return <div data-confirm-title={props.title} />;
    },
}));

import { ManagerUsersPage } from './AdminPages';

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

const page = <T,>(data: T[]) => ({
    data,
    links: { first: null, last: null, prev: null, next: null },
    meta: { current_page: 1, last_page: 1, per_page: 15, total: data.length },
});

function resetRenderState(overrides: Record<number, unknown> = {}) {
    state.react.call = 0;
    state.react.overrides = overrides;
    state.react.writes.clear();
    state.crudProps = null;
    state.mutations = [];
    state.confirmProps = [];
    state.resetModalProps = [];
    state.buttons = [];
}

function renderManagerUsers(overrides: Record<number, unknown> = {}): string {
    resetRenderState(overrides);
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    client.setQueryData(['manager', 'users', '', '', '', '', '', 1], page(state.users));

    return renderToStaticMarkup(
        <QueryClientProvider client={client}>
            <ManagerUsersPage />
        </QueryClientProvider>
    );
}

function findButton(label: string): CapturedButton {
    const found = state.buttons.find(
        (props) => props.children === label || props['aria-label'] === label
    );

    expect(found, `button ${label}`).toBeDefined();

    return found!;
}

beforeEach(() => {
    state.authUser = { id: 'm1', role: 'manager', branch: { id: 'b1', name: 'Cabang Satu' } };
    state.users = [];
    state.invalidateQueries.mockClear();
    state.createUser.mockReset();
    state.createUser.mockResolvedValue({ user: user() });
    state.updateUser.mockReset();
    state.updateUser.mockResolvedValue({ user: user() });
    state.resetUserPassword.mockReset();
    state.resetUserPassword.mockResolvedValue({
        message: 'Kata sandi pengguna berhasil direset.',
        user: user({ must_change_password: true }),
    });
    state.revokeUserSessions.mockReset();
    state.revokeUserSessions.mockResolvedValue({
        message: 'Semua sesi pengguna telah diakhiri.',
    });
    state.usersApi.mockReset();
    state.usersApi.mockImplementation(() =>
        Promise.resolve({
            data: state.users,
            links: { first: null, last: null, prev: null, next: null },
            meta: { current_page: 1, last_page: 1, per_page: 15, total: state.users.length },
        })
    );
    resetRenderState();
});

describe('ManagerUsersPage', () => {
    it('test_filter_bar_has_search_staff_roles_and_status', () => {
        const html = renderManagerUsers();

        expect(html).toContain('Cari pengguna');
        expect(html).toContain('Nama, username, email, telepon');
        expect(html).toContain('Peran');
        expect(html).toContain('Status');
        expect(html).toContain('Semua peran');
        expect(html).toContain('>Kasir</option>');
        expect(html).toContain('>Desainer</option>');
        expect(html).toContain('>Produksi</option>');
        expect(html).not.toContain('>Pemilik</option>');
        expect(html).not.toContain('>Manajer</option>');
        expect(html).toContain('>Semua</option>');
        expect(html).toContain('>Aktif</option>');
        expect(html).toContain('>Nonaktif</option>');
    });

    it('test_query_key_and_query_fn_include_filters', async () => {
        renderManagerUsers({
            0: 'budi',
            1: 'budi',
            2: 'designer',
            3: '0',
        });

        expect(state.crudProps!.queryKey).toEqual([
            'manager',
            'users',
            'budi',
            'designer',
            '0',
        ]);

        const queryFn = state.crudProps!.queryFn as (params: Record<string, unknown>) => Promise<unknown>;
        await queryFn({ page: 2, sort: 'last_login_at', direction: 'asc' });

        expect(state.usersApi).toHaveBeenCalledWith({
            page: 2,
            search: 'budi',
            role: 'designer',
            is_active: '0',
            sort: 'last_login_at',
            direction: 'asc',
        });
    });

    it('test_default_query_sends_undefined_status_filter', async () => {
        renderManagerUsers();
        const queryFn = state.crudProps!.queryFn as (params: Record<string, unknown>) => Promise<unknown>;

        await queryFn({ page: 1, sort: 'name', direction: 'asc' });

        expect(state.usersApi).toHaveBeenCalledWith({
            page: 1,
            search: '',
            role: '',
            is_active: undefined,
            sort: 'name',
            direction: 'asc',
        });
    });

    it('test_login_terakhir_column_is_responsive_sortable_and_formatted', () => {
        const rowWithoutLogin = user({ id: 'u2', name: 'Staf Cabang', last_login_at: null });
        const rowWithLogin = user({
            id: 'u3',
            name: 'Staf Login',
            last_login_at: '2026-11-30T10:00:00Z',
        });
        state.users = [rowWithoutLogin, rowWithLogin];

        const html = renderManagerUsers();
        const columns = state.crudProps!.columns as Array<{
            header: string;
            className?: string;
            sortKey?: string;
            cell: (row: UserRecord) => ReactNode;
        }>;
        const loginColumn = columns.find((column) => column.header === 'Login Terakhir');

        expect(loginColumn).toMatchObject({
            className: 'hidden lg:table-cell',
            sortKey: 'last_login_at',
        });
        expect(loginColumn!.cell(rowWithoutLogin)).toBe('Belum pernah');
        expect(loginColumn!.cell(rowWithLogin)).toBe(
            formatLocalDateTime('2026-11-30T10:00:00Z')
        );
        expect(html).toContain('Belum pernah');
    });

    it('test_self_row_has_no_edit_reset_or_revoke_actions', () => {
        state.users = [user({ id: 'm1', name: 'Manajer Cabang', role: 'manager' })];

        const html = renderManagerUsers();

        expect(html).not.toContain('aria-label="Ubah Manajer Cabang"');
        expect(html).not.toContain('aria-label="Reset sandi Manajer Cabang"');
        expect(html).not.toContain('aria-label="Keluar paksa Manajer Cabang"');
        expect(html).not.toContain('>Reset Sandi</button>');
        expect(html).not.toContain('>Keluar Paksa</button>');
    });

    it('test_reset_password_action_opens_modal_and_invalidates_after_success', () => {
        const staff = user({ id: 'u2', name: 'Staf Cabang' });
        state.users = [user({ id: 'm1', name: 'Manajer Cabang', role: 'manager' }), staff];

        renderManagerUsers();
        findButton('Reset sandi Staf Cabang').onClick?.();

        const resetOverrides = Object.fromEntries(state.react.writes.entries());
        renderManagerUsers(resetOverrides);

        expect(state.resetModalProps.at(-1)).toMatchObject({
            user: staff,
            open: true,
        });

        state.resetModalProps.at(-1)!.onSuccess('Kata sandi pengguna berhasil direset.');

        expect(state.invalidateQueries).toHaveBeenCalledWith({ queryKey: ['manager', 'users'] });
        expect(state.invalidateQueries).toHaveBeenCalledWith({ queryKey: ['dashboard'] });

        const afterSuccess = Object.fromEntries(state.react.writes.entries());
        const html = renderManagerUsers(afterSuccess);

        expect(html).toContain('Kata sandi pengguna berhasil direset.');
    });

    it('test_force_logout_action_confirms_and_revokes_sessions', async () => {
        const staff = user({ id: 'u2', name: 'Staf Cabang' });
        state.users = [user({ id: 'm1', name: 'Manajer Cabang', role: 'manager' }), staff];

        renderManagerUsers();
        const rowActions = state.crudProps!.rowActions as (row: UserRecord) => RowAction[];
        const keluar = rowActions(staff).find((action) => action.label === 'Keluar Paksa');
        expect(keluar?.ariaLabel).toBe('Keluar paksa Staf Cabang');
        expect(keluar?.destructive).toBe(true);
        keluar!.onSelect!();

        const revokeOverrides = Object.fromEntries(state.react.writes.entries());
        renderManagerUsers(revokeOverrides);

        const confirm = state.confirmProps.find(
            (props) => props.title.includes('Staf Cabang') && props.confirmLabel === 'Keluar Paksa'
        );

        expect(confirm?.open).toBe(true);
        expect(confirm?.confirmLabel).toBe('Keluar Paksa');

        confirm!.onConfirm();

        await vi.waitFor(() =>
            expect(state.revokeUserSessions).toHaveBeenCalledWith('u2')
        );
        await vi.waitFor(() =>
            expect(state.invalidateQueries).toHaveBeenCalledWith({
                queryKey: ['manager', 'users'],
            })
        );
        expect(state.invalidateQueries).toHaveBeenCalledWith({ queryKey: ['dashboard'] });
        expect(
            [...state.react.writes.values()].some(
                (value) =>
                    typeof value === 'object' &&
                    value !== null &&
                    'message' in value &&
                    String(value.message).includes('Semua sesi pengguna telah diakhiri.')
            )
        ).toBe(true);
    });

    it('test_create_and_update_assign_the_manager_branch', async () => {
        renderManagerUsers();

        const create = state.crudProps!.create as (values: Record<string, unknown>) => Promise<unknown>;
        await create({ name: 'Staf Baru', role: 'cashier' });

        expect(state.createUser).toHaveBeenCalledWith({
            name: 'Staf Baru',
            role: 'cashier',
            branch_id: 'b1',
        });

        const update = state.crudProps!.update as (
            id: string,
            values: Record<string, unknown>
        ) => Promise<unknown>;
        await update('u2', { name: 'Staf Lama', role: 'designer' });

        expect(state.updateUser).toHaveBeenCalledWith('u2', {
            name: 'Staf Lama',
            role: 'designer',
            branch_id: 'b1',
        });
    });
});
