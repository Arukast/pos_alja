import type { ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import type {
    Branch,
    Category,
    InventoryValuationItem,
    InventoryValuationResponse,
} from '../../api/types';

type QueryConfig = {
    queryKey: unknown[];
    queryFn?: () => Promise<unknown>;
    enabled?: boolean;
};

type CapturedButtonProps = {
    children?: ReactNode;
    onClick?: () => void;
    disabled?: boolean;
    loading?: boolean;
    'aria-label'?: string;
};

const hookState = vi.hoisted(() => ({
    call: 0,
    overrides: {} as Record<number, unknown>,
    writes: [] as Array<[number, unknown]>,
    capture: false,
}));

const state = vi.hoisted(() => ({
    auth: { role: 'manager', branch: null } as {
        role: string;
        branch: { id: string; name: string } | null;
    },
    branchesCalls: [] as boolean[],
    branches: [] as Branch[],
    categories: [] as Category[],
    response: undefined as InventoryValuationResponse | undefined,
    loading: false,
    error: false,
    refetch: vi.fn(),
    exporting: null as 'xlsx' | 'csv' | null,
    notice: null as { message: string; tone: 'success' | 'error' } | null,
    buttons: [] as CapturedButtonProps[],
    sortHeaders: [] as Array<{ label: string; sortKey: string; onSort: (key: string) => void }>,
    queries: [] as QueryConfig[],
    runExport: vi.fn(),
    api: {
        inventoryValuation: vi.fn(),
        exportInventoryValuation: vi.fn(),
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
}));

vi.mock('../../auth/useAuth', () => ({
    useAuth: () => ({ user: state.auth }),
}));

vi.mock('../../hooks/useBranches', () => ({
    useBranches: (enabled = true) => {
        state.branchesCalls.push(enabled);

        return { data: { data: state.branches } };
    },
}));

vi.mock('../../hooks/useDebouncedValue', () => ({
    useDebouncedValue: (value: string) => value,
}));

vi.mock('../../hooks/useTableExport', () => ({
    useTableExport: () => ({
        exporting: state.exporting,
        notice: state.notice,
        clearNotice: vi.fn(),
        runExport: state.runExport,
    }),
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

            if (config.queryKey[0] === 'inventory-valuation') {
                return {
                    data: state.response,
                    isLoading: state.loading,
                    isError: state.error,
                    refetch: state.refetch,
                };
            }

            return { data: undefined, isLoading: false, isError: false, refetch: vi.fn() };
        },
    };
});

vi.mock('../../components/ui/Table', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../../components/ui/Table')>();

    return {
        ...actual,
        SortableHeader: (props: {
            label: string;
            sortKey: string;
            onSort: (key: string) => void;
            [key: string]: unknown;
        }) => {
            state.sortHeaders.push(props);

            return (actual.SortableHeader as (p: typeof props) => ReactNode)(props);
        },
    };
});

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

import { InventoryValuationPage, inventoryValuationFilterParams } from './InventoryValuationPage';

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
    name: 'Vinyl',
    description: null,
    is_active: true,
    ...overrides,
});

const valuationItem = (
    overrides: Partial<InventoryValuationItem> = {}
): InventoryValuationItem => ({
    material_id: 'm1',
    material_name: 'Flexi China',
    unit: 'm2',
    category_name: 'Vinyl',
    branch_id: 'b1',
    branch_name: 'Cabang Satu',
    current_stock: '12.00',
    min_stock: '5.00',
    is_active: true,
    effective_cost: '15000.00',
    total_value: '180000.00',
    ...overrides,
});

const valuationResponse = (
    overrides: Partial<InventoryValuationResponse> = {}
): InventoryValuationResponse => ({
    summary: {
        total_value: '1500000.00',
        total_stock_rows: 7,
        low_stock_count: 3,
        negative_stock_count: 2,
    },
    by_category: [
        {
            category_id: 'c1',
            category_name: 'Vinyl',
            stock_row_count: 1,
            total_value: '180000.00',
        },
    ],
    by_branch: [
        {
            branch_id: 'b1',
            branch_name: 'Cabang Satu',
            stock_row_count: 1,
            total_value: '180000.00',
        },
    ],
    items: {
        data: [valuationItem()],
        links: { first: null, last: null, prev: null, next: null },
        meta: { current_page: 1, last_page: 3, per_page: 20, total: 45 },
    },
    ...overrides,
});

function renderPage(
    role: 'owner' | 'manager',
    overrides: Record<number, unknown> = {}
): string {
    state.auth = { role, branch: null };
    hookState.call = 0;
    hookState.overrides = overrides;
    hookState.writes = [];
    hookState.capture = false;
    state.buttons = [];
    state.sortHeaders = [];
    state.queries = [];
    state.branchesCalls = [];

    return renderToStaticMarkup(<InventoryValuationPage />);
}

function captureWrites(action: () => void): Array<[number, unknown]> {
    hookState.writes = [];
    hookState.capture = true;
    action();
    hookState.capture = false;

    return hookState.writes;
}

