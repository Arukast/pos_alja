import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { renderToStaticMarkup } from 'react-dom/server';
import { MemoryRouter, Route, Routes } from 'react-router';
import { describe, expect, it } from 'vitest';

import type { Invoice, Order, Payment } from '../../api/types';
import { ReceiptPage } from './ReceiptPage';

const baseOrder: Order = {
    id: 'order-1',
    product_id: 'p-1',
    product: 'Spanduk Flexy',
    material_id: null,
    material: null,
    customer_type: 'Reguler',
    file_name: null,
    notes: null,
    area: '2.00',
    width: '2',
    length: '1',
    quantity: '2',
    selected_attributes: [],
    unit_price: '50000.00',
    subtotal: '100000.00',
    ordered_at: '2026-11-30',
    designer_id: null,
    status: 0,
    pickup_status: 0,
    requires_design: false,
    design_status: 2,
    design_approved_at: null,
    priority: 1,
    is_manual_price: false,
};

const basePayment: Payment = {
    id: 'pay-1',
    amount: '100000.00',
    cash_received: null,
    change_amount: null,
    payment_method: 'Cash',
    type: 'down_payment',
    cashier_name: 'Siti',
    created_at: '2026-11-30T10:00:00',
};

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
    discount: '0.00',
    dp_amount: '0.00',
    accounts_receivable: '0.00',
    grand_total: '100000.00',
    orders: [],
    payments: [],
};

