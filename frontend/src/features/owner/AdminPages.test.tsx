import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import type { ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import type { Branch, BranchReceiptSettings, UserRecord } from '../../api/types';
import type { RowAction } from '../../components/ui/RowActions';
import { formatLocalDateTime } from '../../lib/dates';
import { DEFAULT_RECEIPT_SETTINGS, formatTermsText } from '../../lib/receiptSettings';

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
    authUser: { id: 'u1', role: 'owner' },
    branches: [] as Branch[],
    users: [] as UserRecord[],
    invalidateQueries: vi.fn(),
    branchesApi: vi.fn(),
    createBranch: vi.fn(),
    updateBranch: vi.fn(),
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

vi.mock('../../hooks/useBranches', () => ({
    useBranches: () => ({ data: { data: state.branches } }),
}));

vi.mock('../../api/queries', () => ({
    api: {
        users: (...args: unknown[]) => state.usersApi(...args),
        branches: (...args: unknown[]) => state.branchesApi(...args),
        admin: {
            createBranch: (...args: unknown[]) => state.createBranch(...args),
            updateBranch: (...args: unknown[]) => state.updateBranch(...args),
            toggleBranch: vi.fn(),
            createUser: vi.fn(),
            updateUser: vi.fn(),
            toggleUser: vi.fn().mockResolvedValue({
                user: { name: 'Staf Cabang', is_active: false },
            }),
            resetUserPassword: (...args: unknown[]) => state.resetUserPassword(...args),
            revokeUserSessions: (...args: unknown[]) => state.revokeUserSessions(...args),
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

import { BranchesPage, OwnerUsersPage } from './AdminPages';

const branch = (overrides: Partial<Branch> = {}): Branch => ({
    id: 'b1',
    name: 'Cabang Satu',
    code: 'CBG-1',
    address: null,
    phone: null,
    is_active: true,
    reseller_discount_percent: '5.00',
    min_dp_percent: '70.00',
    priority_high_fee_type: 'percent',
    priority_high_fee_value: '0.00',
    priority_urgent_fee_type: 'percent',
    priority_urgent_fee_value: '0.00',
    settings: null,
    ...overrides,
});

const receiptSettings = (
    overrides: Partial<BranchReceiptSettings> = {}
): BranchReceiptSettings => ({
    ...DEFAULT_RECEIPT_SETTINGS,
    has_custom_terms: false,
    has_custom_footer: false,
    ...overrides,
});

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

function renderOwnerUsers(overrides: Record<number, unknown> = {}): string {
    resetRenderState(overrides);
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    client.setQueryData(['owner', 'users', '', '', 'all', '', '', '', 1], page(state.users));

    return renderToStaticMarkup(
        <QueryClientProvider client={client}>
            <OwnerUsersPage />
        </QueryClientProvider>
    );
}

function renderBranches(overrides: Record<number, unknown> = {}): string {
    resetRenderState(overrides);
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    client.setQueryData(['owner', 'branches', '', '', '', 1], page(state.branches));

    return renderToStaticMarkup(
        <QueryClientProvider client={client}>
            <BranchesPage />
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
    state.authUser = { id: 'u1', role: 'owner' };
    state.branches = [branch()];
    state.users = [];
    state.invalidateQueries.mockClear();
    state.branchesApi.mockReset();
    state.branchesApi.mockImplementation(() =>
        Promise.resolve({
            data: state.branches,
            links: { first: null, last: null, prev: null, next: null },
            meta: { current_page: 1, last_page: 1, per_page: 15, total: state.branches.length },
        })
    );
    state.createBranch.mockReset();
    state.updateBranch.mockReset();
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
    state.createBranch.mockResolvedValue({ branch: branch() });
    state.updateBranch.mockResolvedValue({ branch: branch() });
    resetRenderState();
});

describe('OwnerUsersPage', () => {
    it('test_owner_row_has_no_edit_action', () => {
        state.users = [
            user({ id: 'u1', name: 'Pemilik Utama', role: 'owner', branch: null }),
            user({ id: 'u2', name: 'Staf Cabang' }),
        ];

        const html = renderOwnerUsers();

        expect(html).toContain('aria-label="Ubah Staf Cabang"');
        expect(html).not.toContain('aria-label="Ubah Pemilik Utama"');
        expect(html).not.toContain('aria-label="Reset sandi Pemilik Utama"');
        expect(html).not.toContain('aria-label="Keluar paksa Pemilik Utama"');
    });

    it('test_create_user_branch_options_exclude_inactive', () => {
        const inactive = branch({ id: 'b2', name: 'Cabang Dua', is_active: false });
        state.branches = [branch(), inactive];
        renderOwnerUsers();

        const fields = state.crudProps!.fields as Array<{
            key: string;
            options?: Array<{ value: string; label: string }> | ((row: UserRecord | null, values: Record<string, unknown>) => Array<{ value: string; label: string }>);
        }>;
        const branchField = fields.find((field) => field.key === 'branch_id');
        expect(branchField?.options).toBeTypeOf('function');

        const options = branchField!.options as (row: UserRecord | null, values: Record<string, unknown>) => Array<{ value: string; label: string }>;

        expect(options(null, {})).toEqual([{ value: 'b1', label: 'Cabang Satu' }]);
        expect(
            options(
                user({
                    id: 'u3',
                    branch: { id: 'b2', name: 'Cabang Dua', code: 'CBG-2' },
                }),
                {}
            )
        ).toEqual([
            { value: 'b1', label: 'Cabang Satu' },
            { value: 'b2', label: 'Cabang Dua (nonaktif)' },
        ]);
    });

    it('test_create_user_required_fields', () => {
        renderOwnerUsers();

        const fields = state.crudProps!.fields as Array<{ key: string; required?: boolean }>;
        for (const key of ['email', 'password', 'password_confirmation', 'role']) {
            expect(fields.find((field) => field.key === key)?.required).toBe(true);
        }
    });

    it('test_filter_bar_has_all_labels_and_options', () => {
        const html = renderOwnerUsers();

        expect(html).toContain('Cari pengguna');
        expect(html).toContain('Nama, username, email, telepon');
        expect(html).toContain('Peran');
        expect(html).toContain('Cabang');
        expect(html).toContain('Status');
        expect(html).toContain('Semua cabang');
        expect(html).toContain('Cabang Satu');
        expect(html).toContain('Semua peran');
        expect(html).toContain('>Semua</option>');
        expect(html).toContain('>Aktif</option>');
        expect(html).toContain('>Nonaktif</option>');
    });

    it('test_query_key_and_query_fn_include_all_filters', async () => {
        renderOwnerUsers({
            0: 'budi',
            1: 'budi',
            2: 'cashier',
            3: 'b2',
            4: '1',
        });

        expect(state.crudProps!.queryKey).toEqual([
            'owner',
            'users',
            'budi',
            'cashier',
            'b2',
            '1',
        ]);

        const queryFn = state.crudProps!.queryFn as (params: Record<string, unknown>) => Promise<unknown>;
        await queryFn({ page: 2, sort: 'last_login_at', direction: 'desc' });

        expect(state.usersApi).toHaveBeenCalledWith({
            page: 2,
            search: 'budi',
            role: 'cashier',
            branch_id: 'b2',
            is_active: '1',
            sort: 'last_login_at',
            direction: 'desc',
        });
    });

    it('test_default_query_uses_all_branches_and_no_status_filter', async () => {
        renderOwnerUsers();
        const queryFn = state.crudProps!.queryFn as (params: Record<string, unknown>) => Promise<unknown>;

        await queryFn({ page: 1, sort: 'name', direction: 'asc' });

        expect(state.usersApi).toHaveBeenCalledWith({
            page: 1,
            search: '',
            role: '',
            branch_id: 'all',
            is_active: undefined,
            sort: 'name',
            direction: 'asc',
        });
    });

    it('test_columns_include_phone_and_last_login_with_responsive_classes', () => {
        const self = user({ id: 'u1', name: 'Pemilik Utama', role: 'owner', branch: null });
        const rowWithPhone = user({
            id: 'u2',
            name: 'Staf Cabang',
            phone: '08123456789',
            last_login_at: null,
        });
        const rowWithLogin = user({
            id: 'u3',
            name: 'Staf Login',
            phone: null,
            last_login_at: '2026-11-30T10:00:00Z',
        });
        state.users = [self, rowWithPhone, rowWithLogin];

        const html = renderOwnerUsers();
        const columns = state.crudProps!.columns as Array<{
            header: string;
            className?: string;
            sortKey?: string;
            cell: (row: UserRecord) => ReactNode;
        }>;
        const phoneColumn = columns.find((column) => column.header === 'Telepon');
        const loginColumn = columns.find((column) => column.header === 'Login Terakhir');
        const branchColumn = columns.find((column) => column.header === 'Cabang');

        expect(phoneColumn).toMatchObject({ className: 'hidden lg:table-cell' });
        expect(phoneColumn!.cell(rowWithPhone)).toBe('08123456789');
        expect(phoneColumn!.cell(rowWithLogin)).toBe('-');
        expect(loginColumn).toMatchObject({
            className: 'hidden xl:table-cell',
            sortKey: 'last_login_at',
        });
        expect(loginColumn!.cell(rowWithPhone)).toBe('Belum pernah');
        expect(loginColumn!.cell(rowWithLogin)).toBe(
            formatLocalDateTime('2026-11-30T10:00:00Z')
        );
        expect(branchColumn).toMatchObject({ sortKey: 'branch_id' });
        expect(html).toContain('08123456789');
        expect(html).toContain('Belum pernah');
    });

    it('test_reset_password_action_opens_modal_and_invalidates_after_success', () => {
        const staff = user({ id: 'u2', name: 'Staf Cabang' });
        state.users = [user({ id: 'u1', name: 'Pemilik Utama', role: 'owner', branch: null }), staff];

        renderOwnerUsers();
        findButton('Reset sandi Staf Cabang').onClick?.();

        const resetOverrides = Object.fromEntries(state.react.writes.entries());
        renderOwnerUsers(resetOverrides);

        expect(state.resetModalProps.at(-1)).toMatchObject({
            user: staff,
            open: true,
        });

        state.resetModalProps.at(-1)!.onSuccess('Kata sandi pengguna berhasil direset.');

        expect(state.invalidateQueries).toHaveBeenCalledWith({ queryKey: ['owner', 'users'] });
        expect(state.invalidateQueries).toHaveBeenCalledWith({ queryKey: ['dashboard'] });

        const afterSuccess = Object.fromEntries(state.react.writes.entries());
        const html = renderOwnerUsers(afterSuccess);

        expect(html).toContain('Kata sandi pengguna berhasil direset.');
    });

    it('test_force_logout_action_confirms_and_revokes_sessions', async () => {
        const staff = user({ id: 'u2', name: 'Staf Cabang' });
        state.users = [user({ id: 'u1', name: 'Pemilik Utama', role: 'owner', branch: null }), staff];

        renderOwnerUsers();
        const rowActions = state.crudProps!.rowActions as (row: UserRecord) => RowAction[];
        const keluar = rowActions(staff).find((action) => action.label === 'Keluar Paksa');
        expect(keluar?.ariaLabel).toBe('Keluar paksa Staf Cabang');
        expect(keluar?.destructive).toBe(true);
        keluar!.onSelect!();

        const revokeOverrides = Object.fromEntries(state.react.writes.entries());
        renderOwnerUsers(revokeOverrides);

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
            expect(state.invalidateQueries).toHaveBeenCalledWith({ queryKey: ['owner', 'users'] })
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
});

describe('BranchesPage', () => {
    it('test_branch_create_invalidates_selector_and_dashboard', async () => {
        renderBranches();

        const create = state.crudProps!.create as (values: Record<string, unknown>) => Promise<unknown>;
        await create({
            name: 'Cabang Baru',
            code: '',
            phone: '',
            address: '',
            reseller_discount_percent: '5',
            min_dp_percent: '70',
            priority_high_fee_type: 'percent',
            priority_high_fee_value: '0',
            priority_urgent_fee_type: 'percent',
            priority_urgent_fee_value: '0',
        });

        expect(state.createBranch).toHaveBeenCalledTimes(1);
        expect(state.invalidateQueries).toHaveBeenCalledWith({
            queryKey: ['branches', 'selector'],
        });
        expect(state.invalidateQueries).toHaveBeenCalledWith({ queryKey: ['dashboard'] });

        state.invalidateQueries.mockClear();
        const update = state.crudProps!.update as (
            id: string,
            values: Record<string, unknown>
        ) => Promise<unknown>;
        await update('b1', { name: 'Cabang Satu', reseller_discount_percent: '5' });

        expect(state.updateBranch).toHaveBeenCalledTimes(1);
        expect(state.invalidateQueries).toHaveBeenCalledWith({
            queryKey: ['branches', 'selector'],
        });
        expect(state.invalidateQueries).toHaveBeenCalledWith({ queryKey: ['dashboard'] });
    });

    it('test_branch_fields_have_bounds_and_step', () => {
        const html = renderBranches();
        const fields = state.crudProps!.fields as Array<{
            key: string;
            min?: string | number;
            max?: string | number;
            step?: string | number;
        }>;

        expect(fields.find((field) => field.key === 'reseller_discount_percent')).toMatchObject({
            min: 0,
            max: 100,
            step: '0.01',
        });
        expect(fields.find((field) => field.key === 'min_dp_percent')).toMatchObject({
            min: 0,
            max: 100,
            step: '0.01',
        });
        expect(fields.find((field) => field.key === 'priority_high_fee_value')).toMatchObject({
            min: 0,
            step: '0.01',
        });
        expect(fields.find((field) => field.key === 'priority_urgent_fee_value')).toMatchObject({
            min: 0,
            step: '0.01',
        });

        const inputs = html.match(/<input[^>]*>/g) ?? [];
        expect(
            inputs.some(
                (input) =>
                    input.includes('min="0"')
                    && input.includes('max="100"')
                    && input.includes('step="0.01"')
            )
        ).toBe(true);
        expect(
            inputs.some(
                (input) =>
                    input.includes('min="0"')
                    && !input.includes('max=')
                    && input.includes('step="0.01"')
            )
        ).toBe(true);
    });

    it('renders a debounced Cari box wired to the branch search query', async () => {
        const html = renderBranches({ 2: 'Cabang Emas' });

        expect(html).toContain('Cari cabang');
        expect(html).toContain('placeholder="Nama atau kode cabang"');
        expect(state.crudProps!.queryKey).toEqual(['owner', 'branches', 'Cabang Emas']);
        expect(state.crudProps!.pageResetKey).toBe('Cabang Emas');

        state.branchesApi.mockClear();
        const queryFn = state.crudProps!.queryFn as (params: {
            page: number;
            sort?: string;
            direction?: string;
        }) => Promise<unknown>;

        await queryFn({ page: 2, sort: 'name', direction: 'asc' });

        expect(state.branchesApi).toHaveBeenCalledTimes(1);
        expect(state.branchesApi).toHaveBeenCalledWith({
            search: 'Cabang Emas',
            page: 2,
            sort: 'name',
            direction: 'asc',
        });
    });

    it('adds Minimal DP and Alamat columns with responsive hidden classes', () => {
        renderBranches();

        const columns = state.crudProps!.columns as Array<{
            header: string;
            className?: string;
            cell: (row: Branch) => unknown;
        }>;
        const minDp = columns.find((column) => column.header === 'Minimal DP');
        const address = columns.find((column) => column.header === 'Alamat');
        const row = branch({ min_dp_percent: '55.00', address: 'Jl. Melati 2' });

        expect(minDp?.className).toContain('hidden md:table-cell');
        expect(minDp?.cell(row)).toBe('55%');
        expect(address?.className).toContain('hidden xl:table-cell');
        expect(address?.cell(row)).toBe('Jl. Melati 2');
        expect(address?.cell(branch({ address: null }))).toBe('-');
    });

    it('adds Pengaturan Nota fields with default placeholders and custom-value extraction', () => {
        const html = renderBranches();
        const fields = state.crudProps!.fields as Array<{
            key: string;
            label: string;
            type?: string;
            defaultValue?: unknown;
            placeholder?: string;
            section?: string;
            options?: Array<{ value: string; label: string }>;
            getValue?: (row: Branch) => unknown;
        }>;
        const field = (key: string) => fields.find((candidate) => candidate.key === key);

        expect(html).toContain('Pengaturan Nota');
        expect(html).toContain('Lebar Kertas Nota');
        expect(html).toContain('Catatan Header');
        expect(html).toContain('Informasi Pembayaran');
        expect(html).toContain('Syarat &amp; Ketentuan');
        expect(html).toContain('Footer Nota');
        expect(html).toContain('>80mm</option>');
        expect(html).toContain('>58mm</option>');
        expect((html.match(/<textarea/g) ?? []).length).toBeGreaterThanOrEqual(2);

        expect(field('receipt_paper_width')).toMatchObject({
            type: 'select',
            defaultValue: '80mm',
            section: 'Pengaturan Nota',
            options: [
                { value: '80mm', label: '80mm' },
                { value: '58mm', label: '58mm' },
            ],
        });
        expect(field('receipt_header_note')).toMatchObject({
            type: 'text',
            section: 'Pengaturan Nota',
        });
        expect(field('receipt_payment_info')).toMatchObject({
            type: 'textarea',
            section: 'Pengaturan Nota',
        });
        expect(field('receipt_terms')).toMatchObject({
            type: 'textarea',
            section: 'Pengaturan Nota',
            placeholder: formatTermsText(DEFAULT_RECEIPT_SETTINGS.terms),
        });
        expect(field('receipt_footer')).toMatchObject({
            type: 'text',
            section: 'Pengaturan Nota',
            placeholder: DEFAULT_RECEIPT_SETTINGS.footer,
        });

        const customBranch = branch({
            receipt_settings: receiptSettings({
                paper_width: '58mm',
                header_note: 'WA CS 0812',
                payment_info: 'Transfer BCA 123',
                terms: ['1. Baris satu', '2. Baris dua'],
                footer: 'Sampai jumpa',
                has_custom_terms: true,
                has_custom_footer: true,
            }),
        });

        expect(field('receipt_paper_width')?.getValue?.(customBranch)).toBe('58mm');
        expect(field('receipt_header_note')?.getValue?.(customBranch)).toBe('WA CS 0812');
        expect(field('receipt_payment_info')?.getValue?.(customBranch)).toBe('Transfer BCA 123');
        expect(field('receipt_terms')?.getValue?.(customBranch)).toBe(
            '1. Baris satu\n2. Baris dua'
        );
        expect(field('receipt_footer')?.getValue?.(customBranch)).toBe('Sampai jumpa');

        const uncustomized = branch({ receipt_settings: receiptSettings() });
        expect(field('receipt_paper_width')?.getValue?.(uncustomized)).toBe('80mm');
        expect(field('receipt_header_note')?.getValue?.(uncustomized)).toBe('');
        expect(field('receipt_payment_info')?.getValue?.(uncustomized)).toBe('');
        expect(field('receipt_terms')?.getValue?.(uncustomized)).toBe('');
        expect(field('receipt_footer')?.getValue?.(uncustomized)).toBe('');
    });

    it('sends flat receipt keys and converts empty values to null on create and update', async () => {
        renderBranches();
        const create = state.crudProps!.create as (
            values: Record<string, unknown>
        ) => Promise<unknown>;
        const baseValues = {
            name: 'Cabang Baru',
            code: '',
            phone: '',
            address: '',
            reseller_discount_percent: '5',
            min_dp_percent: '70',
            priority_high_fee_type: 'percent',
            priority_high_fee_value: '0',
            priority_urgent_fee_type: 'percent',
            priority_urgent_fee_value: '0',
        };

        await create({
            ...baseValues,
            receipt_paper_width: '58mm',
            receipt_header_note: '   ',
            receipt_payment_info: '',
            receipt_terms: ' \n ',
            receipt_footer: '   ',
        });

        expect(state.createBranch).toHaveBeenCalledWith(
            expect.objectContaining({
                receipt_paper_width: '58mm',
                receipt_header_note: null,
                receipt_payment_info: null,
                receipt_terms: null,
                receipt_footer: null,
            })
        );

        state.updateBranch.mockClear();
        const update = state.crudProps!.update as (
            id: string,
            values: Record<string, unknown>
        ) => Promise<unknown>;

        await update('b1', {
            ...baseValues,
            receipt_paper_width: '58mm',
            receipt_header_note: ' WA CS 0812 ',
            receipt_payment_info: ' Transfer BCA 123 ',
            receipt_terms: ' 1. Baris pertama \n\n 2. Baris kedua ',
            receipt_footer: ' Sampai jumpa ',
        });

        expect(state.updateBranch).toHaveBeenCalledWith(
            'b1',
            expect.objectContaining({
                receipt_paper_width: '58mm',
                receipt_header_note: 'WA CS 0812',
                receipt_payment_info: 'Transfer BCA 123',
                receipt_terms: ['1. Baris pertama', '2. Baris kedua'],
                receipt_footer: 'Sampai jumpa',
            })
        );
    });
});
