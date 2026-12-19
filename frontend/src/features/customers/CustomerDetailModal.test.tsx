import type { ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import type { Customer, CustomerSummaryResponse, Invoice, ReceiptSettings } from '../../api/types';
import { formatDate } from '../../lib/dates';
import { formatMoney } from '../../lib/money';
import { buildWhatsAppUrl, waPaymentReminderMessage } from '../../lib/whatsapp';

type CapturedButton = {
    children?: ReactNode;
    onClick?: () => void;
    disabled?: boolean;
    loading?: boolean;
};

type QueryConfig = {
    queryKey: readonly unknown[];
    queryFn: () => Promise<unknown>;
    enabled?: boolean;
};

type QueryResult = {
    data?: CustomerSummaryResponse;
    isLoading: boolean;
    isError: boolean;
    refetch: () => void;
};

type PaginationProps = {
    page: number;
    lastPage: number;
    total?: number;
    perPage?: number;
    onPageChange: (page: number) => void;
};

const state = vi.hoisted(() => ({
    queryConfig: null as QueryConfig | null,
    queryResult: {
        data: undefined,
        isLoading: false,
        isError: false,
        refetch: () => undefined,
    } as QueryResult,
    buttons: [] as CapturedButton[],
    pagination: null as PaginationProps | null,
    react: {
        call: 0,
        overrides: {} as Record<number, unknown>,
        writes: new Map<number, unknown>(),
    },
    auth: {
        user: { id: 'u1', role: 'owner', branch: { id: 'b1' } } as {
            id: string;
            role: string;
            branch: { id: string } | null;
        },
    },
    api: {
        customerSummary: vi.fn(),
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
    useQuery: (config: QueryConfig) => {
        state.queryConfig = config;

        return state.queryResult;
    },
}));

vi.mock('../../api/queries', () => ({
    api: state.api,
}));

vi.mock('../../auth/useAuth', () => ({
    useAuth: () => ({ user: state.auth.user }),
}));

vi.mock('../../components/ui/Button', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../../components/ui/Button')>();

    return {
        ...actual,
        Button: (props: CapturedButton) => {
            state.buttons.push(props);

            return (
                <button type="button" disabled={props.disabled} onClick={props.onClick}>
                    {props.children}
                </button>
            );
        },
    };
});

vi.mock('../../components/ui/Pagination', () => ({
    Pagination: (props: PaginationProps) => {
        state.pagination = props;

        return (
            <div data-pagination="true">
                {`Halaman ${props.page} dari ${props.lastPage}`}
            </div>
        );
    },
}));

import { CustomerDetailModal } from './CustomerDetailModal';

const customerFixture = (overrides: Partial<Customer> = {}): Customer => ({
    id: 'c1',
    name: 'Toko Sinar',
    phone: '081234567890',
    email: 'toko@example.test',
    address: 'Jl. Mawar 1',
    institution: 'Masyarakat/Retail',
    institutions: ['Masyarakat/Retail'],
    type: 'Reguler',
    ...overrides,
});

const receiptSettings: ReceiptSettings = {
    paper_width: '80mm',
    header_note: null,
    payment_info: 'Transfer BCA 123456 a.n. Toko',
    terms: [],
    footer: 'Terima kasih.',
};

const invoiceFixture = (overrides: Partial<Invoice> = {}): Invoice => ({
    id: 'inv-1',
    invoice_number: 'INV-001',
    branch: {
        id: 'b1',
        name: 'Cabang Satu',
        receipt_settings: receiptSettings,
    },
    customer: {
        id: 'c1',
        name: 'Toko Sinar',
        phone: '081234567890',
    },
    designer: null,
    created_date: '2026-12-10',
    deadline: null,
    status: 0,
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
    accounts_receivable: '100000.00',
    grand_total: '150000.00',
    ...overrides,
});

const summaryFixture = (
    overrides: Partial<CustomerSummaryResponse> = {}
): CustomerSummaryResponse => ({
    customer: customerFixture(),
    summary: {
        invoice_count: 4,
        cancelled_count: 1,
        total_spent: '250000.00',
        total_paid: '150000.00',
        outstanding_receivable: '100000.00',
        last_order_date: '2026-12-10',
    },
    recent_invoices: {
        data: [invoiceFixture()],
        links: { first: null, last: null, prev: null, next: null },
        meta: { current_page: 1, last_page: 1, per_page: 10, total: 1 },
    },
    ...overrides,
});

function renderModal(
    props: { customer: Customer | null; open?: boolean; onClose?: () => void },
    overrides: Record<number, unknown> = {}
): string {
    state.react.call = 0;
    state.react.overrides = overrides;
    state.react.writes.clear();
    state.buttons.length = 0;
    state.pagination = null;
    state.queryConfig = null;

    return renderToStaticMarkup(
        <CustomerDetailModal
            customer={props.customer}
            open={props.open ?? true}
            onClose={props.onClose ?? (() => undefined)}
        />
    );
}

beforeEach(() => {
    state.auth.user = { id: 'u1', role: 'owner', branch: { id: 'b1' } };
    state.queryResult = {
        data: undefined,
        isLoading: false,
        isError: false,
        refetch: vi.fn(),
    };
    state.api.customerSummary.mockReset();
    state.api.customerSummary.mockResolvedValue(summaryFixture());
});

const summaryWithData = (data: CustomerSummaryResponse): void => {
    state.queryResult = {
        data,
        isLoading: false,
        isError: false,
        refetch: vi.fn(),
    };
};

describe('CustomerDetailModal query contract', () => {
    it('queries the customer summary with page and branch scope for owner and staff', async () => {
        const customer = customerFixture();

        renderModal({ customer });
        expect(state.queryConfig?.queryKey).toEqual(['customer-summary', 'c1', 1, 'all']);
        expect(state.queryConfig?.enabled).toBe(true);
        await state.queryConfig?.queryFn();
        expect(state.api.customerSummary).toHaveBeenCalledWith('c1', {
            page: 1,
            branch_id: 'all',
        });

        state.api.customerSummary.mockClear();
        state.auth.user = { id: 'u2', role: 'manager', branch: { id: 'b1' } };
        renderModal({ customer });
        expect(state.queryConfig?.queryKey).toEqual(['customer-summary', 'c1', 1, 'b1']);
        await state.queryConfig?.queryFn();
        expect(state.api.customerSummary).toHaveBeenCalledWith('c1', { page: 1 });
    });

    it('disables the summary query when closed or without a customer', () => {
        renderModal({ customer: customerFixture(), open: false });
        expect(state.queryConfig?.enabled).toBe(false);

        renderModal({ customer: null, open: true });
        expect(state.queryConfig?.enabled).toBe(false);
    });

    it('renders the modal title with the customer name', () => {
        summaryWithData(summaryFixture());

        const html = renderModal({ customer: customerFixture() });

        expect(html).toContain('Detail Pelanggan: Toko Sinar');
    });
});

describe('CustomerDetailModal summary and recent invoices', () => {
    it('renders KPI cards, recent invoice rows, status badges, totals, and pagination', () => {
        const data = summaryFixture({
            summary: {
                invoice_count: 7,
                cancelled_count: 2,
                total_spent: '250000.00',
                total_paid: '150000.50',
                outstanding_receivable: '99999.50',
                last_order_date: '2026-12-10',
            },
            recent_invoices: {
                data: [
                    invoiceFixture({
                        id: 'inv-1',
                        invoice_number: 'INV-001',
                        status: 0,
                        created_date: '2026-12-10',
                        grand_total: '150000.00',
                        accounts_receivable: '100000.00',
                    }),
                    invoiceFixture({
                        id: 'inv-2',
                        invoice_number: 'INV-002',
                        status: 2,
                        created_date: '2026-12-11',
                        grand_total: '50000.00',
                        accounts_receivable: '0.00',
                    }),
                    invoiceFixture({
                        id: 'inv-3',
                        invoice_number: 'INV-003',
                        status: 3,
                        created_date: '2026-12-12',
                        grand_total: '20000.00',
                        accounts_receivable: '0.00',
                    }),
                ],
                links: { first: null, last: null, prev: null, next: null },
                meta: { current_page: 1, last_page: 3, per_page: 10, total: 25 },
            },
        });
        summaryWithData(data);

        const html = renderModal({ customer: customerFixture() });

        expect(html).toContain('Total Pesanan');
        expect(html).toContain('>7<');
        expect(html).toContain('Total Belanja');
        expect(html).toContain(formatMoney('250000.00'));
        expect(html).toContain('Sudah Dibayar');
        expect(html).toContain(formatMoney('150000.50'));
        expect(html).toContain('Sisa Piutang');
        expect(html).toContain(formatMoney('99999.50'));

        expect(html).toContain('>Invoice</th>');
        expect(html).toContain('>Tanggal</th>');
        expect(html).toContain('>Status</th>');
        expect(html).toContain('>Total</th>');
        expect(html).toContain('>Sisa Piutang</th>');
        expect(html).toContain('>Aksi</th>');
        expect(html).toMatch(/<th[^>]*class="(?=[^"]*w-px)(?=[^"]*whitespace-nowrap)(?=[^"]*text-right)[^"]*"[^>]*>Aksi<\/th>/);
        expect(html).toMatch(/<td[^>]*class="(?=[^"]*w-px)(?=[^"]*whitespace-nowrap)(?=[^"]*text-right)[^"]*"[^>]*>\s*<div class="flex flex-nowrap/);

        expect(html).toContain('INV-001');
        expect(html).toContain(formatDate('2026-12-10'));
        expect(html).toContain('Belum Dibayar');
        expect(html).toContain('Lunas');
        expect(html).toContain('Dibatalkan');
        expect(html).toContain(formatMoney('150000.00'));
        expect(html).toContain(formatMoney('100000.00'));

        expect(state.pagination).toMatchObject({
            page: 1,
            lastPage: 3,
            total: 25,
            perPage: 10,
        });

        state.pagination?.onPageChange(2);
        expect(state.react.writes.get(0)).toBe(2);

        state.queryResult = {
            data: {
                ...data,
                recent_invoices: {
                    ...data.recent_invoices,
                    meta: { ...data.recent_invoices.meta, current_page: 2 },
                },
            },
            isLoading: false,
            isError: false,
            refetch: vi.fn(),
        };
        const htmlPageTwo = renderModal({ customer: customerFixture() }, { 0: 2 });
        expect(htmlPageTwo).toContain('Halaman 2 dari 3');
        expect(state.queryConfig?.queryKey).toEqual(['customer-summary', 'c1', 2, 'all']);
    });

    it('renders a payment reminder WhatsApp link when the customer or invoice phone is valid', () => {
        summaryWithData(summaryFixture());

        const html = renderModal({ customer: customerFixture() });
        const expectedMessage = waPaymentReminderMessage({
            invoiceNumber: 'INV-001',
            customerName: 'Toko Sinar',
            accountsReceivable: '100000.00',
            paymentInfo: receiptSettings.payment_info,
        });
        const expectedUrl = buildWhatsAppUrl('081234567890', expectedMessage);

        expect(html).toContain('aria-label="Pengingat Pembayaran"');
        expect(html).toContain('Pengingat Pembayaran');
        expect(html).toContain(expectedUrl as string);
        expect(html).toContain(encodeURIComponent('Transfer BCA 123456 a.n. Toko'));

        const fallbackData = summaryFixture({
            recent_invoices: {
                data: [
                    invoiceFixture({
                        customer: { id: 'c1', name: 'Toko Sinar', phone: null },
                    }),
                ],
                links: { first: null, last: null, prev: null, next: null },
                meta: { current_page: 1, last_page: 1, per_page: 10, total: 1 },
            },
        });
        summaryWithData(fallbackData);
        const fallbackHtml = renderModal({
            customer: customerFixture({ phone: '081299998888' }),
        });
        expect(fallbackHtml).toContain('https://wa.me/6281299998888');
    });

    it('renders the reminder only for unpaid or down-payment invoices with receivable', () => {
        summaryWithData(
            summaryFixture({
                recent_invoices: {
                    data: [
                        invoiceFixture({
                            id: 'inv-unpaid',
                            invoice_number: 'INV-UNPAID',
                            status: 0,
                            accounts_receivable: '100000.00',
                        }),
                        invoiceFixture({
                            id: 'inv-dp',
                            invoice_number: 'INV-DP',
                            status: 1,
                            accounts_receivable: '50000.00',
                        }),
                        invoiceFixture({
                            id: 'inv-paid',
                            invoice_number: 'INV-PAID',
                            status: 2,
                            accounts_receivable: '0.00',
                        }),
                        invoiceFixture({
                            id: 'inv-cancelled',
                            invoice_number: 'INV-CANCELLED',
                            status: 3,
                            accounts_receivable: '75000.00',
                        }),
                    ],
                    links: { first: null, last: null, prev: null, next: null },
                    meta: { current_page: 1, last_page: 1, per_page: 10, total: 4 },
                },
            })
        );

        const html = renderModal({ customer: customerFixture() });

        // Two eligible invoices, each rendering aria-label + title for the reminder.
        expect(html.match(/Pengingat Pembayaran/g)).toHaveLength(4);
        expect(html).toContain(
            buildWhatsAppUrl(
                '081234567890',
                waPaymentReminderMessage({
                    invoiceNumber: 'INV-UNPAID',
                    customerName: 'Toko Sinar',
                    accountsReceivable: '100000.00',
                    paymentInfo: receiptSettings.payment_info,
                })
            ) as string
        );
        expect(html).toContain(
            buildWhatsAppUrl(
                '081234567890',
                waPaymentReminderMessage({
                    invoiceNumber: 'INV-DP',
                    customerName: 'Toko Sinar',
                    accountsReceivable: '50000.00',
                    paymentInfo: receiptSettings.payment_info,
                })
            ) as string
        );
        const paidUrl = buildWhatsAppUrl(
            '081234567890',
            waPaymentReminderMessage({
                invoiceNumber: 'INV-PAID',
                customerName: 'Toko Sinar',
                accountsReceivable: '0.00',
                paymentInfo: receiptSettings.payment_info,
            })
        );
        const cancelledUrl = buildWhatsAppUrl(
            '081234567890',
            waPaymentReminderMessage({
                invoiceNumber: 'INV-CANCELLED',
                customerName: 'Toko Sinar',
                accountsReceivable: '75000.00',
                paymentInfo: receiptSettings.payment_info,
            })
        );
        expect(paidUrl).not.toBeNull();
        expect(cancelledUrl).not.toBeNull();
        expect(html).not.toContain(paidUrl as string);
        expect(html).not.toContain(cancelledUrl as string);
    });

    it('omits the WhatsApp reminder when no valid phone is available', () => {
        summaryWithData(
            summaryFixture({
                recent_invoices: {
                    data: [
                        invoiceFixture({
                            customer: { id: 'c1', name: 'Toko Sinar', phone: '123' },
                        }),
                    ],
                    links: { first: null, last: null, prev: null, next: null },
                    meta: { current_page: 1, last_page: 1, per_page: 10, total: 1 },
                },
            })
        );

        const html = renderModal({ customer: customerFixture({ phone: '123' }) });

        expect(html).not.toContain('wa.me');
        expect(html).not.toContain('Pengingat Pembayaran');

        summaryWithData(
            summaryFixture({
                recent_invoices: {
                    data: [
                        invoiceFixture({
                            customer: { id: 'c1', name: 'Toko Sinar', phone: null },
                        }),
                    ],
                    links: { first: null, last: null, prev: null, next: null },
                    meta: { current_page: 1, last_page: 1, per_page: 10, total: 1 },
                },
            })
        );

        const nullPhoneHtml = renderModal({ customer: customerFixture({ phone: null }) });

        expect(nullPhoneHtml).not.toContain('wa.me');
        expect(nullPhoneHtml).not.toContain('Pengingat Pembayaran');
    });

    it('never renders cost or profit columns or labels', () => {
        summaryWithData(summaryFixture());

        const html = renderModal({ customer: customerFixture() });

        expect(html).not.toContain('>Biaya<');
        expect(html).not.toContain('>Laba<');
        expect(html).not.toContain('>Profit<');
        expect(html).not.toContain('>HPP<');
        expect(html).not.toContain('total_cost');
        expect(html).not.toContain('total_profit');
        expect(html).not.toContain('Total HPP');
        expect(html).not.toContain('Laba Bersih');
    });

    it('shows the empty recent invoices message when there are no invoices', () => {
        summaryWithData(
            summaryFixture({
                recent_invoices: {
                    data: [],
                    links: { first: null, last: null, prev: null, next: null },
                    meta: { current_page: 1, last_page: 1, per_page: 10, total: 0 },
                },
            })
        );

        const html = renderModal({ customer: customerFixture() });

        expect(html).toContain('Belum ada invoice untuk pelanggan ini.');
        expect(html).toContain('Total Pesanan');
    });
});

describe('CustomerDetailModal loading and error states', () => {
    it('shows a loading spinner while the summary is loading', () => {
        state.queryResult = {
            data: undefined,
            isLoading: true,
            isError: false,
            refetch: vi.fn(),
        };

        const html = renderModal({ customer: customerFixture() });

        expect(html).toContain('role="status"');
        expect(html).toContain('aria-label="Memuat"');
    });

    it('shows an error state with a working retry button', () => {
        const refetch = vi.fn();
        state.queryResult = {
            data: undefined,
            isLoading: false,
            isError: true,
            refetch,
        };

        const html = renderModal({ customer: customerFixture() });
        expect(html).toContain('Coba lagi');

        const retry = state.buttons.find((button) => button.children === 'Coba lagi');
        expect(retry).toBeDefined();
        retry?.onClick?.();
        expect(refetch).toHaveBeenCalledTimes(1);
    });
});