function renderReceipt(overrides: Partial<Invoice> = {}): string {
    const currentInvoice: Invoice = { ...baseInvoice, ...overrides };
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    queryClient.setQueryData(['invoice', 'receipt', 'inv-1'], { invoice: currentInvoice });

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

describe('ReceiptPage', () => {
    it('prints a product-first line and qty x unit_price subtotal for produk jadi', () => {
        const html = renderReceipt({ orders: [baseOrder] });

        expect(html).toContain('Spanduk Flexy');
        expect(html).toContain('2 x Rp 50.000');
        expect(html).toContain('Rp 100.000');
        expect(html.indexOf('Spanduk Flexy')).toBeLessThan(html.indexOf('2 x Rp 50.000'));
    });

    it('does not print file_name for file-backed items', () => {
        const html = renderReceipt({ orders: [{ ...baseOrder, file_name: 'desain_toko.pdf' }] });

        expect(html).toContain('Spanduk Flexy');
        expect(html).not.toContain('desain_toko.pdf');
    });

    it('prints Harga Jual, Diskon, Total in order with DP/Sisa only when positive', () => {
        const html = renderReceipt({
            discount: '10000.00',
            grand_total: '90000.00',
            accounts_receivable: '90000.00',
        });

        expect(html.indexOf('Harga Jual')).toBeLessThan(html.indexOf('Diskon'));
        expect(html.indexOf('Diskon')).toBeLessThan(html.indexOf('Total'));
        expect(html).toContain('Rp 100.000');
        expect(html).toContain('Rp 10.000');
        expect(html).toContain('Rp 90.000');
        expect(html).not.toContain('<span>DP</span>');
        expect(html).toContain('<span>Sisa</span>');

        const paid = renderReceipt({
            discount: '0.00',
            grand_total: '80000.00',
            dp_amount: '20000.00',
            accounts_receivable: '0.00',
        });
        expect(paid).toContain('<span>DP</span>');
        expect(paid).not.toContain('<span>Sisa</span>');
        expect(paid).not.toContain('Diskon');
    });

    it('prints Kembali from change_amount without printing a tender row', () => {
        const html = renderReceipt({
            orders: [baseOrder],
            payments: [{ ...basePayment, cash_received: '150000.00', change_amount: '50000.00' }],
        });

        expect(html).not.toContain('<span>Tunai</span>');
        expect(html).toMatch(/<span>Kembali<\/span><span[^>]*>Rp 50\.000/);
        expect(html).toContain('Pembayaran: Tunai . DP');
    });

    it('omits Kembali for legacy null cash and zero change', () => {
        const nullCash = renderReceipt({
            payments: [{ ...basePayment, cash_received: null, change_amount: null }],
        });

        expect(nullCash).not.toContain('<span>Tunai</span>');
        expect(nullCash).not.toContain('<span>Kembali</span>');

        const zeroChange = renderReceipt({
            payments: [{ ...basePayment, cash_received: '150000.00', change_amount: '0.00' }],
        });
        expect(zeroChange).not.toContain('<span>Kembali</span>');
    });

    it('omits Kembali when a non-cash payment has a positive change_amount but no tendered change', () => {
        const html = renderReceipt({
            payments: [{
                ...basePayment,
                payment_method: 'Transfer',
                type: 'settlement',
                cash_received: '120000.00',
                change_amount: '20000.00',
            }],
        });

        expect(html).not.toContain('<span>Kembali</span>');
        expect(html).toContain('Pembayaran: Transfer . Pelunasan');
    });

    it('omits the tender row and Kembali for a persisted non-cash settlement', () => {
        const html = renderReceipt({
            payments: [{
                ...basePayment,
                payment_method: 'Transfer',
                type: 'settlement',
                amount: '50000.00',
                cash_received: '50000.00',
                change_amount: '0.00',
            }],
        });

        expect(html).not.toContain('<span>Transfer</span>');
        expect(html).not.toContain('<span>Kembali</span>');
        expect(html).toContain('Pembayaran: Transfer . Pelunasan');
    });

    it('labels DP with the shared down-payment method and falls back to plain DP when mixed', () => {
        const single = renderReceipt({
            dp_amount: '50000.00',
            payments: [{ ...basePayment, payment_method: 'QRIS' }],
        });

        expect(single).toContain('<span>DP (QRIS)</span>');
        expect(single).not.toContain('<span>Tunai</span>');
        expect(single).toContain('Pembayaran: QRIS . DP');
        expect(single).toContain('Status: BELUM DIBAYAR');
        expect(single).toContain('Terima kasih atas pesanan Anda.');
        expect(single).toContain('Barang yang sudah dibeli tidak dapat dikembalikan.');
        expect(single).toContain('DP tidak dapat dikembalikan.');
        expect(single).toContain('Harap tunjukkan nota ini saat pengambilan.');

        const mixed = renderReceipt({
            dp_amount: '50000.00',
            payments: [
                { ...basePayment, id: 'pay-1', payment_method: 'QRIS', created_at: '2026-11-30T10:00:00' },
                { ...basePayment, id: 'pay-2', payment_method: 'Cash', created_at: '2026-11-30T11:00:00' },
            ],
        });

        expect(mixed).toContain('<span>DP</span>');
        expect(mixed).not.toContain('<span>DP (QRIS)</span>');
        expect(mixed).toContain('Pembayaran: Tunai . DP');
    });

    it('prints Belum ada pembayaran. with no Tunai/Kembali when there are no payments', () => {
        const html = renderReceipt();

        expect(html).toContain('Belum ada pembayaran.');
        expect(html).not.toContain('<span>Tunai</span>');
        expect(html).not.toContain('<span>Kembali</span>');
    });

    it('maps status 0/1/2/3 to BELUM DIBAYAR/DP/LUNAS/DIBATALKAN and keeps all three footer lines plus Terima kasih atas pesanan Anda.', () => {
        const cases: Array<[number, string]> = [
            [0, 'BELUM DIBAYAR'],
            [1, 'DP'],
            [2, 'LUNAS'],
            [3, 'DIBATALKAN'],
        ];

        for (const [status, label] of cases) {
            const html = renderReceipt({ status });

            expect(html).toContain(`Status: ${label}`);
            expect(html).toContain('Terima kasih atas pesanan Anda.');
            expect(html).toContain('Barang yang sudah dibeli tidak dapat dikembalikan.');
            expect(html).toContain('DP tidak dapat dikembalikan.');
            expect(html).toContain('Harap tunjukkan nota ini saat pengambilan.');
        }
    });

    it('renders branch address/phone and Diinput oleh when present and omits them when absent', () => {
        const html = renderReceipt({
            branch: { id: 'b-1', name: 'Cabang Utama', address: 'Jl. Mawar 1', phone: '08123456789' },
            designer: { id: 'u-1', name: 'Dewi' },
        });

        expect(html).toContain('Cabang Utama');
        expect(html).toContain('Jl. Mawar 1');
        expect(html).toContain('08123456789');
        expect(html).toContain('Diinput oleh: Dewi');

        const absent = renderReceipt({
            branch: { id: 'b-2', name: 'Cabang Kosong', address: null, phone: null },
            designer: null,
        });
        expect(absent).toContain('Cabang Kosong');
        expect(absent).not.toContain('Jl. Mawar 1');
        expect(absent).not.toContain('08123456789');
        expect(absent).not.toContain('Diinput oleh');
    });

    it('prints server attribute_names and never a UUID', () => {
        const html = renderReceipt({
            orders: [{
                ...baseOrder,
                selected_attributes: ['attr-uuid-1111', 'attr-uuid-2222'],
                attribute_names: ['Mata Ayam', 'Finishing Dihapus'],
            }],
        });

        expect(html).toContain('Mata Ayam, Finishing Dihapus');
        expect(html).not.toContain('attr-uuid-1111');
        expect(html).not.toContain('attr-uuid-2222');
    });

    it('renders qty x unit_price and subtotal for a cashier receipt fixture', () => {
        const html = renderReceipt({
            orders: [{ ...baseOrder, quantity: '3', unit_price: '35000.00', subtotal: '105000.00', product: 'Kartu Nama' }],
            grand_total: '105000.00',
        });

        expect(html).toContain('Kartu Nama');
        expect(html).toContain('3 x Rp 35.000');
        expect(html).toContain('Rp 105.000');
    });

    it('prints item text and no invented Rp 0 when unit_price/subtotal are missing', () => {
        const html = renderReceipt({
            discount: '5000.00',
            grand_total: '95000.00',
            orders: [{
                ...baseOrder,
                product: 'Kartu Nama',
                quantity: '5',
                file_name: 'kartu.pdf',
                unit_price: undefined,
                subtotal: undefined,
            }],
        });

        expect(html).toContain('Kartu Nama');
        expect(html).not.toContain('5 x');
        expect(html).not.toContain('x Rp');
        expect(html).not.toContain('Rp 0');
    });

    it('breaks payment ties by id for the latest payment', () => {
        const higherId: Payment = {
            ...basePayment,
            id: 'pay-b',
            payment_method: 'Cash',
            cash_received: '200000.00',
            change_amount: '100000.00',
            amount: '100000.00',
        };
        const lowerId: Payment = {
            ...basePayment,
            id: 'pay-a',
            payment_method: 'Transfer',
            amount: '50000.00',
        };
        const html = renderReceipt({ payments: [higherId, lowerId] });

        expect(html).not.toContain('<span>Tunai</span>');
        expect(html).toMatch(/<span>Kembali<\/span><span[^>]*>Rp 100\.000/);
        expect(html).toContain('Pembayaran: Tunai . DP');
        expect(html).not.toContain('Transfer');
    });
});
