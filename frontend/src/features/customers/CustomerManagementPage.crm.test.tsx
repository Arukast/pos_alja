import type { ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import type { Customer } from '../../api/types';
import type { RowAction } from '../../components/ui/RowActions';
import { ApiError } from '../../lib/errors';

type CrudPageProps = {
    queryKey: readonly unknown[];
    pageResetKey?: unknown;
    queryFn: (params: {
        page: number;
        sort?: string;
        direction?: 'asc' | 'desc';
    }) => Promise<unknown>;
    columns: Array<{ header: string; sortKey?: string; cell: (row: Customer) => ReactNode }>;
    canEditRow?: (row: Customer) => boolean;
    rowActions?: (row: Customer) => RowAction[];
    toolbar?: ReactNode;
    notice?: { message: string; tone: 'success' | 'error' } | null;
    onNoticeChange?: (notice: { message: string; tone: 'success' | 'error' } | null) => void;
};

type CapturedButton = {
    children?: ReactNode;
    'aria-label'?: string;
    onClick?: () => void;
    disabled?: boolean;
    loading?: boolean;
};

type CapturedConfirmProps = {
    open: boolean;
    title: string;
    description?: string;
    confirmLabel: string;
    loading?: boolean;
    onClose: () => void;
    onConfirm: () => void;
};

type CapturedDetailModalProps = {
    customer: Customer | null;
    open: boolean;
    onClose: () => void;
};

type MutationConfig = {
    mutationFn: (id: string) => Promise<unknown>;
    onSuccess?: (data: unknown) => void;
    onError?: (error: unknown) => void;
};

const state = vi.hoisted(() => ({
    react: {
        call: 0,
        overrides: {} as Record<number, unknown>,
        writes: new Map<number, unknown>(),
    },
    auth: {
        user: { id: 'u1', role: 'owner', branch: { id: 'b1' } as { id: string } | null } as {
            id: string;
            role: string;
            branch: { id: string } | null;
        },
    },
    crud: null as CrudPageProps | null,
    detailModal: null as CapturedDetailModalProps | null,
    confirmProps: [] as CapturedConfirmProps[],
    buttons: [] as CapturedButton[],
    mutations: [] as MutationConfig[],
    mutates: [] as Array<ReturnType<typeof vi.fn>>,
    invalidateQueries: vi.fn(),
    pending: { archive: false, restore: false },
    api: {
        customers: vi.fn(),
        archiveCustomer: vi.fn(),
        restoreCustomer: vi.fn(),
        createCustomer: vi.fn(),
        updateCustomer: vi.fn(),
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

vi.mock('@tanstack/react-query', () => ({
    useQueryClient: () => ({ invalidateQueries: state.invalidateQueries }),
    useMutation: (config: MutationConfig) => {
        const index = state.mutations.length;
        state.mutations.push(config);
        const mutate = vi.fn((id: string) => {
            void config.mutationFn(id).then(
                (data) => config.onSuccess?.(data),
                (error) => config.onError?.(error)
            );
        });
        state.mutates[index] = mutate;

        return {
            mutate,
            isPending: index === 0 ? state.pending.archive : state.pending.restore,
            variables: undefined,
        };
    },
}));

vi.mock('../../api/queries', () => ({
    api: state.api,
}));

vi.mock('../../auth/useAuth', () => ({
    useAuth: () => ({ user: state.auth.user }),
}));

vi.mock('../../hooks/useDebouncedValue', () => ({
    useDebouncedValue: (value: string) => value,
}));

vi.mock('../../components/admin/CrudPage', () => ({
    CrudPage: (props: CrudPageProps) => {
        state.crud = props;

        return (
            <div>
                {props.toolbar}
                {props.notice ? <p role="alert">{props.notice.message}</p> : null}
            </div>
        );
    },
}));

vi.mock('../../components/ui/Button', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../../components/ui/Button')>();

    return {
        ...actual,
        Button: (props: CapturedButton) => {
            state.buttons.push(props);

            return (
                <button
                    type="button"
                    aria-label={props['aria-label']}
                    disabled={props.disabled}
                    onClick={props.onClick}
                >
                    {props.children}
                </button>
            );
        },
    };
});

vi.mock('../../components/ui/ConfirmDialog', () => ({
    ConfirmDialog: (props: CapturedConfirmProps) => {
        state.confirmProps.push(props);

        return props.open ? (
            <div data-confirm="true">
                {props.title}
                {props.description}
                {props.confirmLabel}
            </div>
        ) : null;
    },
}));

vi.mock('./CustomerDetailModal', () => ({
    CustomerDetailModal: (props: CapturedDetailModalProps) => {
        state.detailModal = props;

        return props.open ? <div data-detail={props.customer?.name ?? ''} /> : null;
    },
}));

import { CustomerManagementPage } from './CustomerManagementPage';

const customerFixture = (overrides: Partial<Customer> = {}): Customer => ({
    id: 'c1',
    name: 'Toko Sinar',
    phone: '081234567890',
    email: 'toko@example.test',
    address: 'Jl. Mawar 1',
    institution: 'Masyarakat/Retail',
    institutions: ['Masyarakat/Retail'],
    type: 'Reguler',
    is_archived: false,
    ...overrides,
});

// State indices for CustomerManagementPage:
// 0 searchInput, 1 type, 2 includeArchived, 3 notice, 4 detailCustomer, 5 archiveTarget.
const DETAIL_CUSTOMER_INDEX = 4;
const ARCHIVE_TARGET_INDEX = 5;
const NOTICE_INDEX = 3;

function renderPage(overrides: Record<number, unknown> = {}): string {
    state.react.call = 0;
    state.react.overrides = overrides;
    state.react.writes.clear();
    state.crud = null;
    state.detailModal = null;
    state.confirmProps.length = 0;
    state.buttons.length = 0;
    state.mutations.length = 0;
    state.mutates.length = 0;

    return renderToStaticMarkup(<CustomerManagementPage />);
}

let capturedActions: RowAction[] = [];

function renderRowActions(row: Customer): string {
    capturedActions = state.crud!.rowActions!(row);

    return '';
}

function actionByLabel(label: string): RowAction | undefined {
    return capturedActions.find((action) => action.ariaLabel === label);
}

function writesAsOverrides(base: Record<number, unknown> = {}): Record<number, unknown> {
    return {
        ...base,
        ...Object.fromEntries(state.react.writes.entries()),
    };
}

beforeEach(() => {
    state.auth.user = { id: 'u1', role: 'owner', branch: { id: 'b1' } };
    state.pending = { archive: false, restore: false };
    state.crud = null;
    state.detailModal = null;
    state.confirmProps.length = 0;
    state.buttons.length = 0;
    state.mutations.length = 0;
    state.mutates.length = 0;
    state.invalidateQueries.mockClear();
    state.api.customers.mockReset();
    state.api.customers.mockResolvedValue({
        data: [],
        links: { first: null, last: null, prev: null, next: null },
        meta: { current_page: 1, last_page: 1, per_page: 20, total: 0 },
    });
    state.api.archiveCustomer.mockReset();
    state.api.archiveCustomer.mockResolvedValue(undefined);
    state.api.restoreCustomer.mockReset();
    state.api.restoreCustomer.mockResolvedValue({ customer: customerFixture({ is_archived: false }) });
    state.api.createCustomer.mockReset();
    state.api.updateCustomer.mockReset();
});

describe('CustomerManagementPage filters', () => {
    it('passes trimmed search, type, and owner-only include_archived into query key, reset key, and queryFn', async () => {
        const html = renderPage({ 0: '  Toko  ', 1: 'Reseller', 2: true });

        expect(html).toContain('Cari');
        expect(html).toContain('placeholder="Nama, telepon, email"');
        expect(html).toContain('>Tipe</label>');
        expect(html).toContain('>Semua</option>');
        expect(html).toContain('>Reguler</option>');
        expect(html).toContain('>Reseller</option>');
        expect(html).toContain('Tampilkan arsip');

        expect(state.crud!.queryKey[0]).toBe('customers');
        expect(state.crud!.queryKey).toHaveLength(2);
        expect(state.crud!.pageResetKey).toBe(state.crud!.queryKey[1]);

        await state.crud!.queryFn({ page: 2, sort: 'name', direction: 'asc' });
        expect(state.api.customers).toHaveBeenCalledWith({
            search: 'Toko',
            type: 'Reseller',
            include_archived: 1,
            page: 2,
            sort: 'name',
            direction: 'asc',
        });

        state.api.customers.mockClear();
        state.auth.user = { id: 'u2', role: 'manager', branch: { id: 'b1' } };
        const managerHtml = renderPage({ 0: '  Toko  ', 1: 'Reguler', 2: true });

        expect(managerHtml).not.toContain('Tampilkan arsip');
        await state.crud!.queryFn({ page: 1 });
        const params = state.api.customers.mock.calls[0]?.[0] as Record<string, unknown>;

        expect(params).toMatchObject({ search: 'Toko', type: 'Reguler', page: 1 });
        expect(params).not.toHaveProperty('include_archived');
    });

    it('omits empty filters and hides include_archived when unchecked', async () => {
        const html = renderPage({ 0: '   ', 1: '', 2: false });

        expect(html).toContain('Tampilkan arsip');
        await state.crud!.queryFn({ page: 1 });
        const params = state.api.customers.mock.calls[0]?.[0] as Record<string, unknown>;

        expect(params).toEqual({ page: 1, sort: undefined, direction: undefined });
        expect(params).not.toHaveProperty('search');
        expect(params).not.toHaveProperty('type');
        expect(params).not.toHaveProperty('include_archived');
    });
});

describe('CustomerManagementPage columns and Detail action', () => {
    it('keeps existing columns and shows an archived badge only on archived rows', () => {
        renderPage();
        const columns = state.crud!.columns;

        expect(columns.map((column) => column.header)).toEqual([
            'Nama',
            'Institusi',
            'Tipe',
            'Telepon',
        ]);

        const nameColumn = columns.find((column) => column.header === 'Nama')!;
        const activeHtml = renderToStaticMarkup(<>{nameColumn.cell(customerFixture())}</>);
        const archivedHtml = renderToStaticMarkup(
            <>{nameColumn.cell(customerFixture({ is_archived: true }))}</>
        );

        expect(activeHtml).toContain('Toko Sinar');
        expect(activeHtml).not.toContain('Diarsipkan');
        expect(archivedHtml).toContain('Toko Sinar');
        expect(archivedHtml).toContain('Diarsipkan');
    });

    it('shows Detail for every role and opens the detail modal with the selected customer', () => {
        for (const role of ['owner', 'manager', 'cashier', 'designer']) {
            state.auth.user = { id: 'u1', role, branch: { id: 'b1' } };
            renderPage();
            renderRowActions(customerFixture());

            const detail = actionByLabel('Detail Toko Sinar');
            expect(detail).toBeDefined();
            expect(detail?.label).toBe('Detail');
            detail?.onSelect?.();
            expect(state.react.writes.get(DETAIL_CUSTOMER_INDEX)).toEqual(customerFixture());
        }

        const overrides = writesAsOverrides();
        renderPage(overrides);
        expect(state.detailModal).toMatchObject({
            customer: customerFixture(),
            open: true,
        });

        state.detailModal?.onClose();
        expect(state.react.writes.get(DETAIL_CUSTOMER_INDEX)).toBeNull();
    });

    it('hides Edit on archived rows via canEditRow', () => {
        renderPage();
        const canEditRow = state.crud!.canEditRow!;

        expect(canEditRow(customerFixture())).toBe(true);
        expect(canEditRow(customerFixture({ is_archived: true }))).toBe(false);

        state.auth.user = { id: 'u2', role: 'manager', branch: { id: 'b1' } };
        renderPage();
        expect(state.crud!.canEditRow!(customerFixture())).toBe(true);
        expect(state.crud!.canEditRow!(customerFixture({ is_archived: true }))).toBe(false);

        state.auth.user = { id: 'u3', role: 'cashier', branch: { id: 'b1' } };
        renderPage();
        expect(state.crud!.canEditRow!(customerFixture())).toBe(false);
    });
});

describe('CustomerManagementPage archive and restore', () => {
    it('shows archive and restore controls only to owner and on the matching row state', () => {
        renderPage();
        const active = customerFixture();
        const archived = customerFixture({ id: 'c2', name: 'Toko Lama', is_archived: true });

        renderRowActions(active);
        expect(actionByLabel('Detail Toko Sinar')).toBeDefined();
        expect(actionByLabel('Arsipkan Toko Sinar')).toBeDefined();
        expect(actionByLabel('Arsipkan Toko Sinar')?.destructive).toBe(true);
        expect(actionByLabel('Arsipkan Toko Sinar')?.icon).toBeDefined();
        expect(actionByLabel('Pulihkan Toko Sinar')).toBeUndefined();

        renderRowActions(archived);
        expect(actionByLabel('Detail Toko Lama')).toBeDefined();
        expect(actionByLabel('Pulihkan Toko Lama')).toBeDefined();
        expect(actionByLabel('Arsipkan Toko Lama')).toBeUndefined();

        for (const role of ['manager', 'cashier', 'designer']) {
            state.auth.user = { id: 'u2', role, branch: { id: 'b1' } };
            renderPage();

            renderRowActions(active);
            expect(actionByLabel('Arsipkan Toko Sinar')).toBeUndefined();
            expect(actionByLabel('Pulihkan Toko Sinar')).toBeUndefined();

            renderRowActions(archived);
            expect(actionByLabel('Arsipkan Toko Lama')).toBeUndefined();
            expect(actionByLabel('Pulihkan Toko Lama')).toBeUndefined();
        }
    });

    it('opens an archive confirmation and archives on confirm, invalidating customers and showing a toast', async () => {
        renderPage();
        const active = customerFixture();

        renderRowActions(active);
        actionByLabel('Arsipkan Toko Sinar')?.onSelect?.();
        expect(state.react.writes.get(ARCHIVE_TARGET_INDEX)).toEqual(active);

        renderPage(writesAsOverrides());
        const confirm = state.confirmProps.at(-1)!;

        expect(confirm.open).toBe(true);
        expect(confirm.title).toBe('Arsipkan Toko Sinar?');
        expect(confirm.description).toContain('piutang');
        expect(confirm.confirmLabel).toBe('Arsipkan');
        expect(state.mutations[0]).toBeDefined();

        confirm.onConfirm();
        await Promise.resolve();
        await Promise.resolve();

        expect(state.mutates[0]).toHaveBeenCalledWith('c1');
        expect(state.api.archiveCustomer).toHaveBeenCalledWith('c1');
        expect(state.invalidateQueries).toHaveBeenCalledWith({ queryKey: ['customers'] });
        expect(state.react.writes.get(NOTICE_INDEX)).toEqual({
            message: 'Pelanggan berhasil diarsipkan.',
            tone: 'success',
        });
        expect(state.react.writes.get(ARCHIVE_TARGET_INDEX)).toBeNull();
    });

    it('shows the API error message when archiving fails with 422', async () => {
        state.api.archiveCustomer.mockRejectedValue(
            new ApiError(422, { message: 'Pelanggan masih memiliki piutang belum lunas.' })
        );
        renderPage({ 5: customerFixture() });
        const confirm = state.confirmProps.at(-1)!;

        confirm.onConfirm();
        await Promise.resolve();
        await Promise.resolve();

        expect(state.invalidateQueries).not.toHaveBeenCalled();
        expect(state.react.writes.get(NOTICE_INDEX)).toEqual({
            message: 'Pelanggan masih memiliki piutang belum lunas.',
            tone: 'error',
        });

        const overrides = writesAsOverrides();
        const html = renderPage(overrides);
        expect(html).toContain('Pelanggan masih memiliki piutang belum lunas.');
    });

    it('restores an archived customer directly, invalidating customers and showing a toast', async () => {
        renderPage();
        const archived = customerFixture({
            id: 'c2',
            name: 'Toko Lama',
            is_archived: true,
        });

        renderRowActions(archived);
        actionByLabel('Pulihkan Toko Lama')?.onSelect?.();
        await Promise.resolve();
        await Promise.resolve();

        expect(state.mutates[1]).toHaveBeenCalledWith('c2');
        expect(state.api.restoreCustomer).toHaveBeenCalledWith('c2');
        expect(state.invalidateQueries).toHaveBeenCalledWith({ queryKey: ['customers'] });
        expect(state.react.writes.get(NOTICE_INDEX)).toEqual({
            message: 'Pelanggan berhasil dipulihkan.',
            tone: 'success',
        });
    });

    it('disables and marks archive/restore controls as loading while pending', () => {
        state.pending.archive = true;
        renderPage({ 5: customerFixture() });

        renderRowActions(customerFixture());
        expect(actionByLabel('Arsipkan Toko Sinar')).toMatchObject({
            disabled: true,
            loading: true,
        });
        expect(state.confirmProps.at(-1)?.loading).toBe(true);

        state.pending = { archive: false, restore: true };
        renderPage();

        renderRowActions(
            customerFixture({ id: 'c2', name: 'Toko Lama', is_archived: true })
        );
        expect(actionByLabel('Pulihkan Toko Lama')).toMatchObject({
            disabled: true,
            loading: true,
        });
    });
});
