import type { ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import type { Branch, Material, Purchase, PurchaseSummary, Supplier } from '../../api/types';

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
        cell: (row: Purchase) => ReactNode;
    }>;
    actions?: (row: Purchase) => ReactNode;
    expandedRow?: (row: Purchase) => ReactNode;
    cardActions?: ReactNode;
    afterBanner?: ReactNode;
    emptyMessage?: string;
};

type CapturedButtonProps = {
    children?: ReactNode;
    onClick?: () => void;
    disabled?: boolean;
    loading?: boolean;
};

type QueryConfig = {
    queryKey: unknown[];
    queryFn?: (params?: unknown) => Promise<unknown>;
    enabled?: boolean;
};

const hookState = vi.hoisted(() => ({
    call: 0,
    overrides: {} as Record<number, unknown>,
}));

const state = vi.hoisted(() => ({
    auth: { role: 'manager' } as { role: string },
    table: null as ResourceTableProps | null,
    branchesCalls: [] as boolean[],
    buttons: [] as CapturedButtonProps[],
    queries: [] as QueryConfig[],
    branches: [] as Branch[],
    suppliers: [] as Supplier[],
    materials: [] as Material[],
    summary: undefined as PurchaseSummary | undefined,
    api: {
        purchases: vi.fn(),
        suppliers: vi.fn(),
        materials: vi.fn(),
        exportPurchases: vi.fn(),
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

            return [value, () => {}];
        },
    };
});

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

vi.mock('@tanstack/react-query', async (importOriginal) => {
    const actual = await importOriginal<typeof import('@tanstack/react-query')>();

    return {
        ...actual,
        useQuery: (config: QueryConfig) => {
            state.queries.push(config);

            if (config.queryKey[0] === 'suppliers') {
                return {
                    data: { data: state.suppliers },
                    isLoading: false,
                    isError: false,
                    refetch: vi.fn(),
                };
            }

            if (config.queryKey[0] === 'materials') {
                return {
                    data: state.materials,
                    isLoading: false,
                    isError: false,
                    refetch: vi.fn(),
                };
            }

            if (config.queryKey.includes('summary')) {
                return {
                    data: {
                        data: [],
                        links: { first: null, last: null, prev: null, next: null },
                        meta: { current_page: 1, last_page: 1, per_page: 1, total: 0 },
                        summary: state.summary,
                    },
                    isLoading: false,
                    isError: false,
                    refetch: vi.fn(),
                };
            }

            return { data: undefined, isLoading: false, isError: false, refetch: vi.fn() };
        },
    };
});

vi.mock('../../components/ResourceTable', () => ({
    ResourceTable: (props: ResourceTableProps) => {
        state.table = props;

        return (
            <div>
                {props.afterBanner}
                {props.cardActions}
            </div>
        );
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
                    disabled={Boolean(props.disabled || props.loading)}
                    onClick={props.onClick}
                >
                    {props.children}
                </button>
            );
        },
    };
});

import { PurchasesPage, purchaseFilterParams, type PurchaseFilterState } from './PurchasesPage';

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
    name: 'Flexi',
    type: null,
    dimensions: null,
    unit: 'm2',
    cost: '1000',
    price: '2000',
    is_active: true,
    category: null,
    purchase_unit: 'roll',
    conversion_factor: '224.0000',
    current_stock: null,
    min_stock: null,
    is_low_stock: null,
    stocks: [],
};

const supplier = (overrides: Partial<Supplier> = {}): Supplier => ({
    id: 's1',
    name: 'CV Sinar Abadi',
    code: 'SUP-1',
    phone: null,
    email: null,
    address: null,
    payment_terms_days: 14,
    notes: null,
    is_active: true,
    outstanding_payable: '0.00',
    purchase_count: 0,
    created_at: '2026-12-15T00:00:00Z',
    updated_at: '2026-12-15T00:00:00Z',
    ...overrides,
});

