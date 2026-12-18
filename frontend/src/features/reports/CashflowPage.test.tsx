import type { ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import type { CashflowReport, Paginated } from '../../api/types';

const paginated = <T,>(data: T[], meta: Partial<Paginated<T>['meta']> = {}): Paginated<T> => ({
    data,
    links: { first: null, last: null, prev: null, next: null },
    meta: { current_page: 1, last_page: 1, per_page: 20, total: data.length, ...meta },
});
import { formatDateTime, todayIso } from '../../lib/dates';
import { formatMoney } from '../../lib/money';

type CapturedButton = {
    children?: ReactNode;
    onClick?: () => void;
    disabled?: boolean;
    loading?: boolean;
    'aria-pressed'?: boolean;
};

const state = vi.hoisted(() => ({
    role: 'owner' as 'owner' | 'manager',
    report: undefined as CashflowReport | undefined,
    loading: false,
    error: false,
    paused: false,
    refetch: vi.fn(),
    branchesEnabled: undefined as boolean | undefined,
    apiCashflow: vi.fn(),
    exportType: undefined as string | undefined,
    exportReport: vi.fn(),
    buttons: [] as CapturedButton[],
    queryOptions: null as null | {
        queryKey: readonly unknown[];
        queryFn: () => Promise<unknown>;
    },
    react: {
        call: 0,
        overrides: {} as Record<number, unknown>,
        writes: [] as Array<[number, unknown]>,
        capture: false,
    },
}));

vi.mock('react', async (importOriginal) => {
    const actual = await importOriginal<typeof import('react')>();

    return {
        ...actual,
        useState: (initial: unknown) => {
            const index = state.react.call++;
            const resolved =
                typeof initial === 'function' ? (initial as () => unknown)() : initial;
            const value = index in state.react.overrides ? state.react.overrides[index] : resolved;

            return [
                value,
                (next: unknown) => {
                    if (state.react.capture) {
                        state.react.writes.push([index, next]);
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
            branch: state.role === 'manager' ? { id: 'b1', name: 'Cabang Satu', code: null } : null,
        },
    }),
}));

vi.mock('../../hooks/useBranches', () => ({
    useBranches: (enabled?: boolean) => {
        state.branchesEnabled = enabled;

        return { data: { data: [] } };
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
            cashflow: (...args: unknown[]) => state.apiCashflow(...args),
        },
    },
}));

vi.mock('../../components/ui/Button', () => ({
    Button: (props: CapturedButton) => {
        state.buttons.push(props);

        return (
            <button
                type="button"
                disabled={Boolean(props.disabled) || Boolean(props.loading)}
                aria-pressed={props['aria-pressed']}
                onClick={props.onClick}
            >
                {props.children}
            </button>
        );
    },
}));

vi.mock('@tanstack/react-query', () => ({
    useQuery: (options: {
        queryKey: readonly unknown[];
        queryFn: () => Promise<unknown>;
    }) => {
        state.queryOptions = options;

        return {
            data: state.report,
            isLoading: state.loading,
            isError: state.error,
            isPaused: state.paused,
            isFetching: false,
            refetch: state.refetch,
        };
    },
}));

import { CashflowPage } from './CashflowPage';

const entries = [
    {
        date: '2026-12-15T09:30:00Z',
        branch_name: 'Cabang Satu',
        direction: 'in' as const,
        category: 'payment',
        reference: 'INV-2026-001',
        description: 'Budi Santoso',
        payment_method: 'Cash',
        amount: '200000.00',
    },
    {
        date: '2026-12-15T08:15:00Z',
        branch_name: 'Cabang Dua',
        direction: 'out' as const,
        category: 'refund',
        reference: 'INV-2026-002',
        description: 'Salah cetak',
        payment_method: 'Transfer',
        amount: '50000.00',
    },
    {
        date: '2026-12-15T07:45:00Z',
        branch_name: 'Cabang Satu',
        direction: 'out' as const,
        category: 'expense',
        reference: 'Supplies',
        description: 'Kertas struk',
        payment_method: 'Cash',
        amount: '25000.00',
    },
    {
        date: '2026-12-15T07:00:00Z',
        branch_name: 'Cabang Dua',
        direction: 'out' as const,
        category: 'purchase',
        reference: 'PO-001',
        description: 'Pemasok Kain',
        payment_method: 'Transfer',
        amount: '100000.00',
    },
    {
        date: '2026-12-14T16:00:00Z',
        branch_name: 'Cabang Satu',
        direction: 'out' as const,
        category: 'supplier_payment',
        reference: 'PO-002',
        description: 'Pelunasan pemasok',
        payment_method: 'QRIS',
        amount: '75000.00',
    },
];

function cashflowReport(overrides: Partial<CashflowReport> = {}): CashflowReport {
    return {
        total_in: '2000000.00',
        total_out: '1110000.00',
        net_cashflow: '890000.00',
        payments_total: '2000000.00',
        refunds_total: '111000.00',
        expenses_total: '222000.00',
        direct_purchases_total: '333000.00',
        supplier_payments_total: '444000.00',
        by_method: {
            Cash: {
                in: '1010000.00',
                out: '505000.00',
                net: '505000.00',
                refunds: '51250.00',
                expenses: '111250.00',
                purchases: '342500.00',
            },
            Transfer: {
                in: '705000.00',
                out: '405000.00',
                net: '300000.00',
                refunds: '40500.00',
                expenses: '62500.00',
                purchases: '302000.00',
            },
            QRIS: {
                in: '285000.00',
                out: '200000.00',
                net: '85000.00',
                refunds: '19250.00',
                expenses: '48250.00',
                purchases: '132500.00',
            },
        },
        entries: paginated(entries),
        ...overrides,
    };
}

function renderPage(overrides: Record<number, unknown> = {}): string {
    state.react.call = 0;
    state.react.overrides = overrides;
    state.react.writes = [];
    state.react.capture = false;
    state.buttons = [];

    return renderToStaticMarkup(<CashflowPage />);
}

function captureWrites(action: () => void): Array<[number, unknown]> {
    state.react.writes = [];
    state.react.capture = true;
    action();
    state.react.capture = false;

    return state.react.writes;
}

function clickButton(label: string): void {
    state.buttons.find((button) => button.children === label)?.onClick?.();
}

beforeEach(() => {
    state.role = 'owner';
    state.report = undefined;
    state.loading = false;
    state.error = false;
    state.paused = false;
    state.refetch.mockReset();
    state.branchesEnabled = undefined;
    state.apiCashflow.mockReset();
    state.apiCashflow.mockResolvedValue(cashflowReport());
    state.exportType = undefined;
    state.exportReport.mockReset();
    state.buttons = [];
    state.queryOptions = null;
    state.react.call = 0;
    state.react.overrides = {};
    state.react.writes = [];
    state.react.capture = false;
});

describe('CashflowPage', () => {
    it('renders the owner cashflow report with summary, methods, composition, and branch entries', async () => {
        state.report = cashflowReport();

        const html = renderPage();

        expect(html).toContain('Analitik Pemilik');
        expect(html).toContain('Laporan Arus Kas');
        expect(html).toContain('Harian');
        expect(html).toContain('Tanggal mulai');
        expect(html).toContain('Tanggal akhir');
        expect(html).toContain('Semua cabang');
        expect(html).toContain('>Cabang</th>');

        expect(html).toContain('Kas Masuk');
        expect(html).toContain('Kas Keluar');
        expect(html).toContain('Arus Kas Bersih');
        expect(html).toContain(formatMoney('2000000.00'));
        expect(html).toContain(formatMoney('1110000.00'));
        expect(html).toContain(formatMoney('890000.00'));

        expect(html).toContain('Metode');
        expect(html).toContain('Masuk');
        expect(html).toContain('Keluar');
        expect(html).toContain('Bersih');
        expect(html).toContain('Pengembalian Dana');
        expect(html).toContain('Pengeluaran');
        expect(html).toContain('Pembelian &amp; Pemasok');
        expect(html).toContain('Tunai');
        expect(html).toContain('Transfer');
        expect(html).toContain('QRIS');
        expect(html).toContain(formatMoney('1010000.00'));
        expect(html).toContain(formatMoney('505000.00'));
        expect(html).toContain(formatMoney('51250.00'));
        expect(html).toContain(formatMoney('111250.00'));
        expect(html).toContain(formatMoney('342500.00'));
        expect(html).toContain(formatMoney('705000.00'));
        expect(html).toContain(formatMoney('405000.00'));
        expect(html).toContain(formatMoney('300000.00'));
        expect(html).toContain(formatMoney('40500.00'));
        expect(html).toContain(formatMoney('62500.00'));
        expect(html).toContain(formatMoney('302000.00'));
        expect(html).toContain(formatMoney('285000.00'));
        expect(html).toContain(formatMoney('200000.00'));
        expect(html).toContain(formatMoney('85000.00'));
        expect(html).toContain(formatMoney('19250.00'));
        expect(html).toContain(formatMoney('48250.00'));
        expect(html).toContain(formatMoney('132500.00'));

        expect(html).toContain('Pengeluaran Operasional');
        expect(html).toContain('Pembelian Bahan &amp; Hutang Pemasok');
        expect(html).toContain(formatMoney('111000.00'));
        expect(html).toContain(formatMoney('222000.00'));
        expect(html).toContain(formatMoney('777000.00'));
        expect(html).toContain(formatMoney('333000.00'));
        expect(html).toContain(formatMoney('444000.00'));

        expect(html).toContain('Catatan Arus Kas');
        expect(html).toContain('Tanggal');
        expect(html).toContain('Arah');
        expect(html).toContain('Kategori');
        expect(html).toContain('Referensi');
        expect(html).toContain('Deskripsi');
        expect(html).toContain('Jumlah');
        expect(html).toContain(formatDateTime(entries[0]!.date));
        expect(html).toContain('Cabang Satu');
        expect(html).toContain('Cabang Dua');
        expect(html).toContain('Budi Santoso');
        expect(html).toContain('>Masuk<');
        expect(html).toContain('>Keluar<');
        expect(html).toContain('text-on-success-container');
        expect(html).toContain('text-on-error-container');
        expect(html).toContain('Pembayaran');
        expect(html).toContain('Pembelian Bahan');
        expect(html).toContain('Pembayaran Pemasok');
        expect(html).toContain('INV-2026-001');
        expect(html).toContain('Salah cetak');
        expect(html).toContain('Pelunasan pemasok');
        expect(html).toContain('Rp 75.000');
        expect(html).not.toContain('Menampilkan 500 entri terbaru');
        expect(html).not.toContain('Belum ada arus kas pada periode ini.');

        const today = todayIso();

        expect(state.branchesEnabled).toBe(true);
        expect(state.queryOptions?.queryKey).toEqual([
            'report',
            'cashflow',
            'owner',
            {
                period: 'daily',
                start: today,
                end: today,
                branch: 'all',
            },
            1,
        ]);

        await state.queryOptions?.queryFn();

        expect(state.apiCashflow).toHaveBeenCalledWith({
            period: 'daily',
            branch_id: 'all',
            start_date: today,
            end_date: today,
            entries_page: 1,
        });

        clickButton('Ekspor Excel');
        clickButton('Ekspor PDF');

        expect(state.exportType).toBe('cashflow');
        expect(state.exportReport).toHaveBeenNthCalledWith(1, 'xlsx', {
            period: 'daily',
            branch_id: 'all',
            start_date: today,
            end_date: today,
        });
        expect(state.exportReport).toHaveBeenNthCalledWith(2, 'pdf', {
            period: 'daily',
            branch_id: 'all',
            start_date: today,
            end_date: today,
        });
    });

    it('formats a negative net cashflow with formatMoney', () => {
        state.report = cashflowReport({
            total_out: '2250000.00',
            net_cashflow: '-250000.00',
            by_method: {
                ...cashflowReport().by_method,
                Cash: {
                    in: '1010000.00',
                    out: '1135000.00',
                    net: '-125000.00',
                    refunds: '51250.00',
                    expenses: '111250.00',
                    purchases: '342500.00',
                },
            },
        });

        const html = renderPage();

        expect(html).toContain(formatMoney('-250000.00'));
        expect(html).toContain('-Rp 250.000');
        expect(html).toContain('-Rp 125.000');
    });

    it('hides the branch column and branch filter for managers and omits branch_id', async () => {
        state.role = 'manager';
        state.report = cashflowReport();

        const html = renderPage();

        expect(html).toContain('Analitik Cabang');
        expect(html).not.toContain('>Cabang</th>');
        expect(html).not.toContain('Semua cabang');
        expect(html).not.toContain('Cabang Dua');
        expect(state.branchesEnabled).toBe(false);

        const today = todayIso();

        expect(state.queryOptions?.queryKey).toEqual([
            'report',
            'cashflow',
            'manager',
            {
                period: 'daily',
                start: today,
                end: today,
                branch: '',
            },
            1,
        ]);

        await state.queryOptions?.queryFn();

        expect(state.apiCashflow).toHaveBeenCalledWith({
            period: 'daily',
            start_date: today,
            end_date: today,
            entries_page: 1,
        });
        expect(state.apiCashflow.mock.calls[0]?.[0]).not.toHaveProperty('branch_id');

        clickButton('Ekspor Excel');

        expect(state.exportType).toBe('cashflow');
        expect(state.exportReport).toHaveBeenCalledWith('xlsx', {
            period: 'daily',
            start_date: today,
            end_date: today,
        });
        expect(state.exportReport.mock.calls[0]?.[1]).not.toHaveProperty('branch_id');
    });

    it('hides the branch column when the owner scopes the report to one branch', async () => {
        const today = todayIso();
        state.report = cashflowReport();

        const html = renderPage({
            1: {
                period: 'daily',
                start: today,
                end: today,
                branch: 'b1',
            },
        });

        expect(html).not.toContain('>Cabang</th>');
        expect(html).not.toContain('Cabang Dua');
        expect(state.queryOptions?.queryKey).toEqual([
            'report',
            'cashflow',
            'owner',
            {
                period: 'daily',
                start: today,
                end: today,
                branch: 'b1',
            },
            1,
        ]);

        await state.queryOptions?.queryFn();

        expect(state.apiCashflow).toHaveBeenCalledWith({
            period: 'daily',
            branch_id: 'b1',
            start_date: today,
            end_date: today,
            entries_page: 1,
        });

        clickButton('Ekspor Excel');

        expect(state.exportReport).toHaveBeenCalledWith('xlsx', {
            period: 'daily',
            branch_id: 'b1',
            start_date: today,
            end_date: today,
        });
    });

    it('shows no truncation warning and the Indonesian empty state', () => {
        state.report = cashflowReport({
            entries: paginated([]),
        });

        expect(state.report).not.toHaveProperty('truncated');

        const html = renderPage();

        expect(html).not.toContain(
            'Menampilkan 500 entri terbaru. Gunakan ekspor Excel untuk seluruh data.'
        );
        expect(html).toContain('Belum ada arus kas pada periode ini.');
        expect(html).toContain('colSpan="8"');

        state.role = 'manager';
        const managerHtml = renderPage();

        expect(managerHtml).toContain('Belum ada arus kas pada periode ini.');
        expect(managerHtml).toContain('colSpan="7"');
        expect(managerHtml).not.toContain('colSpan="8"');
    });

    it('sends entries_page, renders Pagination from entries meta, keeps totals page-independent, and resets on Apply', async () => {
        state.report = cashflowReport({
            entries: paginated(entries, { current_page: 2, last_page: 3, per_page: 20, total: 45 }),
        });

        const html = renderPage({ 2: 2 });

        expect(html).toContain('Menampilkan 21–40 dari 45');
        expect(html).toContain(formatMoney('2000000.00'));
        expect(html).not.toContain('Menampilkan 500 entri terbaru');

        await state.queryOptions?.queryFn();

        expect(state.apiCashflow).toHaveBeenCalledWith(expect.objectContaining({ entries_page: 2 }));
        expect(state.queryOptions?.queryKey).toEqual([
            'report',
            'cashflow',
            'owner',
            expect.objectContaining({ period: 'daily' }),
            2,
        ]);

        const firstPageHtml = renderPage({ 2: 1 });
        expect(firstPageHtml).toContain(formatMoney('2000000.00'));
        expect(firstPageHtml).toContain(formatMoney('890000.00'));

        renderPage({ 2: 2 });
        expect(captureWrites(() => clickButton('Terapkan'))).toEqual(
            expect.arrayContaining([[2, 1]])
        );

        clickButton('Ekspor Excel');
        expect(state.exportReport.mock.calls[0]?.[1]).not.toHaveProperty('entries_page');
    });

    it('shows loading and error retry states', () => {
        state.loading = true;
        const loadingHtml = renderPage();

        expect(loadingHtml).toContain('role="status"');
        expect(loadingHtml).toContain('Memuat');

        state.loading = false;
        state.error = true;
        const errorHtml = renderPage();

        expect(errorHtml).toContain('Arus kas gagal dimuat');
        expect(errorHtml).toContain('Periksa koneksi lalu coba lagi.');
        expect(errorHtml).toContain('Coba lagi');
    });

    it('renders the error retry state for a paused query without data and keeps cached data', () => {
        state.paused = true;

        const pausedHtml = renderPage();

        expect(pausedHtml).toContain('Arus kas gagal dimuat');
        expect(pausedHtml).toContain('Coba lagi');
        expect(pausedHtml).not.toContain('Arus Kas per Metode');

        state.report = cashflowReport();
        const cachedHtml = renderPage();

        expect(cachedHtml).toContain('Arus Kas per Metode');
        expect(cachedHtml).not.toContain('Arus kas gagal dimuat');
    });
});
