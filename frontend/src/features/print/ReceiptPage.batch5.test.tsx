import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { renderToStaticMarkup } from 'react-dom/server';
import { MemoryRouter, Route, Routes } from 'react-router';
import { describe, expect, it } from 'vitest';

import type { Invoice } from '../../api/types';
import { ReceiptPage } from './ReceiptPage';

const baseInvoice: Invoice = {
    id: 'inv-1',
    invoice_number: 'INV-001',
    branch: null,
    customer: null,
    designer: null,
    created_date: '2026-11-30',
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
    accounts_receivable: '0.00',
    grand_total: '100000.00',
    orders: [],
    payments: [],
};

function renderReceipt(overrides: Partial<Invoice> = {}): string {
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    queryClient.setQueryData(['invoice', 'receipt', 'inv-1'], {
        invoice: { ...baseInvoice, ...overrides },
    });

    return renderToStaticMarkup(
        <QueryClientProvider client={queryClient}>
            <MemoryRouter initialEntries={['/orders/inv-1/receipt']}>
                <Routes>
                    <Route path="/orders/:id/receipt" element={<ReceiptPage />} />
                </Routes>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

describe('ReceiptPage batch 5 delivery and cancellation', () => {
    it('prints a Biaya kirim row and subtracts it from Harga Jual when delivery_fee is positive', () => {
        const html = renderReceipt({
            delivery_method: 'delivery',
            delivery_fee: '20000.00',
            grand_total: '120000.00',
        });

        expect(html).toContain('<span>Harga Jual</span>');
        expect(html).toContain('<span>Biaya kirim</span>');
        expect(html).toMatch(
            /<span>Biaya kirim<\/span><span class="text-right whitespace-nowrap tabular-nums">Rp 20\.000<\/span>/
        );
        expect(html).toContain('>Rp 100.000<');
        expect(html).toContain('>Rp 120.000<');
    });

    it('omits the Biaya kirim row when delivery_fee is zero or missing', () => {
        expect(renderReceipt({ delivery_fee: '0.00' })).not.toContain('Biaya kirim');
        expect(renderReceipt()).not.toContain('Biaya kirim');
    });

    it('prints Pengiriman and Resi for delivery invoices', () => {
        const html = renderReceipt({
            delivery_method: 'delivery',
            delivery_fee: '15000.00',
            delivery_address: 'Jl. Mawar 1',
            delivery_courier: 'JNE',
            delivery_tracking_number: 'JNE-12345',
        });

        expect(html).toContain('Pengiriman: JNE');
        expect(html).toContain('Resi: JNE-12345');
    });

    it('omits empty delivery courier or tracking values and hides the block for pickup', () => {
        const onlyTracking = renderReceipt({
            delivery_method: 'delivery',
            delivery_courier: null,
            delivery_tracking_number: 'JNE-999',
        });

        expect(onlyTracking).not.toContain('Pengiriman:');
        expect(onlyTracking).toContain('Resi: JNE-999');

        const onlyCourier = renderReceipt({
            delivery_method: 'delivery',
            delivery_courier: 'SiCepat',
            delivery_tracking_number: '   ',
        });

        expect(onlyCourier).toContain('Pengiriman: SiCepat');
        expect(onlyCourier).not.toContain('Resi:');

        const pickup = renderReceipt({
            delivery_method: 'pickup',
            delivery_courier: 'JNE',
            delivery_tracking_number: 'JNE-12345',
        });

        expect(pickup).not.toContain('Pengiriman:');
        expect(pickup).not.toContain('Resi:');
    });

    it('prints the cancellation summary directly below DIBATALKAN for forfeited DP', () => {
        const html = renderReceipt({
            status: 3,
            cancel_fault: 'customer_fault',
            forfeited_amount: '30000.00',
            refunded_amount: '0.00',
            refunds: [],
        });

        const bannerIndex = html.indexOf('data-testid="cancelled-banner"');
        const summaryIndex = html.indexOf('DP Hangus: Rp 30.000');

        expect(bannerIndex).toBeGreaterThan(-1);
        expect(summaryIndex).toBeGreaterThan(bannerIndex);
    });

    it('prints the refund method line for shop-fault cancellations', () => {
        const html = renderReceipt({
            status: 3,
            cancel_fault: 'shop_fault',
            forfeited_amount: '0.00',
            refunded_amount: '30000.00',
            refunds: [
                {
                    id: 'refund-1',
                    amount: '30000.00',
                    refund_method: 'Transfer',
                    refunded_at: '2026-12-01T10:00:00',
                    reason: 'Kesalahan cetak',
                    notes: null,
                },
            ],
        });

        expect(html).toContain('DIBATALKAN');
        expect(html).toContain('Pengembalian Dana (Transfer): Rp 30.000');
    });

    it('does not print cancellation summary lines on a non-cancelled invoice', () => {
        const html = renderReceipt({
            status: 2,
            forfeited_amount: '30000.00',
            refunded_amount: '30000.00',
            refunds: [
                {
                    id: 'refund-1',
                    amount: '30000.00',
                    refund_method: 'Transfer',
                    refunded_at: '2026-12-01T10:00:00',
                    reason: 'Kesalahan cetak',
                    notes: null,
                },
            ],
        });

        expect(html).not.toContain('DP Hangus');
        expect(html).not.toContain('Pengembalian Dana');
    });
});