const purchase = (overrides: Partial<Purchase> = {}): Purchase => ({
    id: 'p1',
    branch: { id: 'b1', name: 'Cabang Satu' },
    user: { id: 'u1', name: 'Kasir' },
    purchased_at: '2026-12-01',
    supplier_id: 's1',
    supplier: 'CV Sinar Abadi',
    invoice_number: 'INV-001',
    payment_method: 'Tempo',
    payment_status: 'unpaid',
    paid_amount: '0.00',
    returned_amount: '0.00',
    due_date: '2000-01-01',
    voided_at: null,
    voided_by: null,
    void_reason: null,
    total_amount: '100000.00',
    notes: null,
    items: [],
    created_at: '2026-12-01T00:00:00Z',
    ...overrides,
});

function filters(overrides: Partial<PurchaseFilterState> = {}): PurchaseFilterState {
    return {
        search: '',
        branch: 'all',
        supplierId: '',
        materialId: '',
        paymentMethod: '',
        paymentStatus: '',
        status: '',
        from: '',
        to: '',
        ...overrides,
    };
}

function renderPage(
    role: 'owner' | 'manager' = 'manager',
    filterOverrides: Partial<PurchaseFilterState> = {}
): string {
    state.auth = { role };
    state.table = null;
    state.buttons = [];
    state.branchesCalls = [];
    state.queries = [];
    hookState.call = 0;
    hookState.overrides = { 0: filters(filterOverrides) };

    return renderToStaticMarkup(<PurchasesPage />);
}

beforeEach(() => {
    state.summary = undefined;
    state.branches = [branchOne, { ...branchOne, id: 'b2', name: 'Cabang Dua', code: 'CBG-2' }];
    state.suppliers = [supplier()];
    state.materials = [material];
    state.api.purchases.mockReset();
    state.api.purchases.mockResolvedValue({
        data: [],
        links: { first: null, last: null, prev: null, next: null },
        meta: { current_page: 1, last_page: 1, per_page: 20, total: 0 },
    });
    state.api.suppliers.mockReset();
    state.api.suppliers.mockResolvedValue({
        data: state.suppliers,
        links: { first: null, last: null, prev: null, next: null },
        meta: { current_page: 1, last_page: 1, per_page: 100, total: state.suppliers.length },
    });
    state.api.materials.mockReset();
    state.api.materials.mockResolvedValue({
        data: state.materials,
        links: { first: null, last: null, prev: null, next: null },
        meta: { current_page: 1, last_page: 1, per_page: 100, total: state.materials.length },
    });
    state.api.exportPurchases.mockReset();
    state.api.exportPurchases.mockResolvedValue('pembelian.xlsx');
});

