import type { ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import type {
    Branch,
    ReceivablesAgingBucketKey,
    ReceivablesAgingCustomer,
    ReceivablesAgingInvoice,
    ReceivablesAgingReport,
} from '../../api/types';
import { formatDate } from '../../lib/dates';
import { formatMoney } from '../../lib/money';
import { buildWhatsAppUrl, waPaymentReminderMessage } from '../../lib/whatsapp';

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
    className?: string;
    'aria-label'?: string;
    'aria-pressed'?: boolean;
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
    report: undefined as ReceivablesAgingReport | undefined,
    loading: false,
    error: false,
    paused: false,
    refetch: vi.fn(),
    apiReceivablesAging: vi.fn(),
    exportType: undefined as string | undefined,
    exportReport: vi.fn(),
    buttons: [] as CapturedButtonProps[],
    queryOptions: null as QueryConfig | null,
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
            branch: state.role === 'manager' ? { id: 'b1', name: 'Cabang Satu', code: null } : null,
        },
    }),
}));

vi.mock('../../hooks/useBranches', () => ({
    useBranches: (enabled?: boolean) => {
        state.branchesEnabled = enabled;

        return { data: { data: state.branches } };
    },
}));

vi.mock('../../hooks/useDebouncedValue', () => ({
    useDebouncedValue: (value: string) => value,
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
            receivablesAging: (...args: unknown[]) => state.apiReceivablesAging(...args),
        },
    },
}));

