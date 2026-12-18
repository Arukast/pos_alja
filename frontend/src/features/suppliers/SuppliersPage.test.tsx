import type { ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import type { Supplier } from '../../api/types';
import type { RowAction } from '../../components/ui/RowActions';

type CrudPageProps = {
    eyebrow: string;
    title: string;
    pageResetKey?: unknown;
    queryKey: readonly unknown[];
    queryFn: (params: {
        page: number;
        sort?: string;
        direction?: 'asc' | 'desc';
    }) => Promise<unknown>;
    toolbar?: ReactNode;
    columns: Array<{ header: string; cell: (row: Supplier) => ReactNode }>;
    fields: Array<{
        key: string;
        label: string;
        type?: string;
        required?: boolean;
        min?: string | number;
        max?: string | number;
        defaultValue?: unknown;
    }>;
    rowActions?: (row: Supplier) => RowAction[];
    create?: (values: Record<string, unknown>) => Promise<unknown>;
    update?: (id: string, values: Record<string, unknown>) => Promise<unknown>;
    remove?: (id: string) => Promise<unknown>;
    notice?: { message: string; tone: 'success' | 'error' } | null;
    onNoticeChange?: (notice: { message: string; tone: 'success' | 'error' } | null) => void;
};

type MutationConfig = {
    mutationFn: (id: string) => Promise<unknown>;
    onSuccess: (response: { supplier: Supplier }) => void;
    onError: (error: unknown) => void;
};

type ToggleProps = {
    active: boolean;
    pending: boolean;
    confirmTitle: string;
    confirmDescription: string;
    ariaLabel: string;
    onClick: () => void;
    hideTrigger?: boolean;
    confirmOpen?: boolean;
    onConfirmOpenChange?: (open: boolean) => void;
};

const hookState = vi.hoisted(() => ({
    call: 0,
    overrides: {} as Record<number, unknown>,
    writes: [] as Array<[number, unknown]>,
    capture: false,
}));

const state = vi.hoisted(() => ({
    authUser: { id: 'u1', role: 'owner', branch: null } as {
        id: string;
        role: string;
        branch: { id: string } | null;
    },
    crud: null as CrudPageProps | null,
    mutations: [] as MutationConfig[],
    mutates: [] as Array<ReturnType<typeof vi.fn>>,
    invalidateQueries: vi.fn(),
    toggleProps: [] as ToggleProps[],
    api: {
        suppliers: vi.fn(),
        createSupplier: vi.fn(),
        updateSupplier: vi.fn(),
        toggleSupplierStatus: vi.fn(),
        deleteSupplier: vi.fn(),
    },
}));

vi.mock('react', async (importOriginal) => {
    const actual = await importOriginal<typeof import('react')>();

    return {
        ...actual,
        useState: (initial: unknown) => {
            const index = hookState.call++;
            const resolved =
                typeof initial === 'function'
                    ? (initial as () => unknown)()
                    : initial;
            const value = index in hookState.overrides ? hookState.overrides[index] : resolved;

            return [
                value,
                (next: unknown) => {
                    const updated =
                        typeof next === 'function'
                            ? (next as (current: unknown) => unknown)(value)
                            : next;

                    if (hookState.capture) {
                        hookState.writes.push([index, updated]);
                    }
                },
            ];
        },
    };
});

vi.mock('../../auth/useAuth', () => ({
    useAuth: () => ({ user: state.authUser }),
}));

vi.mock('../../api/queries', () => ({
    api: state.api,
}));

vi.mock('../../hooks/useDebouncedValue', () => ({
    useDebouncedValue: (value: string) => value,
}));

vi.mock('@tanstack/react-query', () => ({
    useQueryClient: () => ({ invalidateQueries: state.invalidateQueries }),
    useMutation: (config: MutationConfig) => {
        const mutate = vi.fn();

        state.mutations.push(config);
        state.mutates.push(mutate);

        return { isPending: false, mutate, variables: undefined };
    },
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

vi.mock('../../components/admin/ActiveToggleButton', async () => {
    const { Power, PowerOff } = await import('lucide-react');

    return {
    activeToggleRowAction: ({
        active,
        pending,
        ariaLabel,
        onSelect,
    }: {
        active: boolean;
        pending?: boolean;
        ariaLabel: string;
        onSelect: () => void;
    }): RowAction => ({
        key: active ? 'nonaktifkan' : 'aktifkan',
        label: active ? 'Nonaktifkan' : 'Aktifkan',
        ariaLabel,
        icon: active ? PowerOff : Power,
        destructive: active || undefined,
        loading: pending,
        onSelect,
    }),
    ActiveToggleButton: (props: ToggleProps) => {
        state.toggleProps.push(props);

        return (
            <button type="button" aria-label={props.ariaLabel} onClick={props.onClick}>
                {props.active ? 'Nonaktifkan' : 'Aktifkan'}
            </button>
        );
    },
    };
});

import { SuppliersPage, supplierFilterParams } from './SuppliersPage';

const supplier = (overrides: Partial<Supplier> = {}): Supplier => ({
    id: 's1',
    name: 'CV Sinar Abadi',
    code: 'SUP-1',
    phone: '0812000001',
    email: 'sinar@example.test',
    address: 'Jl. Mawar 1',
    payment_terms_days: 14,
    notes: null,
    is_active: true,
    outstanding_payable: '125000.00',
    purchase_count: 3,
    created_at: '2026-12-15T00:00:00Z',
    updated_at: '2026-12-15T00:00:00Z',
    ...overrides,
});

const page = <T,>(data: T[]) => ({
    data,
    links: { first: null, last: null, prev: null, next: null },
    meta: { current_page: 1, last_page: 1, per_page: 20, total: data.length },
});

function renderPage(overrides: Record<number, unknown> = {}): string {
    hookState.overrides = overrides;
    hookState.call = 0;
    hookState.writes = [];
    hookState.capture = false;
    state.crud = null;

    return renderToStaticMarkup(<SuppliersPage />);
}

beforeEach(() => {
    state.authUser = { id: 'u1', role: 'owner', branch: null };
    state.crud = null;
    state.mutations.length = 0;
    state.mutates.length = 0;
    state.toggleProps.length = 0;
    state.invalidateQueries.mockClear();
    state.api.suppliers.mockReset();
    state.api.suppliers.mockResolvedValue(page([]));
    state.api.createSupplier.mockReset();
    state.api.createSupplier.mockResolvedValue({ supplier: supplier() });
    state.api.updateSupplier.mockReset();
    state.api.updateSupplier.mockResolvedValue({ supplier: supplier() });
    state.api.toggleSupplierStatus.mockReset();
    state.api.toggleSupplierStatus.mockResolvedValue({
        supplier: supplier({ is_active: false }),
    });
    state.api.deleteSupplier.mockReset();
    state.api.deleteSupplier.mockResolvedValue(undefined);
});

describe('SuppliersPage', () => {
    it('renders supplier columns with formatted payable, purchase count, and terms', () => {
        renderPage();
        const props = state.crud!;
        const headers = props.columns.map((column) => column.header);

        expect(headers).toEqual(
            expect.arrayContaining([
                'Nama',
                'Kode',
                'Telepon',
                'Email',
                'Jatuh Tempo',
                'Hutang',
                'Pembelian',
                'Status',
            ])
        );

        const row = supplier({
            payment_terms_days: 14,
            outstanding_payable: '125000.00',
            purchase_count: 3,
            is_active: false,
        });

        const hutang = renderToStaticMarkup(
            <>{props.columns.find((column) => column.header === 'Hutang')!.cell(row)}</>
        );
        expect(hutang).toContain('Rp 125.000');

        const pembelian = renderToStaticMarkup(
            <>{props.columns.find((column) => column.header === 'Pembelian')!.cell(row)}</>
        );
        expect(pembelian).toContain('3');

        const tempo = renderToStaticMarkup(
            <>{props.columns.find((column) => column.header === 'Jatuh Tempo')!.cell(row)}</>
        );
        expect(tempo).toContain('14 hari');

        const status = renderToStaticMarkup(
            <>{props.columns.find((column) => column.header === 'Status')!.cell(row)}</>
        );
        expect(status).toContain('Nonaktif');
    });

    it('emits search and status filters in the supplier query', async () => {
        const html = renderPage({ 0: '  kain  ', 1: '1' });
        const props = state.crud!;

        expect(html).toContain('Cari');
        expect(html).toContain('items-end');
        expect(html).not.toContain('sm:pb-1');
        expect(html).toContain('>Status</label>');
        expect(html).toContain('>Semua</option>');
        expect(html).toContain('>Aktif</option>');
        expect(html).toContain('>Nonaktif</option>');
        expect(props.queryKey[0]).toBe('suppliers');
        expect(props.queryKey).toHaveLength(2);

        await props.queryFn({ page: 2, sort: 'name', direction: 'asc' });
        expect(state.api.suppliers).toHaveBeenCalledWith(
            expect.objectContaining({
                page: 2,
                sort: 'name',
                direction: 'asc',
                search: 'kain',
                is_active: 1,
            })
        );

        state.api.suppliers.mockClear();
        renderPage({ 1: '0' });
        await state.crud!.queryFn({ page: 1 });
        expect(state.api.suppliers).toHaveBeenCalledWith(
            expect.objectContaining({ page: 1, is_active: 0 })
        );
        expect(supplierFilterParams({ search: '', status: '0' })).toEqual({ is_active: 0 });
        expect(supplierFilterParams({ search: '  abc ', status: '' })).toEqual({ search: 'abc' });
    });

    it('submits supplier create and update payloads, fields, and invalidations', async () => {
        renderPage();
        const props = state.crud!;

        expect(props.eyebrow).toBe('Administrasi');
        expect(props.title).toBe('Pemasok');

        const fields = props.fields;
        expect(fields.find((field) => field.key === 'name')?.required).toBe(true);
        expect(fields.find((field) => field.key === 'payment_terms_days')).toMatchObject({
            type: 'number',
            min: 0,
            max: 65535,
            defaultValue: 0,
        });

        const values = {
            name: ' PT Kertas ',
            code: ' SUP-1 ',
            phone: '',
            email: 'kertas@example.test',
            payment_terms_days: '14',
            address: '',
            notes: ' Catatan ',
        };
        const expectedPayload = {
            name: 'PT Kertas',
            code: 'SUP-1',
            phone: null,
            email: 'kertas@example.test',
            payment_terms_days: 14,
            address: null,
            notes: 'Catatan',
        };

        await props.create!(values);
        expect(state.api.createSupplier).toHaveBeenCalledWith(expectedPayload);
        expect(state.invalidateQueries).toHaveBeenCalledWith({ queryKey: ['suppliers'] });

        state.invalidateQueries.mockClear();
        await props.update!('s1', values);
        expect(state.api.updateSupplier).toHaveBeenCalledWith('s1', expectedPayload);
        expect(state.invalidateQueries).toHaveBeenCalledWith({ queryKey: ['suppliers'] });
    });

    it('toggles supplier status with confirm copy and invalidates suppliers', async () => {
        renderPage();
        const props = state.crud!;
        const row = supplier({ id: 's1', name: 'CV Sinar', is_active: true });

        const actions = props.rowActions!(row);
        expect(actions).toHaveLength(1);
        expect(actions[0]).toMatchObject({
            label: 'Nonaktifkan',
            ariaLabel: 'Nonaktifkan CV Sinar',
            destructive: true,
        });
        expect(actions[0].icon).toBeDefined();

        // Selecting the descriptor opens the shared confirm (no mutation yet).
        hookState.writes = [];
        hookState.capture = true;
        actions[0].onSelect!();
        hookState.capture = false;
        expect(state.mutates[0]).not.toHaveBeenCalled();
        expect(hookState.writes).toContainEqual([3, row]);

        // With the confirm target set, the shared dialog carries the exact copy.
        renderPage({ 3: row });
        const toggle = state.toggleProps.at(-1)!;
        expect(toggle.hideTrigger).toBe(true);
        expect(toggle.confirmOpen).toBe(true);
        expect(toggle.active).toBe(true);
        expect(toggle.confirmTitle).toBe('Nonaktifkan CV Sinar?');
        expect(toggle.confirmDescription).toContain('pembelian baru');

        toggle.onConfirmOpenChange!(false);
        toggle.onClick();
        expect(state.mutates.at(-1)).toHaveBeenCalledWith('s1');

        // Inactive suppliers activate immediately from the descriptor.
        const inactive = supplier({ id: 's2', name: 'CV Baru', is_active: false });
        const inactiveActions = state.crud!.rowActions!(inactive);
        expect(inactiveActions[0]).toMatchObject({ label: 'Aktifkan', ariaLabel: 'Aktifkan CV Baru' });
        expect(inactiveActions[0].destructive).toBeUndefined();
        inactiveActions[0].onSelect!();
        expect(state.mutates.at(-1)).toHaveBeenCalledWith('s2');

        await state.mutations[0].mutationFn('s1');
        expect(state.api.toggleSupplierStatus).toHaveBeenCalledWith('s1');

        state.invalidateQueries.mockClear();
        hookState.writes = [];
        hookState.capture = true;
        state.mutations[0].onSuccess({
            supplier: supplier({ id: 's1', name: 'CV Sinar', is_active: false }),
        });
        hookState.capture = false;

        expect(state.invalidateQueries).toHaveBeenCalledWith({ queryKey: ['suppliers'] });
        expect(hookState.writes).toContainEqual([
            2,
            { message: 'Pemasok CV Sinar dinonaktifkan.', tone: 'success' },
        ]);
    });

    it('shows mutation errors through the notice', () => {
        renderPage();

        hookState.writes = [];
        hookState.capture = true;
        state.mutations[0].onError(new Error('Kode pemasok sudah digunakan.'));
        hookState.capture = false;

        expect(hookState.writes).toContainEqual([
            2,
            { message: 'Kode pemasok sudah digunakan.', tone: 'error' },
        ]);

        const html = renderPage({
            2: { message: 'Kode pemasok sudah digunakan.', tone: 'error' },
        });
        expect(html).toContain('Kode pemasok sudah digunakan.');
    });

    it('exposes delete only to owner', async () => {
        state.authUser = { id: 'u1', role: 'owner', branch: null };
        renderPage();
        expect(state.crud!.remove).toBeTypeOf('function');

        await state.crud!.remove!('s1');
        expect(state.api.deleteSupplier).toHaveBeenCalledWith('s1');
        expect(state.invalidateQueries).toHaveBeenCalledWith({ queryKey: ['suppliers'] });

        state.authUser = { id: 'u2', role: 'manager', branch: { id: 'b1' } };
        renderPage();
        expect(state.crud!.remove).toBeUndefined();
    });
});