describe('PurchasesPage', () => {
    it('renders manager filters and columns without branch controls', () => {
        const html = renderPage('manager');
        const table = state.table!;
        const headers = table.columns.map((column) => column.header);

        expect(table.title).toBe('Pembelian');
        expect(table.queryKey[0]).toBe('purchases');
        expect(headers).toEqual(
            expect.arrayContaining([
                'Tanggal',
                'Pemasok',
                'No. Invoice',
                'Metode',
                'Status Bayar',
                'Total',
                'Status',
            ])
        );
        expect(headers).not.toContain('Cabang');
        expect(html).toContain('Cari');
        expect(html).toContain('>Pemasok</label>');
        expect(html).toContain('>Bahan</label>');
        expect(html).toContain('>Metode</label>');
        expect(html).toContain('>Status Bayar</label>');
        expect(html).toContain('>Status</label>');
        expect(html).toContain('>Dari</label>');
        expect(html).toContain('>Sampai</label>');
        expect(html).toContain('grid-cols-1 gap-2 sm:w-auto sm:grid-cols-2');
        expect(html.match(/lang="id"/g)).toHaveLength(2);
        expect(html).toContain('>Semua</option>');
        expect(html).toContain('>Aktif</option>');
        expect(html).toContain('>Dibatalkan</option>');
        expect(html).not.toContain('Semua cabang');
        expect(html).not.toContain('>Cabang</label>');
        expect(state.branchesCalls).toEqual([false]);
    });

    it('renders owner branch selector with Semua cabang and branch column', () => {
        const html = renderPage('owner');
        const table = state.table!;
        const headers = table.columns.map((column) => column.header);

        expect(headers).toContain('Cabang');
        expect(html).toContain('>Cabang</label>');
        expect(html).toContain('>Semua cabang</option>');
        expect(html).toContain('>Cabang Satu</option>');
        expect(html).toContain('>Cabang Dua</option>');
        expect(state.branchesCalls).toEqual([true]);
    });

    it('builds filter params per role and emits filters with paging and sorting', async () => {
        const filterState = filters({
            search: '  INV  ',
            branch: 'b2',
            supplierId: 's1',
            materialId: 'm1',
            paymentMethod: 'Tempo',
            paymentStatus: 'overdue',
            status: 'voided',
            from: '2026-12-01',
            to: '2026-12-31',
        });
        const ownerParams = purchaseFilterParams(filterState, true);
        const managerParams = purchaseFilterParams(filterState, false);

        expect(ownerParams).toEqual({
            search: 'INV',
            branch_id: 'b2',
            supplier_id: 's1',
            material_id: 'm1',
            payment_method: 'Tempo',
            payment_status: 'overdue',
            status: 'voided',
            from: '2026-12-01',
            to: '2026-12-31',
        });
        expect(managerParams).toEqual({
            search: 'INV',
            supplier_id: 's1',
            material_id: 'm1',
            payment_method: 'Tempo',
            payment_status: 'overdue',
            status: 'voided',
            from: '2026-12-01',
            to: '2026-12-31',
        });
        expect(managerParams).not.toHaveProperty('branch_id');
        expect(purchaseFilterParams(filters(), true)).toEqual({ branch_id: 'all' });
        expect(purchaseFilterParams(filters(), false)).toEqual({});

        renderPage('owner', filterState);
        const table = state.table!;
        const signature = JSON.stringify(ownerParams);

        expect(table.queryKey).toContain(signature);

        await table.queryFn({ page: 2, sort: 'total_amount', direction: 'desc' });
        expect(state.api.purchases).toHaveBeenCalledWith({
            ...ownerParams,
            page: 2,
            sort: 'total_amount',
            direction: 'desc',
        });

        const summaryQuery = state.queries.find((query) => query.queryKey.includes('summary'));
        expect(summaryQuery).toBeDefined();
        state.api.purchases.mockClear();
        await summaryQuery!.queryFn!();
        expect(state.api.purchases).toHaveBeenCalledWith({
            ...ownerParams,
            page: 1,
            per_page: 1,
        });
    });

    it('renders KPI cards from the summary block', () => {
        state.summary = {
            total_spend: '500000.00',
            total_paid: '200000.00',
            total_payable: '300000.00',
            overdue_count: 2,
        };

        const html = renderPage('manager');

        expect(state.table!.afterBanner).toBeTruthy();
        expect(renderToStaticMarkup(<>{state.table!.afterBanner}</>)).toContain('Total Belanja');
        expect(html).toContain('Total Belanja');
        expect(html).toContain('Rp 500.000');
        expect(html).toContain('Total Dibayar');
        expect(html).toContain('Rp 200.000');
        expect(html).toContain('Sisa Hutang');
        expect(html).toContain('Rp 300.000');
        expect(html).toContain('Jatuh Tempo');
        expect(html).toContain('Pembelian lewat jatuh tempo');
    });

    it('shows voided and overdue badges and conversion details', () => {
        renderPage('manager');
        const columns = state.table!.columns;
        const statusBayar = columns.find((column) => column.header === 'Status Bayar')!;
        const status = columns.find((column) => column.header === 'Status')!;

        const overdueHtml = renderToStaticMarkup(
            <>{statusBayar.cell(purchase({ payment_status: 'unpaid', due_date: '2000-01-01' }))}</>
        );
        expect(overdueHtml).toContain('Belum Lunas');
        expect(overdueHtml).toContain('Jatuh Tempo');

        const paidHtml = renderToStaticMarkup(
            <>{statusBayar.cell(purchase({ payment_status: 'paid', due_date: '2000-01-01' }))}</>
        );
        expect(paidHtml).toContain('Lunas');
        expect(paidHtml).not.toContain('Jatuh Tempo');

        const voidedHtml = renderToStaticMarkup(
            <>
                {statusBayar.cell(
                    purchase({
                        payment_status: 'partial',
                        due_date: '2000-01-01',
                        voided_at: '2026-12-02T00:00:00Z',
                    })
                )}
            </>
        );
        expect(voidedHtml).not.toContain('Jatuh Tempo');

        expect(
            renderToStaticMarkup(<>{status.cell(purchase({ voided_at: '2026-12-02T00:00:00Z' }))}</>)
        ).toContain('Dibatalkan');
        expect(renderToStaticMarkup(<>{status.cell(purchase())}</>)).not.toContain('Dibatalkan');

        const expandedHtml = renderToStaticMarkup(
            <>
                {state.table!.expandedRow!(
                    purchase({
                        voided_at: '2026-12-02T00:00:00Z',
                        void_reason: 'Salah input',
                        voided_by: { id: 'u2', name: 'Pemilik' },
                        paid_amount: '25000.00',
                        returned_amount: '10000.00',
                        items: [
                            {
                                id: 'pi1',
                                material: { id: 'm1', name: 'Flexi', unit: 'm2' },
                                quantity: '448.00',
                                unit_cost: '669.64',
                                subtotal: '300000.00',
                                purchase_unit: 'roll',
                                purchase_quantity: '2.00',
                                purchase_unit_cost: '150000.00',
                                conversion_factor: '224.0000',
                                returned_quantity: '0.00',
                            },
                        ],
                    })
                )}
            </>
        );
        expect(expandedHtml).toContain('2 roll');
        expect(expandedHtml).toContain('448 m²');
        expect(expandedHtml).toContain('Rp 300.000');
        expect(expandedHtml).toContain('Dibayar: Rp 25.000');
        expect(expandedHtml).toContain('Diretur: Rp 10.000');
        expect(expandedHtml).toContain('Alasan pembatalan: Salah input');
    });

    it('renders row actions conditionally', () => {
        renderPage('manager');
        const actions = state.table!.actions!;

        const renderActions = (row: Purchase) =>
            renderToStaticMarkup(<>{actions(row)}</>);

        const tempoUnpaid = renderActions(
            purchase({ payment_method: 'Tempo', payment_status: 'unpaid' })
        );
        expect(tempoUnpaid).toContain('Bayar Hutang');
        expect(tempoUnpaid).toContain('Retur');
        expect(tempoUnpaid).toContain('Batalkan');

        const cashPaid = renderActions(
            purchase({ payment_method: 'Cash', payment_status: 'paid' })
        );
        expect(cashPaid).not.toContain('Bayar Hutang');
        expect(cashPaid).toContain('Retur');
        expect(cashPaid).toContain('Batalkan');

        const tempoPaid = renderActions(
            purchase({ payment_method: 'Tempo', payment_status: 'paid' })
        );
        expect(tempoPaid).not.toContain('Bayar Hutang');
        expect(tempoPaid).toContain('Retur');

        const voided = renderActions(
            purchase({
                payment_method: 'Tempo',
                payment_status: 'unpaid',
                voided_at: '2026-12-02T00:00:00Z',
            })
        );
        expect(voided).not.toContain('Bayar Hutang');
        expect(voided).not.toContain('Retur');
        expect(voided).not.toContain('Batalkan');
    });

    it('exports Excel and CSV through the table export hook with current filters', () => {
        renderPage('owner', { branch: 'b2', paymentMethod: 'Tempo', status: 'active' });

        const catat = state.buttons.find((button) => button.children === 'Catat Pembelian');
        const excel = state.buttons.find((button) => button.children === 'Excel');
        const csv = state.buttons.find((button) => button.children === 'CSV');

        expect(catat).toBeDefined();
        expect(excel).toBeDefined();
        expect(csv).toBeDefined();

        excel!.onClick?.();
        expect(state.api.exportPurchases).toHaveBeenCalledWith({
            format: 'xlsx',
            branch_id: 'b2',
            payment_method: 'Tempo',
            status: 'active',
        });

        csv!.onClick?.();
        expect(state.api.exportPurchases).toHaveBeenLastCalledWith({
            format: 'csv',
            branch_id: 'b2',
            payment_method: 'Tempo',
            status: 'active',
        });

        state.api.exportPurchases.mockClear();
        renderPage('manager');
        const managerExcel = state.buttons.find((button) => button.children === 'Excel');

        managerExcel!.onClick?.();
        expect(state.api.exportPurchases).toHaveBeenCalledWith({ format: 'xlsx' });
        expect(state.api.exportPurchases.mock.calls[0][0]).not.toHaveProperty('branch_id');
    });
});