vi.mock('@tanstack/react-query', () => ({
    useQuery: (options: QueryConfig) => {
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

vi.mock('../../components/ui/Button', () => ({
    Button: (props: CapturedButtonProps) => {
        state.buttons.push(props);

        return (
            <button
                type="button"
                aria-label={props['aria-label']}
                aria-pressed={props['aria-pressed']}
                disabled={Boolean(props.disabled || props.loading)}
                onClick={props.onClick}
            >
                {props.children}
            </button>
        );
    },
}));

import {
    ReceivablesAgingPage,
    receivablesAgingFilterParams,
} from './ReceivablesAgingPage';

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

const customer = (
    overrides: Partial<ReceivablesAgingCustomer> = {}
): ReceivablesAgingCustomer => ({
    customer_id: 'cust-1',
    customer_name: 'Budi Santoso',
    customer_phone: '0812-3456-7890',
    customer_type: 'Reseller',
    invoice_count: 2,
    overdue_count: 1,
    total_receivable: '600000.00',
    oldest_invoice_date: '2026-10-01',
    ...overrides,
});

const invoice = (
    overrides: Partial<ReceivablesAgingInvoice> = {}
): ReceivablesAgingInvoice => ({
    id: 'inv-1',
    invoice_number: 'INV-2026-001',
    branch_id: 'b1',
    branch_name: 'Cabang Satu',
    customer_id: 'cust-1',
    customer_name: 'Budi Santoso',
    customer_phone: '0812-3456-7890',
    created_date: '2026-11-01',
    deadline: '2026-11-15',
    age_days: 45,
    bucket: '31_60',
    is_overdue: true,
    status: 0,
    grand_total: '600000.00',
    dp_amount: '0.00',
    accounts_receivable: '600000.00',
    follow_up: true,
    branch_payment_info: 'Transfer BCA 123 a.n. Alja',
    ...overrides,
});

function bucketSummary(
    overrides: Partial<Record<ReceivablesAgingBucketKey, { count: number; total: string }>> = {}
) {
    return {
        '0_7': { count: 1, total: '100000.00' },
        '8_30': { count: 2, total: '250000.00' },
        '31_60': { count: 1, total: '400000.00' },
        'over_60': { count: 1, total: '500000.00' },
        ...overrides,
    };
}

function receivablesReport(
    overrides: Partial<ReceivablesAgingReport> = {}
): ReceivablesAgingReport {
    return {
        as_of: '2026-12-16',
        summary: {
            total_receivable: '1250000.00',
            invoice_count: 5,
            overdue_count: 2,
            overdue_total: '650000.00',
            buckets: bucketSummary(),
        },
        by_customer: [
            customer(),
            customer({
                customer_id: 'cust-2',
                customer_name: 'Siti Aminah',
                customer_phone: null,
                customer_type: null,
                invoice_count: 1,
                overdue_count: 0,
                total_receivable: '250000.00',
                oldest_invoice_date: '2026-11-20',
            }),
        ],
        invoices: {
            data: [
                invoice(),
                invoice({
                    id: 'inv-2',
                    invoice_number: 'INV-2026-002',
                    branch_id: 'b2',
                    branch_name: 'Cabang Dua',
                    customer_id: 'cust-2',
                    customer_name: 'Siti Aminah',
                    customer_phone: null,
                    created_date: '2026-11-20',
                    deadline: null,
                    age_days: 26,
                    bucket: '8_30',
                    is_overdue: false,
                    status: 1,
                    grand_total: '350000.00',
                    dp_amount: '100000.00',
                    accounts_receivable: '250000.00',
                    follow_up: false,
                    branch_payment_info: null,
                }),
            ],
            links: { first: null, last: null, prev: null, next: null },
            meta: { current_page: 1, last_page: 3, per_page: 20, total: 45 },
        },
        ...overrides,
    };
}

function renderPage(overrides: Record<number, unknown> = {}): string {
    hookState.call = 0;
    hookState.overrides = overrides;
    hookState.writes = [];
    hookState.capture = false;
    state.buttons = [];
    state.queryOptions = null;

    return renderToStaticMarkup(<ReceivablesAgingPage />);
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

function findButtonByAriaLabel(label: string): CapturedButtonProps {
    const button = state.buttons.find((item) => item['aria-label'] === label);
    expect(button, `button ${label}`).toBeDefined();

    return button!;
}

beforeEach(() => {
    state.role = 'owner';
    state.branches = [
        branch(),
        branch({ id: 'b2', name: 'Cabang Dua', code: 'CBG-2' }),
    ];
    state.branchesEnabled = undefined;
    state.report = undefined;
    state.loading = false;
    state.error = false;
    state.paused = false;
    state.refetch.mockReset();
    state.apiReceivablesAging.mockReset();
    state.apiReceivablesAging.mockResolvedValue(receivablesReport());
    state.exportType = undefined;
    state.exportReport.mockReset();
    state.buttons = [];
    state.queryOptions = null;
    hookState.call = 0;
    hookState.overrides = {};
    hookState.writes = [];
    hookState.capture = false;
});

describe('ReceivablesAgingPage', () => {
    it('renders the owner report with summary cards, top debtors, invoice table, branch column, and WhatsApp reminder', async () => {
        state.report = receivablesReport();

        const html = renderPage();

        expect(html).toContain('Analitik Pemilik');
        expect(html).toContain('Aging Piutang');
        expect(html).not.toContain('Tanggal mulai');
        expect(html).not.toContain('Tanggal akhir');
        expect(html).not.toContain('Harian');
        expect(html).toContain('Semua cabang');
        expect(html).toContain('Cabang Dua');
        expect(html).toContain('>Cari<kbd');
        expect(html).toContain('data-shortcut-search="true"');
        expect(html).toContain('Cari invoice atau pelanggan');
        expect(html).toContain('>Bucket</label>');
        expect(html).toContain('Semua bucket');
        expect(html).not.toContain('Pelanggan: Budi Santoso');

        expect(html).toContain('0–7 Hari');
        expect(html).toContain('8–30 Hari');
        expect(html).toContain('31–60 Hari');
        expect(html).toContain('60 Hari');
        expect(html).toContain('1 invoice');
        expect(html).toContain('2 invoice');
        expect(html).toContain(formatMoney('100000.00'));
        expect(html).toContain(formatMoney('250000.00'));
        expect(html).toContain(formatMoney('400000.00'));
        expect(html).toContain(formatMoney('500000.00'));
        expect(html).toContain('Lewat Tenggat');
        expect(html).toContain(formatMoney('650000.00'));
        expect(html).toContain(formatDate('2026-12-16'));

        expect(html).toContain('Pelanggan Teratas');
        expect(html).toContain('>Pelanggan</th>');
        expect(html).toContain('>Telepon</th>');
        expect(html).toContain('>Tipe</th>');
        expect(html).toContain('>Total Piutang</th>');
        expect(html).toContain('>Invoice Tertua</th>');
        expect(html).toContain('Budi Santoso');
        expect(html).toContain('0812-3456-7890');
        expect(html).toContain('Reseller');
        expect(html).toContain('Siti Aminah');
        expect(html).toContain(formatMoney('600000.00'));
        expect(html).toContain(formatDate('2026-10-01'));
        expect(html).toContain(formatDate('2026-11-20'));

        expect(html).toContain('>Invoice</th>');
        expect(html).toContain('>Cabang</th>');
        expect(html).toContain('>Jatuh Tempo</th>');
        expect(html).toContain('>Umur (Hari)</th>');
        expect(html).toContain('>Status</th>');
        expect(html).toContain('>Sisa Piutang</th>');
        expect(html).toContain('>Tindak Lanjut</th>');
        expect(html).toContain('>Aksi</th>');
        expect(html).toMatch(/<th[^>]*class="(?=[^"]*w-px)(?=[^"]*whitespace-nowrap)(?=[^"]*text-right)[^"]*"[^>]*>Aksi<\/th>/);
        expect(html).toMatch(/<td[^>]*class="(?=[^"]*w-px)(?=[^"]*whitespace-nowrap)(?=[^"]*text-right)[^"]*"[^>]*>\s*<div class="flex flex-nowrap/);
        expect(html).toContain('INV-2026-001');
        expect(html).toContain('INV-2026-002');
        expect(html).toContain('Cabang Satu');
        expect(html).toContain(formatDate('2026-11-01'));
        expect(html).toContain(formatDate('2026-11-15'));
        expect(html).toContain('>45</td>');
        expect(html).toContain('>26</td>');
        expect(html).toContain('31–60 Hari');
        expect(html).toContain('8–30 Hari');
        expect(html).toContain('Belum Lunas');
        expect(html).toContain('>DP</span>');
        expect(html).toContain('>Sudah</span>');
        expect(html).toContain('text-on-error-container');
        expect(html).toContain('aria-label="Pengingat Pembayaran"');
        expect(html).toContain('Pengingat Pembayaran');

        const expectedUrl = buildWhatsAppUrl(
            '0812-3456-7890',
            waPaymentReminderMessage({
                invoiceNumber: 'INV-2026-001',
                customerName: 'Budi Santoso',
                accountsReceivable: '600000.00',
                paymentInfo: 'Transfer BCA 123 a.n. Alja',
            })
        );

        expect(expectedUrl).not.toBeNull();
        expect(expectedUrl).toContain('https://wa.me/6281234567890');
        expect(html).toContain(expectedUrl!);
        expect(html).not.toContain('https://wa.me/081234567890');

        expect(html).toContain('aria-label="Halaman berikutnya"');
        expect(html).toContain('Menampilkan 1–20 dari 45');

        expect(state.branchesEnabled).toBe(true);
        expect(state.queryOptions?.queryKey).toEqual([
            'report',
            'receivables-aging',
            'owner',
            { branch_id: 'all' },
            1,
        ]);

        await state.queryOptions?.queryFn();

        expect(state.apiReceivablesAging).toHaveBeenCalledWith({
            branch_id: 'all',
            page: 1,
        });
        expect(state.apiReceivablesAging.mock.calls[0]?.[0]).not.toHaveProperty('overdue_only');

        findButton('Ekspor Excel').onClick?.();

        expect(state.exportType).toBe('receivables-aging');
        expect(state.exportReport).toHaveBeenCalledWith('xlsx', { branch_id: 'all' });
        expect(state.exportReport.mock.calls[0]?.[1]).not.toHaveProperty('overdue_only');
        expect(state.exportReport.mock.calls[0]?.[1]).not.toHaveProperty('start_date');
        expect(state.exportReport.mock.calls[0]?.[1]).not.toHaveProperty('end_date');
    });

    it('hides the branch filter and Cabang column for managers and omits branch_id', async () => {
        state.role = 'manager';
        state.report = receivablesReport();

        const html = renderPage();

        expect(html).toContain('Analitik Cabang');
        expect(html).not.toContain('>Cabang</th>');
        expect(html).not.toContain('Semua cabang');
        expect(html).not.toContain('Cabang Satu');
        expect(state.branchesEnabled).toBe(false);
        expect(state.queryOptions?.queryKey).toEqual([
            'report',
            'receivables-aging',
            'manager',
            {},
            1,
        ]);

        await state.queryOptions?.queryFn();

        expect(state.apiReceivablesAging).toHaveBeenCalledWith({ page: 1 });
        expect(state.apiReceivablesAging.mock.calls[0]?.[0]).not.toHaveProperty('branch_id');

        findButton('Ekspor Excel').onClick?.();

        expect(state.exportReport).toHaveBeenCalledWith('xlsx', {});
        expect(state.exportReport.mock.calls[0]?.[1]).not.toHaveProperty('branch_id');
        expect(state.exportReport.mock.calls[0]?.[1]).not.toHaveProperty('start_date');
        expect(state.exportReport.mock.calls[0]?.[1]).not.toHaveProperty('end_date');
    });

    it('hides the Cabang column for an owner scoped to one branch and passes the branch filter', async () => {
        state.report = receivablesReport();

        const html = renderPage({ 1: 'b1' });

        expect(html).not.toContain('>Cabang</th>');
        expect(state.queryOptions?.queryKey).toEqual([
            'report',
            'receivables-aging',
            'owner',
            { branch_id: 'b1' },
            1,
        ]);

        await state.queryOptions?.queryFn();

        expect(state.apiReceivablesAging).toHaveBeenCalledWith({
            branch_id: 'b1',
            page: 1,
        });

        findButton('Ekspor Excel').onClick?.();

        expect(state.exportReport).toHaveBeenCalledWith('xlsx', { branch_id: 'b1' });
    });

    it('toggles bucket cards and the overdue filter and resets paging', () => {
        state.report = receivablesReport();

        renderPage();

        const bucketButton = findButtonByAriaLabel('Filter 0–7 Hari');

        expect(bucketButton['aria-pressed']).toBe(false);
        expect(captureWrites(() => bucketButton.onClick?.())).toEqual([
            [3, '0_7'],
            [6, 1],
        ]);

        renderPage({ 3: '0_7' });

        const activeBucketButton = findButtonByAriaLabel('Filter 0–7 Hari');

        expect(activeBucketButton['aria-pressed']).toBe(true);
        expect(captureWrites(() => activeBucketButton.onClick?.())).toEqual([
            [3, null],
            [6, 1],
        ]);

        renderPage();

        expect(captureWrites(() => findButton('Lewat Tenggat').onClick?.())).toEqual([
            [4, true],
            [6, 1],
        ]);

        renderPage({ 4: true });

        expect(captureWrites(() => findButtonByAriaLabel('Filter Lewat Tenggat').onClick?.())).toEqual([
            [4, false],
            [6, 1],
        ]);
    });

    it('selects a debtor from the top debtors table, shows the debtor chip, and clears it', () => {
        state.report = receivablesReport();

        renderPage();

        const debtorButton = findButtonByAriaLabel('Filter pelanggan Budi Santoso');

        expect(captureWrites(() => debtorButton.onClick?.())).toEqual([
            [5, { id: 'cust-1', name: 'Budi Santoso' }],
            [6, 1],
        ]);

        let html = renderPage({
            5: { id: 'cust-1', name: 'Budi Santoso' },
        });

        expect(html).toContain('Pelanggan: Budi Santoso');

        const clearButton = findButtonByAriaLabel('Hapus filter pelanggan');

        expect(captureWrites(() => clearButton.onClick?.())).toEqual([
            [5, null],
            [6, 1],
        ]);

        html = renderPage();
        expect(html).not.toContain('Pelanggan: Budi Santoso');
    });

    it('passes active filters to the query and export without dates and includes the page in the cache key', async () => {
        state.report = receivablesReport();

        const html = renderPage({
            1: 'all',
            2: '  budi  ',
            3: '8_30',
            4: true,
            5: { id: 'cust-1', name: 'Budi Santoso' },
            6: 2,
        });

        expect(html).toContain('Pelanggan: Budi Santoso');
        expect(html).toContain('aria-label="Hapus filter pelanggan"');

        const expectedParams = {
            branch_id: 'all',
            bucket: '8_30',
            overdue_only: 1,
            customer_id: 'cust-1',
            search: 'budi',
        };

        expect(state.queryOptions?.queryKey).toEqual([
            'report',
            'receivables-aging',
            'owner',
            expectedParams,
            2,
        ]);

        await state.queryOptions?.queryFn();

        expect(state.apiReceivablesAging).toHaveBeenCalledWith({
            ...expectedParams,
            page: 2,
        });

        findButton('Ekspor PDF').onClick?.();

        expect(state.exportReport).toHaveBeenCalledWith('pdf', expectedParams);
        expect(state.exportReport.mock.calls[0]?.[1]).not.toHaveProperty('start_date');
        expect(state.exportReport.mock.calls[0]?.[1]).not.toHaveProperty('end_date');
        expect(state.exportReport.mock.calls[0]?.[1]).not.toHaveProperty('period');
        expect(state.exportReport.mock.calls[0]?.[1]).not.toHaveProperty('page');
    });

    it('maps filter state to API params including role branch scoping and trimming', () => {
        expect(
            receivablesAgingFilterParams(
                {
                    branch: 'b2',
                    bucket: '31_60',
                    overdueOnly: true,
                    customerId: 'cust-1',
                    search: '  Siti  ',
                },
                true
            )
        ).toEqual({
            branch_id: 'b2',
            bucket: '31_60',
            overdue_only: 1,
            customer_id: 'cust-1',
            search: 'Siti',
        });

        expect(
            receivablesAgingFilterParams(
                {
                    branch: '',
                    bucket: null,
                    overdueOnly: false,
                    customerId: null,
                    search: '   ',
                },
                true
            )
        ).toEqual({ branch_id: 'all' });

        expect(
            receivablesAgingFilterParams(
                {
                    branch: 'b2',
                    bucket: null,
                    overdueOnly: false,
                    customerId: null,
                    search: '',
                },
                false
            )
        ).toEqual({});
    });

    it('omits the WhatsApp reminder when the phone number is null or invalid', () => {
        state.report = receivablesReport({
            invoices: {
                data: [
                    invoice({ customer_phone: null }),
                    invoice({
                        id: 'inv-2',
                        invoice_number: 'INV-2026-002',
                        customer_phone: 'abc',
                    }),
                ],
                links: { first: null, last: null, prev: null, next: null },
                meta: { current_page: 1, last_page: 1, per_page: 20, total: 2 },
            },
        });

        const html = renderPage();

        expect(html).not.toContain('wa.me');
        expect(html).not.toContain('Pengingat Pembayaran');
    });

    it('paginates using meta', () => {
        state.report = receivablesReport();

        renderPage();

        const nextButton = findButtonByAriaLabel('Halaman berikutnya');

        expect(captureWrites(() => nextButton.onClick?.())).toEqual([[6, 2]]);
    });

    it('shows Indonesian empty states', () => {
        state.report = receivablesReport({
            summary: {
                total_receivable: '0.00',
                invoice_count: 0,
                overdue_count: 0,
                overdue_total: '0.00',
                buckets: bucketSummary({
                    '0_7': { count: 0, total: '0.00' },
                    '8_30': { count: 0, total: '0.00' },
                    '31_60': { count: 0, total: '0.00' },
                    over_60: { count: 0, total: '0.00' },
                }),
            },
            by_customer: [],
            invoices: {
                data: [],
                links: { first: null, last: null, prev: null, next: null },
                meta: { current_page: 1, last_page: 1, per_page: 20, total: 0 },
            },
        });

        const html = renderPage();

        expect(html).toContain('Belum ada piutang pelanggan.');
        expect(html).toContain('Belum ada invoice belum lunas.');
        expect(html).toContain(formatMoney('0.00'));
    });

    it('shows loading and error retry states', () => {
        state.loading = true;
        let html = renderPage();

        expect(html).toContain('role="status"');
        expect(html).toContain('Memuat');

        state.loading = false;
        state.error = true;

        html = renderPage();

        expect(html).toContain('Aging piutang gagal dimuat');
        expect(html).toContain('Periksa koneksi lalu coba lagi.');
        expect(html).toContain('Coba lagi');

        captureWrites(() => findButton('Coba lagi').onClick?.());

        expect(state.refetch).toHaveBeenCalled();
    });

    it('renders the error retry state for a paused query without data and keeps cached data', () => {
        state.paused = true;

        const pausedHtml = renderPage();

        expect(pausedHtml).toContain('Aging piutang gagal dimuat');
        expect(pausedHtml).toContain('Coba lagi');
        expect(pausedHtml).not.toContain('Ringkasan Umur Piutang');

        state.report = receivablesReport();
        const cachedHtml = renderPage();

        expect(cachedHtml).toContain('Ringkasan Umur Piutang');
        expect(cachedHtml).not.toContain('Aging piutang gagal dimuat');
    });
});
