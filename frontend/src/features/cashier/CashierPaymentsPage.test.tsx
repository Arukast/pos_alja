import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';

import type { CashierDashboard, Invoice } from '../../api/types';
import { AuthProvider } from '../../auth/AuthProvider';
import { buildWhatsAppUrl, waPaymentReminderMessage } from '../../lib/whatsapp';
import { CashierPaymentsPage, paymentInvoiceFilters } from './CashierPaymentsPage';

const invoice = (overrides: Partial<Invoice>): Invoice => ({
    id: 'inv-1',
    invoice_number: 'INV-001',
    branch: null,
    customer: null,
    designer: null,
    created_date: '2026-11-30',
    deadline: null,
    status: 1,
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
    grand_total: '100000.00',
    ...overrides,
});

const dashboard: CashierDashboard = {
    role: 'cashier',
    stats: {
        awaiting_checkout: 1,
        dp_collected_today: '0.00',
        settlements_today: '0.00',
        expenses_today: '5000.00',
    },
    billing_queue: [],
    pickup_queue: [],
    expenses: [],
};

function renderPage(invoices: Invoice[]): string {
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    queryClient.setQueryData(['dashboard', 'cashier'], dashboard);
    queryClient.setQueryData(['cashier', 'invoices', '', '', 1], {
        data: invoices,
        links: { first: null, last: null, prev: null, next: null },
        meta: { current_page: 1, last_page: 1, per_page: 20, total: invoices.length },
    });

    return renderToStaticMarkup(
        <QueryClientProvider client={queryClient}>
            <AuthProvider>
                <CashierPaymentsPage />
            </AuthProvider>
        </QueryClientProvider>
    );
}

describe('CashierPaymentsPage payment queue', () => {
    it('asks the server for unpaid invoices instead of filtering the page client-side', () => {
        expect(paymentInvoiceFilters).toEqual({ unpaid: 1 });

        const html = renderPage([
            invoice({ id: 'inv-1', invoice_number: 'INV-UNPAID', status: 1 }),
            invoice({ id: 'inv-2', invoice_number: 'INV-PAID', status: 2 }),
        ]);

        // A paid row in the response is not dropped locally; the server filter owns the split.
        expect(html).toContain('INV-UNPAID');
        expect(html).toContain('INV-PAID');
    });

    it('shows collected DP in a sortable column and renders zero DP as Rp 0', () => {
        const html = renderPage([
            invoice({ id: 'inv-dp', invoice_number: 'INV-DP', dp_amount: '70000.00' }),
            invoice({ id: 'inv-zero', invoice_number: 'INV-ZERO', dp_amount: '0.00' }),
        ]);

        expect(html).toContain('Urutkan DP');
        expect(html).toContain('>Rp 70.000</td>');
        expect(html).toContain('>Rp 0</td>');
    });

    it('shows the effective minimum DP with an override marker', () => {
        const html = renderPage([
            invoice({
                id: 'inv-default',
                invoice_number: 'INV-DEFAULT',
                effective_min_dp_percent: '70.00',
            }),
            invoice({
                id: 'inv-override',
                invoice_number: 'INV-OVERRIDE',
                effective_min_dp_percent: '25.00',
                min_dp_override_percent: '25.00',
            }),
        ]);

        expect(html).toContain('>Min DP</th>');
        expect(html).toContain('>70%</td>');
        expect(html).toContain('25%');
        expect(html).toContain('Diatur khusus');
    });

    it('shows a payment reminder WhatsApp action only for active receivables with a phone', () => {
        const paymentInfo = 'Transfer BCA 123 a.n. Alja Digital';
        const remindable = invoice({
            id: 'inv-remind',
            invoice_number: 'INV-REMIND',
            status: 1,
            accounts_receivable: '75000.00',
            customer: { id: 'cust-1', name: 'Toko Sinar', phone: '081234567890' },
            branch: {
                id: 'branch-1',
                name: 'Cabang Alja',
                receipt_settings: {
                    paper_width: '80mm',
                    header_note: null,
                    payment_info: paymentInfo,
                    terms: [],
                    footer: 'Terima kasih',
                },
            },
        });
        const html = renderPage([remindable]);
        const expected = buildWhatsAppUrl(
            '081234567890',
            waPaymentReminderMessage({
                invoiceNumber: 'INV-REMIND',
                customerName: 'Toko Sinar',
                accountsReceivable: '75000.00',
                paymentInfo,
            })
        );

        expect(expected).not.toBeNull();
        expect(html).toContain('aria-label="Bayar"');
        expect(html).toContain('aria-label="Pengingat Pembayaran"');
        expect(html).toContain('Pengingat Pembayaran');
        expect(html).toContain(expected!);

        expect(
            renderPage([
                invoice({
                    id: 'inv-settled',
                    invoice_number: 'INV-SETTLED',
                    status: 1,
                    accounts_receivable: '0.00',
                    customer: { id: 'cust-2', name: 'Toko Lunas', phone: '081234567891' },
                }),
            ])
        ).not.toContain('Pengingat Pembayaran');

        expect(
            renderPage([
                invoice({
                    id: 'inv-cancelled',
                    invoice_number: 'INV-CANCELLED',
                    status: 3,
                    accounts_receivable: '50000.00',
                    customer: { id: 'cust-3', name: 'Toko Batal', phone: '081234567892' },
                }),
            ])
        ).not.toContain('Pengingat Pembayaran');

        expect(
            renderPage([
                invoice({
                    id: 'inv-no-phone',
                    invoice_number: 'INV-NOPHONE',
                    status: 1,
                    accounts_receivable: '50000.00',
                    customer: { id: 'cust-4', name: 'Toko Tanpa HP', phone: null },
                }),
            ])
        ).not.toContain('Pengingat Pembayaran');
    });
});