function valuationQuery(): QueryConfig {
    const query = state.queries.find((item) => item.queryKey[0] === 'inventory-valuation');
    expect(query).toBeDefined();

    return query!;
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

function findButton(label: string): CapturedButtonProps {
    const button = state.buttons.find((item) => nodeText(item.children) === label);
    expect(button).toBeDefined();

    return button!;
}

function findButtonByAriaLabel(label: string): CapturedButtonProps {
    const button = state.buttons.find((item) => item['aria-label'] === label);
    expect(button).toBeDefined();

    return button!;
}

beforeEach(() => {
    state.auth = { role: 'manager', branch: null };
    state.branches = [
        branch(),
        branch({ id: 'b2', name: 'Cabang Dua', code: 'CBG-2' }),
    ];
    state.categories = [category(), category({ id: 'c2', name: 'Banner' })];
    state.response = valuationResponse();
    state.loading = false;
    state.error = false;
    state.exporting = null;
    state.notice = null;
    state.refetch.mockReset();
    state.api.inventoryValuation.mockReset();
    state.api.inventoryValuation.mockResolvedValue(state.response);
    state.api.exportInventoryValuation.mockReset();
    state.api.exportInventoryValuation.mockResolvedValue('valuasi-stok.xlsx');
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
    state.runExport.mockReset();
    state.runExport.mockImplementation(
        (_format: unknown, task: unknown) => {
            void (task as () => Promise<string>)();

            return Promise.resolve();
        }
    );
});

describe('InventoryValuationPage', () => {
    it('renders owner summary cards, filters, columns, rows, and back link', async () => {
        const html = renderPage('owner');

        expect(html).toContain('Valuasi Stok');
        expect(html).toContain('Inventaris');
        expect(html).toContain('Total Nilai Stok');
        expect(html).toContain('Total Baris Stok');
        expect(html).toContain('Stok Menipis');
        expect(html).toContain('Stok Negatif');
        expect(html).toContain('Rp 1.500.000');
        expect(html).toContain('7');
        expect(html).toContain('3');
        expect(html).toContain('2');

        expect(html).toContain('>Cari<kbd');
        expect(html).toContain('data-shortcut-search="true"');
        expect(html).toContain('>Kategori</label>');
        expect(html).toContain('>Cabang</label>');
        expect(html).toContain('Semua kategori');
        expect(html).toContain('Vinyl');
        expect(html).toContain('Banner');
        expect(html).toContain('Semua cabang');
        expect(html).toContain('Cabang Dua');
        expect(html).toContain('Hanya stok menipis');
        expect(html).toContain('items-end');
        expect(html).not.toContain('sm:pb-1');

        expect(html).toContain('Bahan');
        expect(html).toContain('Kategori');
        expect(html).toContain('Cabang');
        expect(html).toContain('Stok');
        expect(html).toContain('Min');
        expect(html).toContain('Aktif');
        expect(html).toContain('Biaya Efektif');
        expect(html).toContain('Nilai Stok');
        expect(html).toContain('aria-label="Urutkan Bahan"');
        expect(html).toContain('aria-label="Urutkan Stok"');
        expect(html).toContain('aria-label="Urutkan Biaya Efektif"');
        expect(html).toContain('aria-label="Urutkan Nilai Stok"');
        expect(html).not.toContain('aria-label="Urutkan Min"');

        expect(html).toContain('Flexi China');
        expect(html).toContain('Cabang Satu');
        expect(html).toContain('12 m²');
        expect(html).toContain('5 m²');
        expect(html).toContain('Aktif');
        expect(html).toContain('Rp 15.000');
        expect(html).toContain('Rp 180.000');
        expect(html).toContain('href="/owner/materials"');
        expect(state.branchesCalls).toEqual([true]);

        const query = valuationQuery();
        expect(query.queryKey[1]).toBe('owner');

        await query.queryFn!();
        expect(state.api.inventoryValuation).toHaveBeenCalledWith({
            branch_id: 'all',
            page: 1,
        });
    });

    it('omits the branch filter and branch_id for managers and shows inactive badges', async () => {
        state.response = valuationResponse({
            items: {
                data: [valuationItem({ is_active: false })],
                links: { first: null, last: null, prev: null, next: null },
                meta: { current_page: 1, last_page: 3, per_page: 20, total: 45 },
            },
        });

        const html = renderPage('manager');

        expect(html).toContain('href="/manager/materials"');
        expect(html).not.toContain('>Cabang</label>');
        expect(html).not.toContain('Semua cabang');
        expect(html).not.toContain('Cabang Satu');
        expect(html).toContain('Nonaktif');
        expect(state.branchesCalls).toEqual([false]);

        const query = valuationQuery();
        expect(query.queryKey[1]).toBe('manager');

        await query.queryFn!();
        expect(state.api.inventoryValuation).toHaveBeenCalledWith({ page: 1 });
    });

    it('builds exact filter params per role and passes them to the query', async () => {
        expect(
            inventoryValuationFilterParams(
                { search: '  plastik  ', categoryId: 'c1', branch: 'b2', lowStock: true },
                true
            )
        ).toEqual({
            search: 'plastik',
            category_id: 'c1',
            low_stock: 1,
            branch_id: 'b2',
        });
        expect(
            inventoryValuationFilterParams(
                { search: '', categoryId: '', branch: 'all', lowStock: false },
                true
            )
        ).toEqual({ branch_id: 'all' });
        expect(
            inventoryValuationFilterParams(
                { search: '', categoryId: '', branch: 'all', lowStock: false },
                false
            )
        ).toEqual({});

        renderPage('owner', {
            0: '  plastik  ',
            1: 'c1',
            2: 'b2',
            3: true,
            4: 2,
            5: { sort: 'total_value', direction: 'desc' },
        });

        const ownerQuery = valuationQuery();
        const ownerParams = {
            search: 'plastik',
            category_id: 'c1',
            low_stock: 1,
            branch_id: 'b2',
        };

        expect(ownerQuery.queryKey).toContain(JSON.stringify(ownerParams));
        expect(ownerQuery.queryKey).toContain('total_value');
        expect(ownerQuery.queryKey).toContain('desc');
        expect(ownerQuery.queryKey[ownerQuery.queryKey.length - 1]).toBe(2);

        await ownerQuery.queryFn!();
        expect(state.api.inventoryValuation).toHaveBeenCalledWith({
            ...ownerParams,
            page: 2,
            sort: 'total_value',
            direction: 'desc',
        });

        state.api.inventoryValuation.mockClear();

        renderPage('manager', {
            0: 'plastik',
            1: 'c1',
            2: 'b2',
            3: true,
        });

        await valuationQuery().queryFn!();
        expect(state.api.inventoryValuation).toHaveBeenCalledWith({
            search: 'plastik',
            category_id: 'c1',
            low_stock: 1,
            page: 1,
        });
    });

    it('exports Excel and CSV with the current filters', () => {
        renderPage('owner', {
            1: 'c1',
            2: 'b2',
            3: true,
        });

        findButton('Excel').onClick?.();

        expect(state.api.exportInventoryValuation).toHaveBeenCalledWith({
            category_id: 'c1',
            low_stock: 1,
            branch_id: 'b2',
            format: 'xlsx',
        });

        findButton('CSV').onClick?.();

        expect(state.api.exportInventoryValuation).toHaveBeenCalledWith({
            category_id: 'c1',
            low_stock: 1,
            branch_id: 'b2',
            format: 'csv',
        });

        state.api.exportInventoryValuation.mockClear();

        renderPage('manager', { 1: 'c1', 3: true });
        findButton('Excel').onClick?.();

        expect(state.api.exportInventoryValuation).toHaveBeenCalledWith({
            category_id: 'c1',
            low_stock: 1,
            format: 'xlsx',
        });
    });

    it('sorts via sortable headers and paginates using items.meta', async () => {
        renderPage('owner');

        const sortHeader = state.sortHeaders.find((header) => header.label === 'Nilai Stok');
        expect(sortHeader, 'Nilai Stok sortable header').toBeDefined();
        const sortWrites = captureWrites(() => sortHeader!.onSort(sortHeader!.sortKey));

        expect(sortWrites).toContainEqual([5, { sort: 'total_value', direction: 'asc' }]);
        expect(sortWrites).toContainEqual([4, 1]);

        const nextButton = findButtonByAriaLabel('Halaman berikutnya');
        const pageWrites = captureWrites(() => nextButton.onClick?.());

        expect(pageWrites).toContainEqual([4, 2]);

        state.response = valuationResponse({
            items: {
                data: [valuationItem()],
                links: { first: null, last: null, prev: null, next: null },
                meta: { current_page: 2, last_page: 3, per_page: 20, total: 45 },
            },
        });
        renderPage('owner', {
            4: 2,
            5: { sort: 'total_value', direction: 'asc' },
        });

        await valuationQuery().queryFn!();
        expect(state.api.inventoryValuation).toHaveBeenCalledWith({
            branch_id: 'all',
            page: 2,
            sort: 'total_value',
            direction: 'asc',
        });
    });

    it('shows loading, error with retry, and empty states', () => {
        state.response = undefined;
        state.loading = true;

        let html = renderPage('owner');
        expect(html).toContain('aria-busy="true"');
        expect(html).toContain('Memuat data');
        expect(html).not.toContain('Total Nilai Stok');

        state.loading = false;
        state.error = true;

        html = renderPage('owner');
        expect(html).toContain('Valuasi stok gagal dimuat');
        expect(html).toContain('Coba lagi');

        captureWrites(() => findButton('Coba lagi').onClick?.());
        expect(state.refetch).toHaveBeenCalled();

        state.error = false;
        state.response = valuationResponse({
            items: {
                data: [],
                links: { first: null, last: null, prev: null, next: null },
                meta: { current_page: 1, last_page: 1, per_page: 20, total: 0 },
            },
        });

        html = renderPage('owner');
        expect(html).toContain('Belum ada baris stok yang cocok.');
    });
});
