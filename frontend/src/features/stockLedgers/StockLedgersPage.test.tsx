import type { ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import type { Branch, Material, StockLedger } from '../../api/types';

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
        cell: (row: StockLedger) => ReactNode;
    }>;
    cardActions?: ReactNode;
    emptyMessage?: string;
};

type CapturedButtonProps = {
    children?: ReactNode;
    onClick?: () => void;
    disabled?: boolean;
    loading?: boolean;
};

const state = vi.hoisted(() => ({
    auth: { role: 'manager' } as { role: string },
    table: null as ResourceTableProps | null,
    branchesCalls: [] as boolean[],
    queries: [] as unknown[][],
    buttons: [] as CapturedButtonProps[],
    branches: [] as Branch[],
    materials: [] as Material[],
    api: {
        stockLedgers: vi.fn(),
        materials: vi.fn(),
        exportStockLedgers: vi.fn(),
    },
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

vi.mock('../../api/queries', () => ({
    api: state.api,
}));

vi.mock('@tanstack/react-query', () => ({
    useQuery: ({ queryKey }: { queryKey: unknown[] }) => {
        state.queries.push(queryKey);

        return {
            data: queryKey.includes('materials') ? state.materials : undefined,
            isLoading: false,
            isError: false,
            refetch: vi.fn(),
        };
    },
}));

vi.mock('../../components/ResourceTable', () => ({
    ResourceTable: (props: ResourceTableProps) => {
        state.table = props;

        return <div>{props.cardActions}</div>;
    },
}));

vi.mock('../../components/ui/Button', () => ({
    Button: (props: CapturedButtonProps) => {
        state.buttons.push(props);

        return (
            <button
                type="button"
                disabled={props.disabled || props.loading}
                onClick={props.onClick}
            >
                {props.children}
            </button>
        );
    },
}));

import { StockLedgersPage, stockLedgerFilterParams } from './StockLedgersPage';

const branchOne: Branch = {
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
};

const material: Material = {
    id: 'm1',
    name: 'Kain Katun',
    type: 'roll',
    dimensions: null,
    unit: 'roll',
    cost: '150000',
    price: '100000',
    is_active: true,
    category: null,
    current_stock: null,
    min_stock: null,
    is_low_stock: null,
    stocks: [],
};

const ledgerTypes: Array<[string, string]> = [
    ['initial', 'Stok Awal'],
    ['purchase', 'Pembelian'],
    ['usage', 'Pemakaian'],
    ['usage_reversal', 'Pengembalian Pemakaian'],
    ['waste', 'Bahan Terbuang'],
    ['adjustment', 'Koreksi'],
    ['restock', 'Tambah Stok'],
    ['purchase_void', 'Pembatalan Pembelian'],
    ['purchase_return', 'Retur Pembelian'],
    ['transfer_out', 'Mutasi Keluar'],
    ['transfer_in', 'Mutasi Masuk'],
    ['transfer_reversal', 'Batal Mutasi'],
    ['opname', 'Stok Opname'],
];

function renderPage(role: 'owner' | 'manager'): string {
    state.auth = { role };
    state.table = null;
    state.buttons = [];
    state.branchesCalls = [];
    state.queries = [];

    return renderToStaticMarkup(<StockLedgersPage />);
}

beforeEach(() => {
    state.branches = [branchOne, { ...branchOne, id: 'b2', name: 'Cabang Dua', code: 'CBG-2' }];
    state.materials = [material];
    state.api.stockLedgers.mockReset();
    state.api.stockLedgers.mockResolvedValue({
        data: [],
        links: { first: null, last: null, prev: null, next: null },
        meta: { current_page: 1, last_page: 1, per_page: 20, total: 0 },
    });
    state.api.materials.mockReset();
    state.api.materials.mockResolvedValue({
        data: state.materials,
        links: { first: null, last: null, prev: null, next: null },
        meta: { current_page: 1, last_page: 1, per_page: 100, total: state.materials.length },
    });
    state.api.exportStockLedgers.mockReset();
    state.api.exportStockLedgers.mockResolvedValue('buku-stok.xlsx');
});

describe('StockLedgersPage', () => {
    it('renders manager filters and columns without branch controls', () => {
        const html = renderPage('manager');
        const table = state.table!;
        const headers = table.columns.map((column) => column.header);

        expect(table.title).toBe('Buku Stok');
        expect(table.queryKey.slice(0, 2)).toEqual(['manager', 'ledgers']);
        expect(table.emptyMessage).toBe('Belum ada pergerakan stok yang cocok.');
        expect(headers).toEqual(
            expect.arrayContaining([
                'Tanggal',
                'Bahan',
                'Tipe',
                'Alasan',
                'Pengguna',
                'Masuk',
                'Keluar',
                'Terbuang',
                'Tersisa',
            ]),
        );
        expect(headers).not.toContain('Cabang');
        expect(html).toContain('Cari');
        expect(html).toContain('Bahan');
        expect(html).toContain('Tipe');
        expect(html).toContain('Dari');
        expect(html).toContain('Sampai');
        expect(html).toContain('grid-cols-1 gap-2 sm:w-auto sm:grid-cols-2');
        expect(html.match(/lang="id"/g)).toHaveLength(2);
        expect(html).not.toContain('Semua cabang');
        expect(html).not.toContain('>Cabang</label>');
        expect(state.branchesCalls).toEqual([false]);
    });

    it('renders owner branch selector with Semua cabang and branch column', () => {
        const html = renderPage('owner');
        const table = state.table!;
        const headers = table.columns.map((column) => column.header);

        expect(table.queryKey.slice(0, 2)).toEqual(['owner', 'ledgers']);
        expect(headers).toContain('Cabang');
        expect(html).toContain('>Cabang</label>');
        expect(html).toContain('>Semua cabang</option>');
        expect(html).toContain('>Cabang Satu</option>');
        expect(html).toContain('>Cabang Dua</option>');
        expect(html).toContain('Kain Katun');
        expect(state.branchesCalls).toEqual([true]);
    });

    it('keys material options under the materials query prefix invalidated by material writes', () => {
        renderPage('manager');
        expect(state.queries).toContainEqual(['materials', 'stock-ledger-options', 'own']);

        renderPage('owner');
        expect(state.queries).toContainEqual(['materials', 'stock-ledger-options', 'all']);
    });

    it('lists all thirteen movement types with Indonesian labels', () => {
        const html = renderPage('owner');

        expect(html).toContain('>Semua tipe</option>');

        for (const [value, label] of ledgerTypes) {
            expect(html).toContain(`<option value="${value}">${label}</option>`);
        }
    });

    it('builds filter params with branch_id only for owner', () => {
        const filters = {
            search: '  vinyl  ',
            materialId: 'm1',
            type: 'purchase_void',
            from: '2026-12-01',
            to: '2026-12-31',
            branch: 'b1',
        };

        expect(stockLedgerFilterParams(filters, true)).toEqual({
            search: 'vinyl',
            material_id: 'm1',
            type: 'purchase_void',
            from: '2026-12-01',
            to: '2026-12-31',
            branch_id: 'b1',
        });
        expect(stockLedgerFilterParams(filters, false)).toEqual({
            search: 'vinyl',
            material_id: 'm1',
            type: 'purchase_void',
            from: '2026-12-01',
            to: '2026-12-31',
        });
        expect(stockLedgerFilterParams(filters, false)).not.toHaveProperty('branch_id');
    });

    it('passes page, sort, and direction to the stock ledgers query', async () => {
        renderPage('owner');
        await state.table!.queryFn({ page: 2, sort: 'logged_at', direction: 'desc' });

        expect(state.api.stockLedgers).toHaveBeenCalledWith({
            page: 2,
            sort: 'logged_at',
            direction: 'desc',
            branch_id: 'all',
        });

        state.api.stockLedgers.mockClear();
        renderPage('manager');
        await state.table!.queryFn({ page: 1 });

        expect(state.api.stockLedgers).toHaveBeenCalledWith({ page: 1 });
        expect(state.api.stockLedgers.mock.calls[0][0]).not.toHaveProperty('branch_id');
    });

    it('exports Excel and CSV through the table export hook', () => {
        renderPage('owner');

        const excel = state.buttons.find((button) => button.children === 'Excel');
        const csv = state.buttons.find((button) => button.children === 'CSV');

        expect(excel).toBeDefined();
        expect(csv).toBeDefined();

        excel!.onClick?.();
        expect(state.api.exportStockLedgers).toHaveBeenCalledWith({
            format: 'xlsx',
            branch_id: 'all',
        });

        csv!.onClick?.();
        expect(state.api.exportStockLedgers).toHaveBeenLastCalledWith({
            format: 'csv',
            branch_id: 'all',
        });

        state.api.exportStockLedgers.mockClear();
        renderPage('manager');
        const managerExcel = state.buttons.find((button) => button.children === 'Excel');

        managerExcel!.onClick?.();
        expect(state.api.exportStockLedgers).toHaveBeenCalledWith({ format: 'xlsx' });
        expect(state.api.exportStockLedgers.mock.calls[0][0]).not.toHaveProperty('branch_id');
    });
});
