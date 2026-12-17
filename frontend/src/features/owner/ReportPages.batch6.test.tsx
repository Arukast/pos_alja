import type { ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import type {
    BaseCostReport,
    Branch,
    Expense,
    ExpenseReport,
    GrossRevenueReport,
    Invoice,
    NetProfitReport,
} from '../../api/types';
import { todayIso } from '../../lib/dates';
import { formatMoney } from '../../lib/money';

type QueryConfig = {
    queryKey: readonly unknown[];
    queryFn: () => Promise<unknown>;
};

type CapturedButtonProps = {
    children?: ReactNode;
    onClick?: () => void;
    disabled?: boolean;
    loading?: boolean;
    variant?: string;
    size?: string;
};

type CapturedSelectProps = {
    label?: string;
    value?: unknown;
    onChange?: (event: { target: { value: string } }) => void;
    children?: ReactNode;
};

const hookState = vi.hoisted(() => ({
    call: 0,
    overrides: {} as Record<number, unknown>,
    writes: [] as Array<[number, unknown]>,
    capture: false,
}));

const state = vi.hoisted(() => ({
    role: 'owner' as 'owner' | 'manager',
    branches: [] as Branch[],
    branchesEnabled: undefined as boolean | undefined,
    report: undefined as unknown,
    paused: false,
    apiGrossRevenue: vi.fn(),
    apiBaseCost: vi.fn(),
    apiNetProfit: vi.fn(),
    apiExpenses: vi.fn(),
    exportType: undefined as string | undefined,
    exportReport: vi.fn(),
    buttons: [] as CapturedButtonProps[],
    selects: [] as CapturedSelectProps[],
    queries: [] as QueryConfig[],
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

vi.mock('../../auth/useAuth', () => ({
    useAuth: () => ({
        user: {
            id: 'u1',
            name: 'Pengguna',
            role: state.role,
            branch:
                state.role === 'manager'
                    ? { id: 'b1', name: 'Cabang Satu', code: null }
                    : null,
        },
    }),
}));

vi.mock('../../hooks/useBranches', () => ({
    useBranches: (enabled?: boolean) => {
        state.branchesEnabled = enabled;

        return { data: { data: state.branches } };
    },
}));

vi.mock('../../hooks/useReportExport', () => ({
    useReportExport: (type: string) => {
        state.exportType = type;

        return {
            exporting: null,
            notice: null,
            clearNotice: vi.fn(),
            exportReport: (...args: unknown[]) => state.exportReport(...args),
        };
    },
}));

vi.mock('../../api/queries', () => ({
    api: {
        report: {
            grossRevenue: (...args: unknown[]) => state.apiGrossRevenue(...args),
            baseCost: (...args: unknown[]) => state.apiBaseCost(...args),
            netProfit: (...args: unknown[]) => state.apiNetProfit(...args),
            expenses: (...args: unknown[]) => state.apiExpenses(...args),
        },
        createExpense: vi.fn(),
        voidExpense: vi.fn(),
    },
}));

vi.mock('@tanstack/react-query', () => ({
    useQuery: (options: QueryConfig) => {
        state.queries.push(options);

        return {
            data: state.report,
            isLoading: false,
            isError: false,
            isPaused: state.paused,
            isFetching: false,
            refetch: vi.fn(),
        };
    },
}));

vi.mock('../../components/ui/Button', () => ({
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
}));

vi.mock('../../components/ui/Select', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../../components/ui/Select')>();

    return {
        ...actual,
        Select: (props: Parameters<typeof actual.Select>[0]) => {
            state.selects.push(props as unknown as CapturedSelectProps);

            return (actual.Select as unknown as (input: typeof props) => ReactNode)(props);
        },
    };
});

vi.mock('../expenses/ExpenseForm', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../expenses/ExpenseForm')>();

    return {
        ...actual,
        ExpenseForm: () => null,
    };
});

vi.mock('../expenses/VoidExpenseDialog', () => ({
    VoidExpenseDialog: () => null,
}));

import { BaseCostPage } from './BaseCostPage';
import { ExpensesPage } from './ExpensesPage';
import { GrossRevenuePage } from './GrossRevenuePage';
import { NetProfitPage } from './NetProfitPage';

const today = todayIso();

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

const invoice = (overrides: Partial<Invoice> = {}): Invoice => ({
    id: 'inv-1',
    invoice_number: 'INV-2026-001',
    branch: { id: 'b1', name: 'Cabang Satu' },
    customer: { id: 'cust-1', name: 'Budi Santoso', phone: null },
    designer: null,
    created_date: '2026-12-15',
    deadline: null,
    status: 2,
    pickup_status: 0,
    pickup_date: null,
    follow_up: false,
    follow_up_note: null,
    cancelled_at: null,
    cancel_reason: null,
    source: 0,
    priority: 1,
    priority_fee_type: null,
    priority_fee_value: '0.00',
    priority_fee: '0.00',
    discount: '0.00',
    dp_amount: '0.00',
    accounts_receivable: '0.00',
    grand_total: '500000.00',
    total_cost: '480000.00',
    total_profit: '20000.00',
    ...overrides,
});

const waste = {
    id: 'waste-1',
    branch_name: 'Cabang Satu',
    material: { id: 'mat-1', name: 'Kain Cotton', unit: 'm2', cost: '25000.00' },
    quantity: '2.00',
    wasted_cost: '50000.00',
    logged_at: '2026-12-15T09:00:00Z',
    operator: 'Andi Produksi',
};

const expense = (overrides: Partial<Expense> = {}): Expense => ({
    id: 'exp-1',
    branch_id: 'b1',
    branch: { id: 'b1', name: 'Cabang Satu' },
    incurred_at: '2026-12-15',
    amount: '25000.00',
    description: 'Kertas struk',
    cashier_name: 'Kasir Satu',
    category: 'Supplies',
    payment_method: 'Cash',
    voided_at: null,
    void_reason: null,
    voided_by: null,
    ...overrides,
});

const grossReport = (overrides: Partial<GrossRevenueReport> = {}): GrossRevenueReport => ({
    grand_total: '500000.00',
    cash_total: '300000.00',
    transfer_total: '150000.00',
    qris_total: '50000.00',
    refunds_total: '75000.00',
    payments: [
        {
            id: 'pay-1',
            invoice_number: 'INV-2026-001',
            customer_name: 'Budi Santoso',
            branch_name: 'Cabang Satu',
            payment_method: 'Cash',
            amount: '300000.00',
            created_at: '2026-12-15T09:00:00Z',
        },
    ],
    refunds: [
        {
            id: 'rf-1',
            invoice_number: 'INV-2026-001',
            customer_name: 'Budi Santoso',
            branch_name: 'Cabang Satu',
            refund_method: 'Cash',
            amount: '75000.00',
            reason: 'Salah cetak',
            refunded_at: '2026-12-15T10:00:00Z',
        },
    ],
    ...overrides,
});

const baseCostReport = (overrides: Partial<BaseCostReport> = {}): BaseCostReport => ({
    total_hpp: '530000.00',
    invoice_cost_total: '480000.00',
    wasted_cost_total: '50000.00',
    outsource_cost_total: '180000.00',
    inhouse_cost_total: '300000.00',
    invoices: [invoice()],
    wasted_materials: [waste],
    ...overrides,
});

const netProfitReport = (overrides: Partial<NetProfitReport> = {}): NetProfitReport => ({
    net_profit: '250000.00',
    revenue: '1000000.00',
    cash_collected: '600000.00',
    refunds_total: '75000.00',
    total_hpp: '530000.00',
    invoice_cost_total: '480000.00',
    wasted_cost_total: '50000.00',
    outsource_cost_total: '180000.00',
    inhouse_cost_total: '300000.00',
    expenses_total: '100000.00',
    margin_rate: 25,
    invoices: [invoice()],
    wasted_materials: [waste],
    expenses: [expense()],
    ...overrides,
});

const expenseReport = (overrides: Partial<ExpenseReport> = {}): ExpenseReport => ({
    expenses_total: '355000.00',
    by_category: {
        Supplies: '50000.00',
        Marketing: '75000.00',
        Rent: '120000.00',
        Salary: '110000.00',
    },
    by_payment_method: {
        Cash: '50000.00',
        Transfer: '305000.00',
    },
    expenses: [expense()],
    ...overrides,
});

function renderPage(element: ReactNode, overrides: Record<number, unknown> = {}): string {
    hookState.call = 0;
    hookState.overrides = overrides;
    hookState.writes = [];
    hookState.capture = false;
    state.buttons = [];
    state.selects = [];
    state.queries = [];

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

function findButton(label: string): CapturedButtonProps {
    const button = state.buttons.find((item) => nodeText(item.children) === label);
    expect(button, `button ${label}`).toBeDefined();

    return button!;
}

function findSelect(label: string): CapturedSelectProps {
    const select = state.selects.find((item) => item.label === label);
    expect(select, `select ${label}`).toBeDefined();

    return select!;
}

function reportQuery(): QueryConfig {
    const query = state.queries.find((item) => item.queryKey[0] === 'report');
    expect(query, 'report query').toBeDefined();

    return query!;
}

function singleBranchApplied() {
    return {
        period: 'daily' as const,
        start: today,
        end: today,
        branch: 'b1',
    };
}

beforeEach(() => {
    state.role = 'owner';
    state.branches = [branch(), branch({ id: 'b2', name: 'Cabang Dua', code: 'CBG-2' })];
    state.branchesEnabled = undefined;
    state.report = undefined;
    state.paused = false;
    state.apiGrossRevenue.mockReset();
    state.apiBaseCost.mockReset();
    state.apiNetProfit.mockReset();
    state.apiExpenses.mockReset();
    state.exportType = undefined;
    state.exportReport.mockReset();
    state.buttons = [];
    state.selects = [];
    state.queries = [];
    hookState.call = 0;
    hookState.overrides = {};
    hookState.writes = [];
    hookState.capture = false;
});

describe('GrossRevenuePage branch column', () => {
    it('shows the Cabang column for an owner viewing all branches', () => {
        state.report = grossReport();

        const html = renderPage(<GrossRevenuePage />);

        expect(html).toContain('>Cabang</th>');
        expect(html).toContain('Cabang Satu');
        expect(state.branchesEnabled).toBe(true);
    });

    it('hides the Cabang column for an owner viewing a single branch', () => {
        state.report = grossReport();
        const applied = singleBranchApplied();

        const html = renderPage(<GrossRevenuePage />, { 0: applied, 1: applied });

        expect(html).not.toContain('>Cabang</th>');
        expect(html).not.toContain('>Cabang Satu</td>');
        expect(reportQuery().queryKey).toEqual(['report', 'gross-revenue', 'owner', applied]);
    });

    it('hides the Cabang column and branch filter for managers', () => {
        state.role = 'manager';
        state.report = grossReport();

        const html = renderPage(<GrossRevenuePage />);

        expect(html).toContain('Analitik Cabang');
        expect(html).not.toContain('>Cabang</th>');
        expect(html).not.toContain('Semua cabang');
        expect(state.branchesEnabled).toBe(false);
    });

    it('uses a dynamic colSpan on the empty payments table when the branch column is hidden', () => {
        state.report = grossReport({ payments: [], refunds: [] });
        const applied = singleBranchApplied();

        const html = renderPage(<GrossRevenuePage />, { 0: applied, 1: applied });

        expect(html).toContain('colSpan="5"');
        expect(html).not.toContain('colSpan="6"');
    });
});

describe('BaseCostPage HPP breakdown and branch column', () => {
    it('renders inhouse and outsource cards and the Cabang column for owner all', () => {
        state.report = baseCostReport();

        const html = renderPage(<BaseCostPage />);

        expect(html).toContain('Biaya Produksi Internal');
        expect(html).toContain('Biaya Makloon / Vendor');
        expect(html).toContain(formatMoney('300000.00'));
        expect(html).toContain(formatMoney('180000.00'));
        expect(html).toContain('>Cabang</th>');
        expect(html).toContain('Cabang Satu');
        expect(state.branchesEnabled).toBe(true);
    });

    it('hides the Cabang columns for an owner viewing a single branch', () => {
        state.report = baseCostReport();
        const applied = singleBranchApplied();

        const html = renderPage(<BaseCostPage />, { 0: applied, 1: applied });

        expect(html).not.toContain('>Cabang</th>');
        expect(html).not.toContain('>Cabang Satu</td>');
        expect(html).toContain('Biaya Produksi Internal');
        expect(html).toContain('Biaya Makloon / Vendor');
    });

    it('hides the Cabang columns and branch filter for managers', () => {
        state.role = 'manager';
        state.report = baseCostReport();

        const html = renderPage(<BaseCostPage />);

        expect(html).not.toContain('>Cabang</th>');
        expect(html).not.toContain('Semua cabang');
        expect(html).toContain('Biaya Produksi Internal');
        expect(html).toContain('Biaya Makloon / Vendor');
    });

    it('uses dynamic colSpan on empty tables when the branch column is hidden', () => {
        state.report = baseCostReport({ invoices: [], wasted_materials: [] });
        const applied = singleBranchApplied();

        const html = renderPage(<BaseCostPage />, { 0: applied, 1: applied });

        expect(html).toContain('colSpan="3"');
        expect(html).toContain('colSpan="4"');
    });
});

describe('NetProfitPage HPP reconciliation and branch columns', () => {
    it('renders HPP breakdown cards and Cabang columns for owner all', () => {
        state.report = netProfitReport();

        const html = renderPage(<NetProfitPage />);

        expect(html).toContain('Rincian HPP');
        expect(html).toContain('Invoice HPP');
        expect(html).toContain('Biaya Produksi Internal');
        expect(html).toContain('Biaya Makloon / Vendor');
        expect(html).toContain('Biaya Bahan Terbuang');
        expect(html).toContain(formatMoney('480000.00'));
        expect(html).toContain(formatMoney('300000.00'));
        expect(html).toContain(formatMoney('180000.00'));
        expect(html).toContain(formatMoney('50000.00'));
        expect(html).toContain('>Cabang</th>');
        expect(html).toContain('Cabang Satu');
        expect(state.branchesEnabled).toBe(true);
    });

    it('hides the Cabang columns for an owner viewing a single branch', () => {
        state.report = netProfitReport();
        const applied = singleBranchApplied();

        const html = renderPage(<NetProfitPage />, { 0: applied, 1: applied });

        expect(html).not.toContain('>Cabang</th>');
        expect(html).not.toContain('>Cabang Satu</td>');
        expect(html).toContain('Biaya Produksi Internal');
    });

    it('hides the Cabang columns and branch filter for managers', () => {
        state.role = 'manager';
        state.report = netProfitReport();

        const html = renderPage(<NetProfitPage />);

        expect(html).not.toContain('>Cabang</th>');
        expect(html).not.toContain('Semua cabang');
        expect(html).toContain('Biaya Makloon / Vendor');
        expect(html).toContain('Biaya Bahan Terbuang');
    });

    it('uses dynamic colSpan on empty tables when the branch column is hidden', () => {
        state.report = netProfitReport({
            invoices: [],
            wasted_materials: [],
            expenses: [],
        });
        const applied = singleBranchApplied();

        const html = renderPage(<NetProfitPage />, { 0: applied, 1: applied });

        expect(html).toContain('colSpan="5"');
        expect(html).toContain('colSpan="3"');
    });
});

describe('ExpensesPage categories, payment methods, branch column, and filters', () => {
    it('renders all category cards and payment method cards for owner all', () => {
        state.report = expenseReport();

        const html = renderPage(<ExpensesPage />);

        expect(html).toContain('Perlengkapan');
        expect(html).toContain('Pemasaran');
        expect(html).toContain('Sewa');
        expect(html).toContain('Gaji');
        expect(html).toContain(formatMoney('50000.00'));
        expect(html).toContain(formatMoney('75000.00'));
        expect(html).toContain(formatMoney('120000.00'));
        expect(html).toContain(formatMoney('110000.00'));

        expect(html).toContain('Rincian Metode Pembayaran');
        expect(html).toContain('Tunai');
        expect(html).toContain('Transfer');
        expect(html).toContain('QRIS');
        expect(html).toContain(formatMoney('305000.00'));
        expect(html).toContain(formatMoney('0.00'));

        expect(html).toContain('>Cabang</th>');
        expect(html).toContain('Cabang Satu');
        expect(state.branchesEnabled).toBe(true);
    });

    it('hides the Cabang column for owner single branch and manager', () => {
        state.report = expenseReport();
        const applied = singleBranchApplied();

        let html = renderPage(<ExpensesPage />, { 0: applied, 1: applied });
        expect(html).not.toContain('>Cabang</th>');
        expect(html).not.toContain('>Cabang Satu</td>');

        state.role = 'manager';
        html = renderPage(<ExpensesPage />);
        expect(html).not.toContain('>Cabang</th>');
        expect(html).not.toContain('Semua cabang');
        expect(state.branchesEnabled).toBe(false);
    });

    it('renders Kategori and Metode Pembayaran selects with all options', () => {
        state.report = expenseReport();

        const html = renderPage(<ExpensesPage />);

        const category = findSelect('Kategori');
        const method = findSelect('Metode Pembayaran');
        expect(nodeText(category.children)).toContain('Semua kategori');
        expect(nodeText(category.children)).toContain('Gaji');
        expect(nodeText(category.children)).toContain('Pemasaran');
        expect(nodeText(method.children)).toContain('Semua metode');
        expect(nodeText(method.children)).toContain('Tunai');
        expect(nodeText(method.children)).toContain('Transfer');
        expect(nodeText(method.children)).toContain('QRIS');
        expect(html).toContain('Semua kategori');
        expect(html).toContain('Semua metode');
    });

    it('updates category and payment method filter state', () => {
        state.report = expenseReport();

        renderPage(<ExpensesPage />);

        expect(
            captureWrites(() =>
                findSelect('Kategori').onChange?.({ target: { value: 'Marketing' } })
            )
        ).toEqual([[4, 'Marketing']]);
        expect(
            captureWrites(() =>
                findSelect('Kategori').onChange?.({ target: { value: '' } })
            )
        ).toEqual([[4, null]]);
        expect(
            captureWrites(() =>
                findSelect('Metode Pembayaran').onChange?.({ target: { value: 'Transfer' } })
            )
        ).toEqual([[5, 'Transfer']]);
        expect(
            captureWrites(() =>
                findSelect('Metode Pembayaran').onChange?.({ target: { value: '' } })
            )
        ).toEqual([[5, null]]);
    });

    it('sends active category and payment method filters to the query and export', async () => {
        state.report = expenseReport();
        const applied = {
            period: 'monthly' as const,
            start: '2026-12-01',
            end: '2026-12-31',
            branch: 'all',
        };

        renderPage(<ExpensesPage />, {
            0: applied,
            1: applied,
            4: 'Marketing',
            5: 'Transfer',
        });

        const expectedParams = {
            period: 'monthly',
            branch_id: 'all',
            start_date: '2026-12-01',
            end_date: '2026-12-31',
            category: 'Marketing',
            payment_method: 'Transfer',
        };

        expect(reportQuery().queryKey).toEqual([
            'report',
            'expenses',
            'owner',
            applied,
            'Marketing',
            'Transfer',
        ]);

        await reportQuery().queryFn();

        expect(state.apiExpenses).toHaveBeenCalledWith(expectedParams);

        findButton('Ekspor Excel').onClick?.();

        expect(state.exportType).toBe('expenses');
        expect(state.exportReport).toHaveBeenCalledWith('xlsx', expectedParams);
    });

    it('omits empty category and payment method filters from query and export', async () => {
        state.report = expenseReport();

        renderPage(<ExpensesPage />);

        const expectedParams = {
            period: 'daily',
            branch_id: 'all',
            start_date: today,
            end_date: today,
        };

        await reportQuery().queryFn();
        expect(state.apiExpenses).toHaveBeenCalledWith(expectedParams);

        findButton('Ekspor PDF').onClick?.();
        expect(state.exportReport).toHaveBeenCalledWith('pdf', expectedParams);
    });

    it('keeps voided badges, reasons, and actions after the polish', () => {
        state.report = expenseReport({
            expenses: [
                expense(),
                expense({
                    id: 'exp-voided',
                    description: 'Salah input',
                    voided_at: '2026-12-15T12:00:00Z',
                    void_reason: 'Salah input',
                    voided_by: { id: 'u1', name: 'Pemilik' },
                }),
            ],
        });

        const html = renderPage(<ExpensesPage />);

        expect(html).toContain('Dibatalkan');
        expect(html).toContain('Alasan: Salah input');
        expect(html).toContain('Dibatalkan oleh Pemilik');

        const batalkanButtons = html.match(/>Batalkan<\/button>/g) ?? [];
        expect(batalkanButtons).toHaveLength(1);
    });
});

describe('report pages paused queries', () => {
    it('renders the error retry state for a paused query without data and keeps cached data', () => {
        state.paused = true;

        const grossHtml = renderPage(<GrossRevenuePage />);

        expect(grossHtml).toContain('Kas diterima gagal dimuat');
        expect(grossHtml).toContain('Coba lagi');
        expect(grossHtml).not.toContain('Catatan Pembayaran');

        const baseCostHtml = renderPage(<BaseCostPage />);

        expect(baseCostHtml).toContain('Biaya dasar gagal dimuat');
        expect(baseCostHtml).toContain('Coba lagi');

        const netProfitHtml = renderPage(<NetProfitPage />);

        expect(netProfitHtml).toContain('Laba bersih gagal dimuat');
        expect(netProfitHtml).toContain('Coba lagi');

        const expensesHtml = renderPage(<ExpensesPage />);

        expect(expensesHtml).toContain('Pengeluaran gagal dimuat');
        expect(expensesHtml).toContain('Coba lagi');
        expect(expensesHtml).not.toContain('Total Pengeluaran');

        state.report = grossReport();
        const cachedHtml = renderPage(<GrossRevenuePage />);

        expect(cachedHtml).toContain('Catatan Pembayaran');
        expect(cachedHtml).not.toContain('Kas diterima gagal dimuat');
    });
});
