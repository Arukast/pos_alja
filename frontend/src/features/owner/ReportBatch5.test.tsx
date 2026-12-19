import { renderToStaticMarkup } from 'react-dom/server';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import type { GrossRevenueReport, NetProfitReport, Paginated } from '../../api/types';

const paginated = <T,>(data: T[], meta: Partial<Paginated<T>['meta']> = {}): Paginated<T> => ({
    data,
    links: { first: null, last: null, prev: null, next: null },
    meta: { current_page: 1, last_page: 1, per_page: 20, total: data.length, ...meta },
});
import { formatDate } from '../../lib/dates';

const state = vi.hoisted(() => ({
    report: undefined as GrossRevenueReport | NetProfitReport | undefined,
}));

vi.mock('../../auth/useAuth', () => ({
    useAuth: () => ({
        user: { id: 'u1', name: 'Pemilik', role: 'owner', branch: null },
    }),
}));

vi.mock('../../hooks/useBranches', () => ({
    useBranches: () => ({ data: { data: [] } }),
}));

vi.mock('../../api/queries', () => ({
    api: {
        report: {
            grossRevenue: vi.fn(),
            netProfit: vi.fn(),
            exportReport: vi.fn(),
        },
    },
}));

vi.mock('@tanstack/react-query', () => ({
    useQuery: () => ({
        data: state.report,
        isLoading: false,
        isError: false,
        isFetching: false,
        refetch: vi.fn(),
    }),
}));

import { GrossRevenuePage } from './GrossRevenuePage';
import { NetProfitPage } from './NetProfitPage';

const refund = {
    id: 'rf-1',
    invoice_number: 'INV-2026-001',
    customer_name: 'Budi Santoso',
    branch_name: 'Cabang Satu',
    refund_method: 'Cash',
    amount: '75000.00',
    reason: 'Salah cetak',
    refunded_at: '2026-12-15T10:00:00Z',
};

const grossReport = (
    overrides: Partial<GrossRevenueReport> = {}
): GrossRevenueReport => ({
    grand_total: '500000.00',
    cash_total: '300000.00',
    transfer_total: '150000.00',
    qris_total: '50000.00',
    refunds_total: '75000.00',
    payments: paginated([
        {
            id: 'pay-1',
            invoice_number: 'INV-2026-001',
            customer_name: 'Budi Santoso',
            branch_name: 'Cabang Satu',
            payment_method: 'Cash',
            amount: '300000.00',
            created_at: '2026-12-15T09:00:00Z',
        },
    ]),
    refunds: paginated([refund]),
    ...overrides,
});

const netProfitReport = (
    overrides: Partial<NetProfitReport> = {}
): NetProfitReport => ({
    net_profit: '250000.00',
    revenue: '1000000.00',
    cash_collected: '600000.00',
    refunds_total: '150000.00',
    total_hpp: '400000.00',
    invoice_cost_total: '400000.00',
    wasted_cost_total: '0.00',
    outsource_cost_total: '0.00',
    inhouse_cost_total: '400000.00',
    expenses_total: '100000.00',
    margin_rate: 25,
    invoices: paginated([]),
    wasted_materials: paginated([]),
    expenses: paginated([]),
    ...overrides,
});

function renderGross(): string {
    return renderToStaticMarkup(<GrossRevenuePage />);
}

function renderNet(): string {
    return renderToStaticMarkup(<NetProfitPage />);
}

beforeEach(() => {
    state.report = undefined;
});

describe('GrossRevenuePage refunds', () => {
    it('renders Pengembalian Dana total and Catatan Pengembalian Dana rows', () => {
        state.report = grossReport();

        const html = renderGross();

        expect(html).toContain('Pengembalian Dana');
        expect(html).toContain('Rp 75.000');
        expect(html).toContain('Catatan Pengembalian Dana');
        expect(html).toContain('Alasan');
        expect(html).toContain('INV-2026-001');
        expect(html).toContain('Budi Santoso');
        expect(html).toContain('Cabang Satu');
        expect(html).toContain('Tunai');
        expect(html).toContain('Salah cetak');
        expect(html).toContain(formatDate(refund.refunded_at));
    });

    it('formats negative totals without crashing', () => {
        state.report = grossReport({
            grand_total: '-50000.00',
            cash_total: '-50000.00',
            transfer_total: '0.00',
            qris_total: '0.00',
            refunds_total: '-75000.00',
        });

        const html = renderGross();

        expect(html).toContain('-Rp 50.000');
        expect(html).toContain('-Rp 75.000');
    });

    it('omits the refund stat and table when refunds_total is absent and refunds meta total is 0', () => {
        const legacy = grossReport({
            refunds: paginated([], { current_page: 1, last_page: 1, per_page: 20, total: 0 }),
        });
        delete legacy.refunds_total;
        state.report = legacy;

        const html = renderGross();

        expect(html).not.toContain('Pengembalian Dana');
        expect(html).not.toContain('Catatan Pengembalian Dana');
        expect(html).toContain('Catatan Pembayaran');
    });

    it('hides only the refunds table card when refunds.meta.total is 0', () => {
        state.report = grossReport({
            refunds_total: '0.00',
            refunds: paginated([], { current_page: 1, last_page: 1, per_page: 20, total: 0 }),
        });

        const html = renderGross();

        expect(html).not.toContain('Catatan Pengembalian Dana');
        expect(html).toContain('Catatan Pembayaran');
    });
});

describe('NetProfitPage refunds', () => {
    it('renders Pengembalian Dana total and the net cash hint', () => {
        state.report = netProfitReport();

        const html = renderNet();

        expect(html).toContain('Pengembalian Dana');
        expect(html).toContain('Rp 150.000');
        expect(html).toContain('Kas diterima bersih setelah pengembalian dana');
    });

    it('formats negative totals without crashing', () => {
        state.report = netProfitReport({
            net_profit: '-250000.00',
            cash_collected: '-50000.00',
            refunds_total: '-150000.00',
        });

        const html = renderNet();

        expect(html).toContain('-Rp 250.000');
        expect(html).toContain('-Rp 50.000');
        expect(html).toContain('-Rp 150.000');
    });

    it('omits the refund card and keeps the original cash hint when refunds_total is absent', () => {
        const legacy = netProfitReport();
        delete legacy.refunds_total;
        state.report = legacy;

        const html = renderNet();

        expect(html).not.toContain('Pengembalian Dana');
        expect(html).toContain('Pembayaran yang diterima pada periode ini');
    });
});
