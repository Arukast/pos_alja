import type { ReactElement, ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import type { Branch, Category, StockOpname, StockOpnameItem } from '../../api/types';
import type { RowAction } from '../../components/ui/RowActions';
import { ApiError } from '../../lib/errors';
import { formatMoney } from '../../lib/money';

type ResourceTableProps = {
    title: string;
    queryKey: readonly unknown[];
    queryFn: (params: {
        page: number;
        sort?: string;
        direction?: 'asc' | 'desc';
    }) => Promise<unknown>;
    columns: Array<{
        header: string;
        sortKey?: string;
        cell: (row: StockOpname) => ReactNode;
    }>;
    actions?: (row: StockOpname) => RowAction[];
    cardActions?: ReactNode;
    emptyMessage?: string;
};

type CapturedButtonProps = {
    children?: ReactNode;
    onClick?: () => void;
    disabled?: boolean;
    loading?: boolean;
    'aria-label'?: string;
};

type CapturedField = {
    label?: string;
    value?: unknown;
    onChange?: (event: { target: { value: string } }) => void;
    children?: ReactNode;
    disabled?: boolean;
    readOnly?: boolean;
    error?: string;
    type?: string;
    min?: string | number;
    max?: string | number;
    step?: string | number;
    'aria-label'?: string;
    maxLength?: number;
    required?: boolean;
    [key: string]: unknown;
};

type QueryConfig = {
    queryKey: unknown[];
    queryFn?: () => Promise<unknown>;
    enabled?: boolean;
};

type MutationConfig = {
    mutationFn: (variables?: unknown) => Promise<unknown>;
    onSuccess?: (response?: unknown) => void;
    onError?: (error: unknown) => void;
};

interface DetailDraftState {
    physical: Record<string, string>;
    itemNotes: Record<string, string>;
    notes: string;
    finalizeOpen: boolean;
    cancelOpen: boolean;
    errors: Record<string, string>;
    notice: string | null;
    finalizeError: string | null;
    cancelError: string | null;
}

const hookState = vi.hoisted(() => ({
    call: 0,
    overrides: {} as Record<number, unknown>,
    writes: [] as Array<[number, unknown]>,
    capture: false,
}));

const state = vi.hoisted(() => ({
    auth: {
        id: 'u1',
        name: 'Pengguna',
        role: 'manager',
        branch: { id: 'b1', name: 'Cabang Satu', code: 'CBG-1' } as {
            id: string;
            name: string;
            code: string | null;
        } | null,
    },
    params: { id: 'op1' } as { id?: string },
    navigate: vi.fn(),
    table: null as ResourceTableProps | null,
    branchesCalls: [] as boolean[],
    buttons: [] as CapturedButtonProps[],
    fields: [] as CapturedField[],
    queries: [] as QueryConfig[],
    mutations: [] as MutationConfig[],
    mutateCalls: [] as unknown[],
    invalidateQueries: vi.fn(),
    setQueryData: vi.fn(),
    branches: [] as Branch[],
    categories: [] as Category[],
    opname: null as StockOpname | null,
    detailLoading: false,
    detailError: false,
    api: {
        stockOpnames: vi.fn(),
        stockOpname: vi.fn(),
        createStockOpname: vi.fn(),
        updateStockOpname: vi.fn(),
        finalizeStockOpname: vi.fn(),
        cancelStockOpname: vi.fn(),
        categories: vi.fn(),
    },
}));

vi.mock('react', async (importOriginal) => {
    const actual = await importOriginal<typeof import('react')>();

    return {
        ...actual,
        useState: (initial: unknown) => {
            const index = hookState.call++;
            const resolved =
                typeof initial === 'function' ? (initial as () => unknown)() : initial;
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

vi.mock('react-router', () => ({
    Link: ({
        to,
        children,
        className,
    }: {
        to: string;
        children?: ReactNode;
        className?: string;
    }) => (
        <a href={to} className={className}>
            {children}
        </a>
    ),
    useNavigate: () => state.navigate,
    useParams: () => state.params,
}));

vi.mock('../../auth/useAuth', () => ({
    useAuth: () => ({ user: state.auth }),
}));

vi.mock('../../hooks/useBranches', () => ({
    useBranches: (enabled = true) => {
        state.branchesCalls.push(enabled);

        return { data: { data: state.branches }, isLoading: false, isError: false };
    },
}));

vi.mock('../../api/queries', () => ({
    api: state.api,
    fetchAllCategories: async () =>
        (await state.api.categories({ page: 1, per_page: 100 })).data,
}));

vi.mock('@tanstack/react-query', async (importOriginal) => {
    const actual = await importOriginal<typeof import('@tanstack/react-query')>();

    return {
        ...actual,
        useQueryClient: () => ({
            invalidateQueries: state.invalidateQueries,
            setQueryData: state.setQueryData,
        }),
        useQuery: (config: QueryConfig) => {
            state.queries.push(config);

            if (config.queryKey[0] === 'categories') {
                return {
                    data: state.categories,
                    isLoading: false,
                    isError: false,
                    refetch: vi.fn(),
                };
            }

            if (config.queryKey[0] === 'stock-opname') {
                return {
                    data: state.opname ? { opname: state.opname } : undefined,
                    isLoading: state.detailLoading,
                    isError: state.detailError,
                    refetch: vi.fn(),
                };
            }

            return { data: undefined, isLoading: false, isError: false, refetch: vi.fn() };
        },
        useMutation: (config: MutationConfig) => {
            state.mutations.push(config);

            return {
                mutate: (variables?: unknown) => {
                    state.mutateCalls.push(variables);
                    void Promise.resolve(config.mutationFn(variables)).catch(() => {});
                },
                isPending: false,
                isError: false,
                error: null,
                variables: undefined,
            };
        },
    };
});

vi.mock('../../components/ResourceTable', () => ({
    ResourceTable: (props: ResourceTableProps) => {
        state.table = props;

        return <div>{props.cardActions}</div>;
    },
}));

vi.mock('../../components/ui/Button', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../../components/ui/Button')>();

    return {
        ...actual,
        Button: (props: CapturedButtonProps) => {
            state.buttons.push(props);

            return (
                <button
                    type="button"
                    aria-label={props['aria-label']}
                    disabled={Boolean(props.disabled || props.loading)}
                    onClick={props.onClick}
                >
                    {props.children}
                </button>
            );
        },
    };
});

vi.mock('../../components/ui/Input', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../../components/ui/Input')>();

    return {
        ...actual,
        Input: (props: CapturedField) => {
            state.fields.push({ ...props });

            return (actual.Input as unknown as (inputProps: CapturedField) => ReactNode)(props);
        },
    };
});

vi.mock('../../components/ui/Select', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../../components/ui/Select')>();

    return {
        ...actual,
        Select: (props: CapturedField) => {
            state.fields.push({ ...props });

            return (actual.Select as unknown as (selectProps: CapturedField) => ReactNode)(props);
        },
    };
});

vi.mock('../../components/ui/Textarea', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../../components/ui/Textarea')>();

    return {
        ...actual,
        Textarea: (props: CapturedField) => {
            state.fields.push({ ...props });

            return (
                actual.Textarea as unknown as (textareaProps: CapturedField) => ReactNode
            )(props);
        },
    };
});

import { CreateStockOpnameModal } from './CreateStockOpnameModal';
import { StockOpnameDetailPage } from './StockOpnameDetailPage';
import {
    StockOpnamesPage,
    stockOpnameFilterParams,
    type StockOpnameFilterState,
} from './StockOpnamesPage';

const branch = (overrides: Partial<Branch> = {}): Branch => ({
    id: 'b1',
    name: 'Cabang Satu',
    code: 'CBG-1',
    address: null,
    phone: null,
    is_active: true,
    reseller_discount_percent: '0.00',
    min_dp_percent: '70.00',
    priority_high_fee_type: 'percent',
    priority_high_fee_value: '0.00',
    priority_urgent_fee_type: 'percent',
    priority_urgent_fee_value: '0.00',
    settings: null,
    ...overrides,
});

const category = (overrides: Partial<Category> = {}): Category => ({
    id: 'c1',
    name: 'Large Format',
    description: null,
    is_active: true,
    ...overrides,
});

const opnameItem = (overrides: Partial<StockOpnameItem> = {}): StockOpnameItem => ({
    id: 'i1',
    material: { id: 'm1', name: 'Flexi', unit: 'm2' },
    system_quantity: '10.00',
    physical_quantity: null,
    variance_quantity: '0.00',
    unit_cost: '1500.00',
    variance_value: '0.00',
    notes: null,
    ...overrides,
});

const opname = (overrides: Partial<StockOpname> = {}): StockOpname => ({
    id: 'op1',
    opname_number: 'OPN-20261215-0001',
    branch: { id: 'b1', name: 'Cabang Satu' },
    status: 'draft',
    created_by: { id: 'u1', name: 'Manajer Satu' },
    finalized_by: null,
    finalized_at: null,
    notes: 'Hitung akhir bulan',
    total_variance_value: '0.00',
    items_count: 1,
    items: [opnameItem()],
    ...overrides,
});

function overridesFromWrites(
    base: Record<number, unknown>,
    writes: Array<[number, unknown]>
): Record<number, unknown> {
    const next = { ...base };

    for (const [index, value] of writes) {
        next[index] = value;
    }

    return next;
}

function renderElement(
    element: ReactElement,
    overrides: Record<number, unknown> = {}
): string {
    hookState.call = 0;
    hookState.overrides = overrides;
    hookState.writes = [];
    hookState.capture = false;
    state.buttons = [];
    state.fields = [];
    state.queries = [];
    state.mutations = [];
    state.mutateCalls = [];
    state.branchesCalls = [];
    state.table = null;

    return renderToStaticMarkup(element);
}

function captureWrites(action: () => void): Array<[number, unknown]> {
    hookState.writes = [];
    hookState.capture = true;
    action();
    hookState.capture = false;

    return hookState.writes;
}

function nodeText(node: ReactNode): string {
    if (typeof node === 'string' || typeof node === 'number') {
        return String(node);
    }

    if (Array.isArray(node)) {
        return node.map(nodeText).join('');
    }

    if (node && typeof node === 'object' && 'props' in node) {
        return nodeText((node as { props: { children?: ReactNode } }).props.children);
    }

    return '';
}

function buttonLabels(): string[] {
    return state.buttons.map((item) => nodeText(item.children));
}

function findButton(label: string): CapturedButtonProps {
    const button = state.buttons.find((item) => nodeText(item.children) === label);

    expect(button).toBeDefined();

    return button!;
}

function clickButton(label: string): void {
    findButton(label).onClick?.();
}

function findField(label: string): CapturedField {
    const field = state.fields.find((item) => item.label === label);

    expect(field).toBeDefined();

    return field!;
}

function findFieldByAria(label: string): CapturedField {
    const field = state.fields.find((item) => item['aria-label'] === label);

    expect(field).toBeDefined();

    return field!;
}

function renderColumnCell(header: string, row: StockOpname): string {
    const column = state.table!.columns.find((item) => item.header === header);
    expect(column).toBeDefined();

    return renderToStaticMarkup(<>{column!.cell(row)}</>);
}

function draftState(
    current: StockOpname,
    patch: Partial<DetailDraftState> = {}
): DetailDraftState {
    const items = current.items ?? [];

    return {
        physical: Object.fromEntries(
            items.map((item) => [item.id, item.physical_quantity ?? ''])
        ),
        itemNotes: Object.fromEntries(items.map((item) => [item.id, item.notes ?? ''])),
        notes: current.notes ?? '',
        finalizeOpen: false,
        cancelOpen: false,
        errors: {},
        notice: null,
        finalizeError: null,
        cancelError: null,
        ...patch,
    };
}

const filterDefaults: StockOpnameFilterState = { status: '', branch: 'all' };

function renderListPage(
    role: 'owner' | 'manager',
    userBranch: { id: string; name: string; code: string | null } | null,
    filters: Partial<StockOpnameFilterState> = {},
    overrides: Record<number, unknown> = {}
): string {
    state.auth = { id: 'u1', name: 'Pengguna', role, branch: userBranch };

    return renderElement(<StockOpnamesPage />, {
        0: { ...filterDefaults, ...filters },
        ...overrides,
    });
}

function renderDetail(
    overrides: Record<number, unknown> = {},
    current: StockOpname | null = state.opname
): string {
    state.opname = current;

    return renderElement(<StockOpnameDetailPage />, overrides);
}

beforeEach(() => {
    state.auth = {
        id: 'u1',
        name: 'Pengguna',
        role: 'manager',
        branch: { id: 'b1', name: 'Cabang Satu', code: 'CBG-1' },
    };
    state.params = { id: 'op1' };
    state.navigate.mockReset();
    state.invalidateQueries.mockReset();
    state.setQueryData.mockReset();
    state.branches = [
        branch(),
        branch({ id: 'b2', name: 'Cabang Dua', code: 'CBG-2' }),
        branch({ id: 'b3', name: 'Cabang Tiga', code: 'CBG-3', is_active: false }),
    ];
    state.categories = [
        category(),
        category({ id: 'c2', name: 'Small Format' }),
    ];
    state.opname = opname();
    state.detailLoading = false;
    state.detailError = false;

    state.api.stockOpnames.mockReset();
    state.api.stockOpnames.mockResolvedValue({
        data: [],
        links: { first: null, last: null, prev: null, next: null },
        meta: { current_page: 1, last_page: 1, per_page: 20, total: 0 },
    });
    state.api.stockOpname.mockReset();
    state.api.stockOpname.mockResolvedValue({ opname: opname() });
    state.api.createStockOpname.mockReset();
    state.api.createStockOpname.mockResolvedValue({ opname: opname() });
    state.api.updateStockOpname.mockReset();
    state.api.updateStockOpname.mockResolvedValue({ opname: opname() });
    state.api.finalizeStockOpname.mockReset();
    state.api.finalizeStockOpname.mockResolvedValue({
        opname: opname({
            status: 'finalized',
            finalized_by: { id: 'u1', name: 'Manajer Satu' },
            finalized_at: '2026-12-15T10:00:00+00:00',
            total_variance_value: '2500.00',
            items: [
                opnameItem({
                    physical_quantity: '12.00',
                    variance_quantity: '2.00',
                    variance_value: '3000.00',
                }),
            ],
        }),
    });
    state.api.cancelStockOpname.mockReset();
    state.api.cancelStockOpname.mockResolvedValue({
        opname: opname({ status: 'cancelled' }),
    });
    state.api.categories.mockReset();
    state.api.categories.mockResolvedValue({
        data: state.categories,
        links: { first: null, last: null, prev: null, next: null },
        meta: {
            current_page: 1,
            last_page: 1,
            per_page: 100,
            total: state.categories.length,
        },
    });
});

describe('StockOpnamesPage', () => {
    it('renders list columns, Indonesian status labels, and manager filters without branch filter', () => {
        const html = renderListPage('manager', {
            id: 'b1',
            name: 'Cabang Satu',
            code: 'CBG-1',
        });
        const table = state.table!;
        const headers = table.columns.map((column) => column.header);

        expect(table.title).toBe('Stok Opname');
        expect(table.queryKey[0]).toBe('stock-opnames');
        expect(headers).toEqual([
            'No. Opname',
            'Status',
            'Tanggal',
            'Jumlah Bahan',
            'Total Selisih',
        ]);
        expect(html).toContain('>Status</label>');
        expect(html).toContain('>Semua</option>');
        expect(html).toContain('>Draf</option>');
        expect(html).toContain('>Finalisasi</option>');
        expect(html).toContain('>Dibatalkan</option>');
        expect(html).not.toContain('>Cabang</label>');
        expect(html).not.toContain('Semua cabang');
        expect(state.branchesCalls).toEqual([false]);

        expect(renderColumnCell('Status', opname({ status: 'draft' }))).toContain('Draf');
        expect(renderColumnCell('Status', opname({ status: 'finalized' }))).toContain(
            'Finalisasi'
        );
        expect(renderColumnCell('Status', opname({ status: 'cancelled' }))).toContain(
            'Dibatalkan'
        );
        expect(renderColumnCell('No. Opname', opname())).toContain('OPN-20261215-0001');
        expect(renderColumnCell('Jumlah Bahan', opname({ items_count: 3 }))).toContain('3');
        expect(
            renderColumnCell('Total Selisih', opname({ total_variance_value: '2500.00' }))
        ).toContain(formatMoney('2500.00'));
        expect(
            renderColumnCell('Tanggal', opname({ finalized_at: '2026-12-15T10:00:00+00:00' }))
        ).toContain('15');

        const buka = state.table!.actions!(opname()).find((action) => action.label === 'Buka');
        expect(buka).toBeDefined();
        expect(buka!.href).toBeUndefined();
        state.navigate.mockClear();
        buka!.onSelect!();
        expect(state.navigate).toHaveBeenCalledWith('/manager/stock-opnames/op1');
    });

    it('renders owner branch filter and builds filter params per role', async () => {
        const html = renderListPage('owner', null, { status: 'finalized', branch: 'b2' });

        expect(html).toContain('>Cabang</label>');
        expect(html).toContain('>Semua cabang</option>');
        expect(html).toContain('>Cabang Satu</option>');
        expect(html).toContain('>Cabang Dua</option>');
        expect(state.branchesCalls).toEqual([true]);
        expect(state.table!.columns.map((column) => column.header)).toContain('Cabang');
        expect(renderColumnCell('Cabang', opname())).toContain('Cabang Satu');

        const ownerParams = stockOpnameFilterParams(
            { status: 'finalized', branch: 'b2' },
            true
        );
        const managerParams = stockOpnameFilterParams(
            { status: 'finalized', branch: 'b2' },
            false
        );

        expect(ownerParams).toEqual({ status: 'finalized', branch_id: 'b2' });
        expect(managerParams).toEqual({ status: 'finalized' });
        expect(stockOpnameFilterParams({ status: '', branch: 'all' }, true)).toEqual({
            branch_id: 'all',
        });
        expect(stockOpnameFilterParams({ status: '', branch: 'all' }, false)).toEqual({});

        const table = state.table!;
        expect(table.queryKey).toContain(JSON.stringify(ownerParams));

        await table.queryFn({ page: 2, sort: 'opname_number', direction: 'asc' });
        expect(state.api.stockOpnames).toHaveBeenCalledWith({
            ...ownerParams,
            page: 2,
            sort: 'opname_number',
            direction: 'asc',
        });
    });

    it('opens the create opname modal from the card action', () => {
        state.auth = { id: 'u1', name: 'Owner', role: 'owner', branch: null };
        const element = <StockOpnamesPage />;
        const base = { 0: filterDefaults };

        renderElement(element, base);
        const writes = captureWrites(() => clickButton('Mulai Stok Opname'));

        expect(writes).toContainEqual([1, true]);

        const html = renderElement(element, overridesFromWrites(base, writes));
        expect(html).toContain('Mulai Stok Opname');
        expect(html).toContain('Pilih cabang');
    });
});

describe('CreateStockOpnameModal', () => {
    const baseForm = { branch_id: '', category_id: '', notes: '' };

    it('lets the owner choose an active branch, category, and notes then submits and navigates', async () => {
        state.auth = {
            id: 'u1',
            name: 'Owner',
            role: 'owner',
            branch: null,
        };
        const onClose = vi.fn();
        const element = <CreateStockOpnameModal onClose={onClose} />;

        renderElement(element, {
            0: { branch_id: 'b1', category_id: 'c2', notes: ' Hitung akhir bulan ' },
        });

        const branchField = findField('Cabang');
        const categoryField = findField('Kategori');
        const branchHtml = renderToStaticMarkup(<>{branchField.children}</>);
        const categoryHtml = renderToStaticMarkup(<>{categoryField.children}</>);

        expect(branchHtml).toContain('Cabang Satu');
        expect(branchHtml).toContain('Cabang Dua');
        expect(branchHtml).not.toContain('Cabang Tiga');
        expect(categoryHtml).toContain('Semua kategori');
        expect(categoryHtml).toContain('Large Format');
        expect(categoryHtml).toContain('Small Format');

        const categoriesQuery = state.queries.find((query) =>
            query.queryKey.includes('categories')
        );
        expect(categoriesQuery).toBeDefined();
        await categoriesQuery!.queryFn!();
        expect(state.api.categories).toHaveBeenCalledWith({ page: 1, per_page: 100 });

        clickButton('Buat Sesi Opname');
        expect(state.api.createStockOpname).toHaveBeenCalledWith({
            branch_id: 'b1',
            category_id: 'c2',
            notes: 'Hitung akhir bulan',
        });

        const mutation = state.mutations[0];
        mutation.onSuccess?.({ opname: opname() });

        expect(state.invalidateQueries).toHaveBeenCalledWith({
            queryKey: ['stock-opnames'],
        });
        expect(onClose).toHaveBeenCalled();
        expect(state.navigate).toHaveBeenCalledWith('/owner/stock-opnames/op1');
    });

    it('keeps the manager branch fixed, omits branch_id, and sends notes as null when blank', () => {
        state.auth = {
            id: 'u1',
            name: 'Manajer',
            role: 'manager',
            branch: { id: 'b1', name: 'Cabang Satu', code: 'CBG-1' },
        };
        const onClose = vi.fn();

        renderElement(<CreateStockOpnameModal onClose={onClose} />, {
            0: baseForm,
        });

        const branchField = findField('Cabang');

        expect(branchField.disabled).toBe(true);
        expect(branchField.readOnly).toBe(true);
        expect(branchField.value).toBe('Cabang Satu');

        clickButton('Buat Sesi Opname');

        expect(state.api.createStockOpname).toHaveBeenCalledWith({ notes: null });
    });

    it('requires the owner to select a branch before submitting', () => {
        state.auth = {
            id: 'u1',
            name: 'Owner',
            role: 'owner',
            branch: null,
        };
        const element = <CreateStockOpnameModal onClose={() => {}} />;
        const base = { 0: baseForm };

        renderElement(element, base);
        const writes = captureWrites(() => clickButton('Buat Sesi Opname'));

        expect(state.api.createStockOpname).not.toHaveBeenCalled();

        const html = renderElement(element, overridesFromWrites(base, writes));
        expect(html).toContain('Cabang wajib dipilih.');
    });

    it('shows the exact duplicate draft 409 message on the branch field and notice', () => {
        state.auth = {
            id: 'u1',
            name: 'Owner',
            role: 'owner',
            branch: null,
        };
        const message = 'Masih ada sesi stok opname berstatus draf untuk cabang ini.';
        const element = <CreateStockOpnameModal onClose={() => {}} />;
        const base = { 0: { branch_id: 'b1', category_id: '', notes: '' } };

        renderElement(element, base);
        const mutation = state.mutations[0];
        const writes = captureWrites(() =>
            mutation.onError?.(new ApiError(409, { message }))
        );
        const html = renderElement(element, overridesFromWrites(base, writes));

        expect(html).toContain(message);
        expect(findField('Cabang').error).toBe(message);
    });

    it('maps and displays 422 create errors', () => {
        state.auth = {
            id: 'u1',
            name: 'Owner',
            role: 'owner',
            branch: null,
        };
        const element = <CreateStockOpnameModal onClose={() => {}} />;
        const base = { 0: { branch_id: 'b1', category_id: '', notes: '' } };

        renderElement(element, base);
        const mutation = state.mutations[0];
        const writes = captureWrites(() =>
            mutation.onError?.(
                new ApiError(422, {
                    message: 'Data stok opname tidak valid.',
                    errors: {
                        branch_id: ['Cabang tidak aktif.'],
                        category_id: ['Kategori tidak ditemukan.'],
                        notes: ['Catatan maksimal 1000 karakter.'],
                    },
                })
            )
        );
        const html = renderElement(element, overridesFromWrites(base, writes));

        expect(html).toContain('Cabang tidak aktif.');
        expect(html).toContain('Kategori tidak ditemukan.');
        expect(html).toContain('Catatan maksimal 1000 karakter.');
    });
});

describe('StockOpnameDetailPage', () => {
    it('renders draft inputs, read-only system quantities, and display-only variance preview', async () => {
        state.opname = opname({
            items: [
                opnameItem(),
                opnameItem({
                    id: 'i2',
                    material: { id: 'm2', name: 'Kertas', unit: 'lembar' },
                    system_quantity: '4.00',
                    physical_quantity: '2.00',
                    unit_cost: '500.00',
                }),
            ],
        });
        const base = {
            1: draftState(state.opname, { physical: { i1: '12', i2: '2' } }),
        };

        const html = renderDetail(base);
        const physicalInput = findFieldByAria('Jumlah fisik Flexi');

        expect(html).toContain('OPN-20261215-0001');
        expect(html).toContain('Cabang Satu');
        expect(html).toContain('Draf');
        expect(html).toContain('Hitung akhir bulan');
        expect(html).toContain('>Simpan Hitungan</button>');
        expect(html).toContain('>Finalisasi</button>');
        expect(html).toContain('>Batalkan</button>');
        expect(html).toContain('href="/manager/stock-opnames"');
        expect(html).toContain('10 m²');
        expect(html).toContain('2 m²');
        expect(html).toContain(formatMoney('3000'));
        expect(html).toContain(formatMoney('-1000'));

        expect(physicalInput.value).toBe('12');
        expect(physicalInput.type).toBe('number');
        expect(physicalInput.min).toBe('0');
        expect(physicalInput.max).toBe('99999999.99');
        expect(physicalInput.step).toBe('0.01');

        const query = state.queries.find((item) => item.queryKey[0] === 'stock-opname');
        expect(query).toBeDefined();
        await query!.queryFn!();
        expect(state.api.stockOpname).toHaveBeenCalledWith('op1');
    });

    it('saves counts with blank physical quantities mapped to null and trims notes', () => {
        state.opname = opname({
            items: [
                opnameItem(),
                opnameItem({
                    id: 'i2',
                    material: { id: 'm2', name: 'Kertas', unit: 'lembar' },
                    system_quantity: '4.00',
                    physical_quantity: '5.00',
                    unit_cost: '500.00',
                }),
            ],
        });
        const onUpdated = opname();
        const base = {
            0: null,
            1: draftState(state.opname, {
                physical: { i1: '', i2: '7.5' },
                itemNotes: { i1: ' Rusak ', i2: '' },
                notes: ' Catatan akhir ',
            }),
        };
        const element = <StockOpnameDetailPage />;

        renderElement(element, base);
        clickButton('Simpan Hitungan');

        expect(state.api.updateStockOpname).toHaveBeenCalledWith('op1', {
            notes: 'Catatan akhir',
            items: [
                { material_id: 'm1', physical_quantity: null, notes: 'Rusak' },
                { material_id: 'm2', physical_quantity: '7.5', notes: null },
            ],
        });

        const mutation = state.mutations[0];
        const writes = captureWrites(() => mutation.onSuccess?.({ opname: onUpdated }));
        const html = renderElement(element, overridesFromWrites(base, writes));

        expect(state.invalidateQueries).toHaveBeenCalledWith({
            queryKey: ['stock-opnames'],
        });
        expect(state.invalidateQueries).toHaveBeenCalledWith({
            queryKey: ['stock-opname', 'op1'],
        });
        expect(html).toContain('Hitungan berhasil disimpan.');
    });

    it('confirms finalization, calls finalizeStockOpname, shows incomplete 422 error, then updates the view', () => {
        const incomplete =
            'Semua bahan pada sesi opname harus diisi jumlah fisiknya sebelum finalisasi.';
        const finalized = opname({
            status: 'finalized',
            finalized_by: { id: 'u1', name: 'Manajer Satu' },
            finalized_at: '2026-12-15T10:00:00+00:00',
            total_variance_value: '3000.00',
            items: [
                opnameItem({
                    physical_quantity: '12.00',
                    variance_quantity: '2.00',
                    variance_value: '3000.00',
                }),
            ],
        });
        const base = {
            0: null,
            1: draftState(opname(), { physical: { i1: '12' } }),
        };
        const element = <StockOpnameDetailPage />;

        renderElement(element, base);
        let writes = captureWrites(() => clickButton('Finalisasi'));
        const opened = writes.find(([index]) => index === 1)?.[1] as DetailDraftState;

        expect(opened.finalizeOpen).toBe(true);

        let overrides = overridesFromWrites(base, writes);
        let html = renderElement(element, overrides);

        expect(html).toContain('Finalisasi Stok Opname');
        expect(html).toContain('ledger stok akan diposting');
        expect(html).toContain('tidak dapat dibatalkan');

        clickButton('Ya, Finalisasi');
        expect(state.api.finalizeStockOpname).toHaveBeenCalledWith('op1');

        const mutation = state.mutations[1];
        writes = captureWrites(() =>
            mutation.onError?.(new ApiError(422, { message: incomplete }))
        );
        overrides = overridesFromWrites(overrides, writes);
        html = renderElement(element, overrides);

        expect(html).toContain(incomplete);

        writes = captureWrites(() => mutation.onSuccess?.({ opname: finalized }));
        expect(invalidationsForFinalize()).toBe(true);

        html = renderElement(element, { 0: finalized });

        expect(html).toContain('Finalisasi');
        expect(html).toContain(formatMoney('3000.00'));
        expect(buttonLabels()).not.toContain('Simpan Hitungan');
        expect(buttonLabels()).not.toContain('Finalisasi');
        expect(buttonLabels()).not.toContain('Batalkan');
    });

    it('confirms cancellation, calls cancelStockOpname, invalidates, and shows the cancelled view', () => {
        const cancelled = opname({ status: 'cancelled' });
        const base = {
            0: null,
            1: draftState(opname(), { physical: { i1: '12' } }),
        };
        const element = <StockOpnameDetailPage />;

        renderElement(element, base);
        let writes = captureWrites(() => clickButton('Batalkan'));
        const opened = writes.find(([index]) => index === 1)?.[1] as DetailDraftState;

        expect(opened.cancelOpen).toBe(true);

        const overrides = overridesFromWrites(base, writes);
        let html = renderElement(element, overrides);

        expect(html).toContain('Batalkan Stok Opname');

        clickButton('Batalkan Opname');
        expect(state.api.cancelStockOpname).toHaveBeenCalledWith('op1');

        const mutation = state.mutations[2];
        writes = captureWrites(() => mutation.onSuccess?.({ opname: cancelled }));
        html = renderElement(element, { 0: cancelled });

        expect(state.invalidateQueries).toHaveBeenCalledWith({
            queryKey: ['stock-opnames'],
        });
        expect(state.invalidateQueries).toHaveBeenCalledWith({
            queryKey: ['stock-opname', 'op1'],
        });
        expect(html).toContain('Dibatalkan');
        expect(buttonLabels()).not.toContain('Simpan Hitungan');
        expect(buttonLabels()).not.toContain('Finalisasi');
        expect(buttonLabels()).not.toContain('Batalkan');
        expect(writes.length).toBeGreaterThan(0);
    });

    it('renders finalized opname as a read-only summary with formatted variance money', () => {
        state.auth = {
            id: 'u1',
            name: 'Owner',
            role: 'owner',
            branch: null,
        };
        const finalized = opname({
            status: 'finalized',
            finalized_by: { id: 'u1', name: 'Manajer Satu' },
            finalized_at: '2026-12-15T10:00:00+00:00',
            total_variance_value: '2500.00',
            notes: 'Sesi selesai',
            items: [
                opnameItem({
                    physical_quantity: '8.00',
                    variance_quantity: '-2.00',
                    variance_value: '-3000.00',
                    unit_cost: '1500.00',
                    notes: 'Selisih hitung',
                }),
            ],
        });

        const html = renderDetail({}, finalized);

        expect(html).toContain('OPN-20261215-0001');
        expect(html).toContain('Finalisasi');
        expect(html).toContain('Sesi selesai');
        expect(html).toContain('Manajer Satu');
        expect(html).toContain('Stok Sistem');
        expect(html).toContain('Jumlah Fisik');
        expect(html).toContain('Harga Satuan');
        expect(html).toContain('Nilai Selisih');
        expect(html).toContain('Selisih hitung');
        expect(html).toContain(formatMoney('1500.00'));
        expect(html).toContain(formatMoney('-3000.00'));
        expect(html).toContain(formatMoney('2500.00'));
        expect(html).toContain('href="/owner/stock-opnames"');
        expect(html).toContain('Kembali');
        expect(state.fields).toEqual([]);
        expect(buttonLabels()).not.toContain('Simpan Hitungan');
        expect(buttonLabels()).not.toContain('Finalisasi');
        expect(buttonLabels()).not.toContain('Batalkan');
    });
});

function invalidationsForFinalize(): boolean {
    const expected: Array<readonly unknown[]> = [
        ['stock-opnames'],
        ['stock-opname', 'op1'],
        ['materials'],
        ['owner', 'materials'],
        ['manager', 'materials'],
        ['owner', 'ledgers'],
        ['manager', 'ledgers'],
        ['dashboard'],
        ['inventory-valuation'],
    ];

    return expected.every((queryKey) =>
        state.invalidateQueries.mock.calls.some(
            (call: unknown[]) =>
                JSON.stringify((call[0] as { queryKey?: unknown } | undefined)?.queryKey) ===
                JSON.stringify(queryKey)
        )
    );
}
