import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act } from 'react';
import type { Root } from 'react-dom/client';
import { renderToStaticMarkup } from 'react-dom/server';
import { MemoryRouter, Route, Routes } from 'react-router';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';

import type { Invoice, Order, Payment } from '../../api/types';
import { encodeCode128B } from '../../lib/code128';
import { fireEvent, installMiniDom, type MiniDom, type MiniElement } from '../../test/miniDom';
import { ReceiptPage } from './ReceiptPage';
import { TicketPage } from './TicketPage';

const receiptMock = vi.hoisted(() => vi.fn());
const navigateSpy = vi.hoisted(() => vi.fn());

vi.mock('../../api/queries', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../../api/queries')>();

    return {
        ...actual,
        api: {
            ...actual.api,
            receipt: receiptMock,
        },
    };
});

vi.mock('react-router', async (importOriginal) => {
    const actual = await importOriginal<typeof import('react-router')>();

    return {
        ...actual,
        useNavigate: () => navigateSpy,
    };
});

const baseOrder: Order = {
    id: 'order-1',
    product_id: 'p-1',
    product: 'Spanduk Flexy',
    material_id: null,
    material: null,
    customer_type: 'Reguler',
    file_name: null,
    notes: null,
    area: '0.00',
    width: null,
    length: null,
    quantity: '2',
    selected_attributes: [],
    unit_price: '50000.00',
    subtotal: '100000.00',
    ordered_at: '2026-11-30',
    designer_id: null,
    status: 0,
    pickup_status: 0,
    requires_design: false,
    design_mode: 'design_service',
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
    cashier_id: 'u-2',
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

const pricedOrder: Order = {
    ...baseOrder,
    product: 'Spanduk Flexi China 280g',
    material: 'Flexi China 280g',
    width: '2.5',
    length: '2',
    area: '5.00',
    quantity: '1',
    unit_price: '226000.00',
    subtotal: '1130000.00',
    notes: 'Cetak dua sisi',
    selected_attributes: ['attr-laminating'],
    attribute_names: ['Laminating Glossy'],
    attribute_quantities: { 'attr-laminating': 2 },
    pricing_breakdown: {
        base_amount: '200000.00',
        product_base_amount: '200000.00',
        base_unit_price: '40000.00',
        charge_multiplier: 5,
        raw_units: 5,
        charge_unit: 'm2',
        attributes: [{
            id: 'attr-laminating',
            name: 'Laminating Glossy',
            quantity: 2,
            amount: '930000.00',
            pricing_unit: 'per_pcs',
            multiplier: 2,
            billed_units: 2,
            unit_price: '465000.00',
        }],
        line_total: '1130000.00',
    },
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

function receiptText(html: string): string {
    return html.replace(/<[^>]*>/g, '').replace(/&amp;/g, '&');
}

describe('TicketPage priority badge', () => {
    function renderTicket(overrides: Partial<Invoice> = {}): string {
        const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
        queryClient.setQueryData(['invoice', 'ticket', 'inv-1'], {
            invoice: { ...baseInvoice, ...overrides },
        });

        return renderToStaticMarkup(
            <QueryClientProvider client={queryClient}>
                <MemoryRouter initialEntries={['/orders/inv-1/ticket']}>
                    <Routes>
                        <Route path="/orders/:id/ticket" element={<TicketPage />} />
                    </Routes>
                </MemoryRouter>
            </QueryClientProvider>
        );
    }

    it('shows the priority label as a text badge and no priority money', () => {
        const html = renderTicket({
            priority: 2,
            priority_fee_type: 'percent',
            priority_fee_value: '10.00',
            priority_fee: '10000.00',
            grand_total: '110000.00',
        });

        expect(html).toContain('>Tinggi<');
        expect(html).not.toContain('Rp');
        expect(html).not.toContain('priority_fee');
        expect(html).not.toContain('Biaya prioritas');
        expect(html).not.toContain('10.000');
    });
});

describe('ReceiptPage', () => {
    it('prints the branded logo header and the Tgl. Pesan meta line', () => {
        const html = renderReceipt();

        expect(html).toContain('/images/logo-alja-print.png');
        expect(html).toContain('alt="Alja Digital Printing"');
        expect(html).toContain('Tgl. Pesan:');
        expect(html).toContain('Tgl. Pesan: 30 Nov 2026</p>');
        expect(html).not.toContain('Tgl. Pesan: 30 Nov 2026, 00.00');
        expect(html).not.toContain('Alja Digital Printing</span>');
    });

    it('prints numbered itemized rows, notes, and subtotal', () => {
        const html = renderReceipt({ orders: [pricedOrder] });

        expect(html).toContain('1. Spanduk Flexi China 280g');
        expect(html).toContain('Flexi China 280g · 2,5 × 2 m (5 m²) · 1 pcs');
        expect(html).toContain('· Cetak &amp; Bahan');
        expect(receiptText(html)).toContain('5 m² × Rp 40.000');
        expect(html).toContain('+ Laminating Glossy');
        expect(receiptText(html)).toContain('2 pcs × Rp 465.000');
        expect(html).toContain('Rp 930.000');
        expect(html).toContain('Catatan: Cetak dua sisi');
        expect(html).toContain('Subtotal item');
        expect(html).toContain('Rp 1.130.000');
        expect(html).not.toContain('1 pcs (5 m²) x Rp 226.000');
        expect(html).not.toContain('Harga dasar (produk + bahan)');
        expect(receiptText(html).indexOf('5 m² × Rp 40.000')).toBeLessThan(receiptText(html).indexOf('2 pcs × Rp 465.000'));
        expect(receiptText(html).indexOf('2 pcs × Rp 465.000')).toBeLessThan(receiptText(html).indexOf('Catatan: Cetak dua sisi'));
        expect(html.indexOf('Catatan: Cetak dua sisi')).toBeLessThan(html.indexOf('Subtotal item'));
    });

    it('renders legacy attribute fallback without a blended billing line', () => {
        const html = renderReceipt({
            orders: [{
                ...pricedOrder,
                pricing_breakdown: {
                    base_amount: '200000.00',
                    attributes: [{ id: 'attr-laminating', name: 'Laminating Glossy', quantity: 2, amount: '930000.00' }],
                    line_total: '1130000.00',
                },
            }],
        });

        expect(html).toContain('Laminating Glossy x 2');
        expect(html).toContain('Rp 930.000');
        expect(html).toContain('Subtotal item');
        expect(html).not.toContain('1 pcs (5 m²) x Rp 226.000');
        expect(html).not.toContain('Harga dasar (produk + bahan)');
    });

    it('replaces the unpriced attribute line when priced rows exist', () => {
        const html = renderReceipt({ orders: [pricedOrder] });

        expect(html.match(/Laminating Glossy/g)).toHaveLength(1);
        expect(html).not.toContain('<p>Laminating Glossy x 2</p>');
    });

    it('keeps the unpriced attribute line without a breakdown and prints the · Cetak & Bahan base row and Subtotal item for an empty-attribute breakdown', () => {
        const unpriced = renderReceipt({ orders: [{ ...pricedOrder, pricing_breakdown: null }] });
        expect(unpriced).toContain('<p>Laminating Glossy x 2</p>');
        expect(unpriced).not.toContain('· Cetak &amp; Bahan');
        expect(unpriced).not.toContain('Harga dasar (produk + bahan)');

        const empty = renderReceipt({
            orders: [{
                ...pricedOrder,
                pricing_breakdown: { base_amount: '200000.00', attributes: [], line_total: '1130000.00' },
            }],
        });
        expect(empty).toContain('· Cetak &amp; Bahan');
        expect(empty).not.toContain('Harga dasar (produk + bahan)');
        expect(empty).toContain('Subtotal item');
        expect(empty).toContain('Rp 1.130.000');
    });

    it('right-aligns priced rows inside the 80mm column', () => {
        const html = renderReceipt({ orders: [pricedOrder] });

        expect(html).toContain('w-[80mm]');
        expect(html).toMatch(/<p class="flex flex-wrap justify-between gap-2 pl-2 tabular-nums"><span class="min-w-0">5 m² × <span class="whitespace-nowrap">Rp 40\.000<\/span><\/span><span class="ml-auto text-right whitespace-nowrap tabular-nums">Rp 200\.000<\/span><\/p>/);
        expect(html).toMatch(/<p class="flex flex-wrap justify-between gap-2 pl-2 tabular-nums"><span class="min-w-0">2 pcs × <span class="whitespace-nowrap">Rp 465\.000<\/span><\/span><span class="ml-auto text-right whitespace-nowrap tabular-nums">Rp 930\.000<\/span><\/p>/);
    });

    it('protects long formula currency and grosir tokens from breaking at 58mm', () => {
        const longPcs: Order = {
            ...pricedOrder,
            id: 'order-long',
            product: 'Kartu Nama',
            material: 'Art Carton',
            width: null,
            length: null,
            area: '0.00',
            quantity: '14',
            subtotal: '510606.74',
            pricing_breakdown: {
                base_amount: '510606.74',
                product_base_amount: '510606.74',
                base_unit_price: '36471.91',
                charge_multiplier: 14,
                raw_units: 14,
                charge_unit: 'pcs',
                attributes: [],
                line_total: '510606.74',
            },
        };
        const grosir: Order = {
            ...longPcs,
            id: 'order-grosir',
            product: 'Brosur A5',
            quantity: '250',
            subtotal: '700000.00',
            pricing_breakdown: {
                base_amount: '700000.00',
                product_base_amount: '700000.00',
                base_unit_price: '2800.00',
                charge_multiplier: 250,
                raw_units: 250,
                charge_unit: 'pcs',
                tier_pricing_mode: 'fixed_unit_price',
                attributes: [],
                line_total: '700000.00',
            },
        };
        const html = renderReceipt({
            orders: [longPcs, grosir],
            branch: {
                id: 'b-1',
                name: 'Cabang Utama',
                receipt_settings: {
                    paper_width: '58mm',
                    header_note: null,
                    payment_info: null,
                    terms: ['1. Pesanan ACC & DP tidak dapat dibatalkan.'],
                    footer: 'Terima kasih atas pesanan Anda.',
                },
            },
        });

        expect(html).toContain('data-columns="32"');
        expect(receiptText(html)).toContain('14 pcs × Rp 36.471,91');
        expect(receiptText(html)).toContain('250 pcs × Rp 2.800 (Harga grosir)');
        expect(html).toContain('<span class="whitespace-nowrap">Rp 36.471,91</span>');
        expect(html).toContain('<span class="whitespace-nowrap">Rp 2.800 (Harga grosir)</span>');
        expect(html).toMatch(/flex flex-wrap justify-between gap-2 pl-2 tabular-nums/);
        expect(html).toMatch(/<span class="ml-auto text-right whitespace-nowrap tabular-nums">Rp 510\.606,74<\/span>/);
        expect(html).toMatch(/<span class="ml-auto text-right whitespace-nowrap tabular-nums">Rp 700\.000<\/span>/);
        expect(html).toContain('border-b border-dashed');
    });

    it('formats priced amounts from the backend strings', () => {
        const html = renderReceipt({
            orders: [{
                ...pricedOrder,
                pricing_breakdown: {
                    ...pricedOrder.pricing_breakdown!,
                    attributes: [{
                        id: 'attr-laminating',
                        name: 'Laminating Glossy',
                        quantity: 2,
                        amount: '930000.55',
                    }],
                },
            }],
        });

        expect(html).toContain('Rp 930.000,55');
        expect(html).toContain('Rp 1.130.000');
    });

    it('prints a product-first line and pcs billing for produk jadi', () => {
        const html = renderReceipt({ orders: [baseOrder] });

        expect(html).toContain('1. Spanduk Flexy');
        expect(html).toContain('2 pcs');
        expect(html).toContain('Subtotal item');
        expect(html).toContain('Rp 100.000');
        expect(html.indexOf('Spanduk Flexy')).toBeLessThan(html.indexOf('Subtotal item'));
        expect(html).not.toContain('2 pcs x Rp 50.000');
    });

    it('does not print file_name for file-backed items', () => {
        const html = renderReceipt({ orders: [{ ...baseOrder, file_name: 'desain_toko.pdf' }] });

        expect(html).toContain('Spanduk Flexy');
        expect(html).not.toContain('desain_toko.pdf');
    });

    it('prints material once when it is the item name, keeping its dimensions', () => {
        const html = renderReceipt({ orders: [{
            ...baseOrder, product: null, material: 'Flexy', width: '2', length: '1',
        }] });

        expect(html.match(/Flexy/g)).toHaveLength(1);
        expect(html).not.toContain('Flexy |');
        expect(html).toContain('2 × 1 m');
    });

    it('prints material and dimensions on one line and attributes on the next', () => {
        const html = renderReceipt({ orders: [{
            ...baseOrder, material: 'Vinyl 440g', width: '3', length: '2',
            quantity: '2', area: '6.00', unit_price: '20000.00', subtotal: '240000.00',
            selling_unit: 'm2', attribute_names: ['Laminating Glossy'], file_name: 'desain.pdf',
        }] });

        expect(html).toContain('Vinyl 440g · 3 × 2 m (6 m²) · 2 pcs');
        expect(html).toContain('<p>Laminating Glossy</p>');
        expect(html).not.toContain('Vinyl 440g | 3 x 2 m | Laminating Glossy');
        expect(html.indexOf('Vinyl 440g · 3 × 2 m')).toBeLessThan(html.indexOf('Laminating Glossy'));
        expect(html).not.toContain('2 pcs (12 m²) x Rp 20.000');
        expect(html).toContain('Subtotal item');
        expect(html).toContain('Rp 240.000');
        expect(html).not.toContain('desain.pdf');

        const unit = renderReceipt({ orders: [{
            ...baseOrder, quantity: '3', unit_price: '35000.00', subtotal: '105000.00',
        }] });
        expect(unit).toContain('3 pcs');
        expect(unit).not.toContain('3 pcs x Rp 35.000');

        const zero = renderReceipt({ orders: [{
            ...baseOrder, width: null, length: null, area: '0.00',
        }] });
        expect(zero).not.toContain('0 m2');
        expect(zero).not.toContain('0 x 0 m');
    });

    it('prints counted attributes on their own pipe-separated line', () => {
        const html = renderReceipt({ orders: [{
            ...baseOrder, product: 'Baliho Vinyl', material: 'Vinyl 440g', width: '3', length: '2',
            quantity: '1', area: '6.00', unit_price: '157500.00', subtotal: '157500.00',
            selling_unit: 'm2',
            attribute_names: ['Laminating Glossy', 'Mata Ayam'],
            selected_attributes: ['a1', 'a2'],
            attribute_quantities: { a1: 1, a2: 4 },
        }] });

        expect(html).toContain('<p class="font-semibold">1. Baliho Vinyl</p>');
        expect(html).toContain('Vinyl 440g · 3 × 2 m (6 m²) · 1 pcs');
        expect(html).toContain('<p>Laminating Glossy | Mata Ayam x 4</p>');
        expect(html).not.toContain('1 pcs (6 m²) x Rp 157.500');
    });

    it('prints TOTAL always and Harga Jual/Diskon only with a discount', () => {
        const html = renderReceipt({
            discount: '10000.00',
            grand_total: '90000.00',
            accounts_receivable: '90000.00',
        });

        expect(html.indexOf('Harga Jual')).toBeLessThan(html.indexOf('Diskon'));
        expect(html.indexOf('Diskon')).toBeLessThan(html.indexOf('TOTAL'));
        expect(html).toContain('<span>TOTAL</span>');
        expect(html).toContain('Rp 100.000');
        expect(html).toMatch(/<span>Diskon<\/span><span class="text-right whitespace-nowrap tabular-nums">-Rp 10\.000<\/span>/);
        expect(html).toContain('Rp 90.000');
        expect(html).not.toContain('<span>DP</span>');
        expect(html).toContain('<span>Sisa Tagihan</span>');

        const plain = renderReceipt({ discount: '0.00', grand_total: '100000.00' });
        expect(plain).not.toContain('Harga Jual');
        expect(plain).not.toContain('Diskon');

        const paid = renderReceipt({
            discount: '0.00',
            grand_total: '80000.00',
            dp_amount: '20000.00',
            accounts_receivable: '0.00',
        });
        expect(paid).toContain('<span>DP</span>');
        expect(paid).toContain('<span>Pelunasan</span>');
        expect(paid).toContain('Rp 60.000');
        expect(paid).not.toContain('<span>Sisa Tagihan</span>');
    });

    it('prints the priority fee row between Harga Jual and Diskon', () => {
        const html = renderReceipt({
            priority: 2,
            priority_fee_type: 'percent',
            priority_fee_value: '10.00',
            priority_fee: '10000.00',
            discount: '5000.00',
            grand_total: '105000.00',
            accounts_receivable: '105000.00',
        });

        expect(html).toContain('<span>Biaya prioritas (Tinggi 10%)</span>');
        expect(html).toContain('Rp 10.000');
        expect(html.indexOf('Harga Jual')).toBeLessThan(html.indexOf('Biaya prioritas'));
        expect(html.indexOf('Biaya prioritas')).toBeLessThan(html.indexOf('<span>Diskon</span>'));
        expect(html.indexOf('<span>Diskon</span>')).toBeLessThan(html.indexOf('TOTAL'));
    });

    it('prints Harga Jual and the priority fee without a discount', () => {
        const html = renderReceipt({
            priority: 3,
            priority_fee_type: 'flat',
            priority_fee_value: '25000.00',
            priority_fee: '25000.00',
            discount: '0.00',
            grand_total: '125000.00',
        });

        expect(html).toContain('Harga Jual');
        expect(html).toContain('<span>Biaya prioritas (Urgent)</span>');
        expect(html).not.toContain('<span>Diskon</span>');
        expect(html.indexOf('Harga Jual')).toBeLessThan(html.indexOf('Biaya prioritas'));
    });

    it('omits the priority fee row when the fee is zero', () => {
        const html = renderReceipt({
            priority: 1,
            priority_fee_type: null,
            priority_fee_value: '0.00',
            priority_fee: '0.00',
            discount: '10000.00',
            grand_total: '90000.00',
        });

        expect(html).not.toContain('Biaya prioritas');
        expect(html).toContain('Harga Jual');
        expect(html).toContain('<span>Diskon</span>');
    });

    it('prints Tunai and Kembali for the latest cash payment', () => {
        const html = renderReceipt({
            orders: [baseOrder],
            payments: [{ ...basePayment, cash_received: '150000.00', change_amount: '50000.00' }],
        });

        expect(html).toMatch(/<span>Tunai<\/span><span[^>]*>Rp 150\.000/);
        expect(html).toMatch(/<span>Kembali<\/span><span[^>]*>Rp 50\.000/);
        expect(html).toContain('<p>DP</p>');
        expect(html).toMatch(/<span[^>]*>Tunai · 30 Nov, 10\.00<\/span>/);
        expect(html).not.toContain('Pembayaran: Tunai - DP');
        expect(html).toContain('Kasir: Siti');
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
        expect(zeroChange).toContain('<span>Tunai</span>');
        expect(zeroChange).not.toContain('<span>Kembali</span>');
    });

    it('omits Tunai and Kembali when a non-cash payment has a positive change_amount but no tendered change', () => {
        const html = renderReceipt({
            payments: [{
                ...basePayment,
                payment_method: 'Transfer',
                type: 'settlement',
                cash_received: '120000.00',
                change_amount: '20000.00',
            }],
        });

        expect(html).not.toContain('<span>Tunai</span>');
        expect(html).not.toContain('<span>Kembali</span>');
        expect(html).toContain('<p>Pelunasan</p>');
        expect(html).toMatch(/Transfer · 30 Nov/);
        expect(html).not.toContain('Pembayaran: Transfer - Pelunasan');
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

        expect(html).not.toContain('<span>Tunai</span>');
        expect(html).not.toContain('<span>Kembali</span>');
        expect(html).toContain('<p>Pelunasan</p>');
        expect(html).toMatch(/Transfer · 30 Nov/);
        expect(html).not.toContain('Pembayaran: Transfer - Pelunasan');
    });

    it('labels DP with the shared down-payment method and falls back to plain DP when mixed', () => {
        const single = renderReceipt({
            dp_amount: '50000.00',
            payments: [{ ...basePayment, payment_method: 'QRIS' }],
        });

        expect(single).toContain('<p>DP</p>');
        expect(single).toMatch(/QRIS · 30 Nov/);
        expect(single).not.toContain('<span>Tunai</span>');
        expect(single).not.toContain('Pembayaran: QRIS - DP');
        expect(single).toContain('STATUS: BELUM DIBAYAR');
        expect(single).toContain('Terima kasih atas pesanan Anda.');

        const mixed = renderReceipt({
            dp_amount: '50000.00',
            payments: [
                { ...basePayment, id: 'pay-2', payment_method: 'Cash', created_at: '2026-11-30T11:00:00' },
                { ...basePayment, id: 'pay-1', payment_method: 'QRIS', created_at: '2026-11-30T10:00:00' },
            ],
        });

        expect(mixed).toMatch(/QRIS · 30 Nov, 10\.00/);
        expect(mixed).toMatch(/Tunai · 30 Nov, 11\.00/);
        expect(mixed.indexOf('QRIS · 30 Nov')).toBeLessThan(mixed.indexOf('Tunai · 30 Nov'));
        expect(mixed).not.toContain('Pembayaran: Tunai - DP');
    });

    it('prints Belum ada pembayaran. with no Tunai/Kembali when there are no payments', () => {
        const html = renderReceipt();

        expect(html).toContain('Belum ada pembayaran.');
        expect(html).not.toContain('<span>Tunai</span>');
        expect(html).not.toContain('<span>Kembali</span>');
    });

    it('maps status 0/1/2/3 to stamp strings inside the status box', () => {
        const cases: Array<[number, string]> = [
            [0, 'STATUS: BELUM DIBAYAR'],
            [1, 'STATUS: DP (BELUM LUNAS)'],
            [2, 'STATUS: LUNAS'],
            [3, 'STATUS: DIBATALKAN'],
        ];

        for (const [status, label] of cases) {
            const html = renderReceipt({ status });

            expect(html).toMatch(new RegExp(`data-testid="receipt-status-stamp"[^>]*>${label.replace(/[()]/g, (m) => `\\${m}`)}<`));
            expect(html).not.toContain(`Status: ${label.replace('STATUS: ', '')}`);
        }
    });

    it('prints a DIBATALKAN banner and hides balance rows on a cancelled receipt', () => {
        const html = renderReceipt({
            status: 3,
            dp_amount: '30000.00',
            accounts_receivable: '70000.00',
            payments: [],
        });

        expect(html).toContain('data-testid="cancelled-banner"');
        expect(html).toContain('DIBATALKAN');
        expect(html).not.toContain('Sisa Tagihan');
        expect(html).not.toContain('Belum ada pembayaran.');
        expect(html).toContain('STATUS: DIBATALKAN');
        expect(html).toContain('Terima kasih atas pesanan Anda.');
    });

    it('prints the six terms lines before the closing thank-you line', () => {
        const html = renderReceipt();

        expect(html).toContain('Syarat &amp; Ketentuan:');
        expect(html).toContain('1. Pesanan ACC &amp; DP tidak dapat dibatalkan.');
        expect(html).toContain('2. Kesalahan desain/ketik pada file siap cetak di luar tanggung jawab kami.');
        expect(html).toContain('3. Toleransi perbedaan warna layar &amp; cetak.');
        expect(html).toContain('4. Komplain maks. 1x24 jam setelah ambil.');
        expect(html).toContain('5. Batas simpan barang maks. 30 hari.');
        expect(html).toContain('6. Wajib tunjukkan nota saat pengambilan.');
        expect(html).not.toContain('Barang yang sudah dibeli');
        expect(html).not.toContain('DP tidak dapat dikembalikan.');
        expect(html).not.toContain('Harap tunjukkan nota');
        expect(html.indexOf('Syarat &amp; Ketentuan:')).toBeLessThan(html.indexOf('Terima kasih atas pesanan Anda.'));
        expect(html.lastIndexOf('Terima kasih atas pesanan Anda.')).toBeGreaterThan(html.indexOf('6. Wajib tunjukkan nota'));
    });

    it('shows payment time in the history row and Kasir attribution without Waktu Bayar lines', () => {
        const html = renderReceipt({
            created_date: '2026-11-30 10:00:00',
            payments: [{ ...basePayment, created_at: '2026-11-30T11:00:00' }],
        });

        expect(html).not.toContain('Waktu Bayar');
        expect(html).not.toContain('Pembayaran:');
        expect(html).toContain('Tgl. Pesan: 30 Nov 2026</p>');
        expect(html).not.toContain('Tgl. Pesan: 30 Nov 2026, 10.00');
        expect(html).toContain('<p>DP</p>');
        expect(html).toMatch(/Tunai · 30 Nov, 11\.00/);
        expect(html).not.toContain('DP (Tunai');
        expect(html).toContain('Kasir: Siti');
    });

    it('hides Diinput oleh when the creator is also the cashier', () => {
        const sameUser = renderReceipt({
            designer: { id: 'u-2', name: 'Siti' },
            payments: [basePayment],
        });
        expect(sameUser).not.toContain('Diinput oleh');

        const otherUser = renderReceipt({
            designer: { id: 'u-1', name: 'Dewi' },
            payments: [basePayment],
        });
        expect(otherUser).toContain('Diinput oleh: Dewi');
    });

    it('hides the empty staff divider on unpaid receipts without payment or designer', () => {
        const unpaid = renderReceipt({ payments: [], designer: null });

        expect(unpaid).not.toContain('data-testid="receipt-staff"');
        expect(unpaid).not.toContain('Kasir:');
        expect(unpaid).not.toContain('Diinput oleh');

        const withPayment = renderReceipt({ payments: [basePayment], designer: null });

        expect(withPayment).toContain('data-testid="receipt-staff"');
        expect(withPayment).toContain('Kasir: Siti');

        const designerOnly = renderReceipt({ payments: [], designer: { id: 'u-1', name: 'Dewi' } });

        expect(designerOnly).toContain('data-testid="receipt-staff"');
        expect(designerOnly).toContain('Diinput oleh: Dewi');
        expect(designerOnly).not.toContain('Kasir:');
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

        expect(html).toContain('Mata Ayam | Finishing Dihapus');
        expect(html).not.toContain('attr-uuid-1111');
        expect(html).not.toContain('attr-uuid-2222');
    });

    it('renders qty x unit_price and subtotal for a cashier receipt fixture', () => {
        const html = renderReceipt({
            orders: [{ ...baseOrder, quantity: '3', unit_price: '35000.00', subtotal: '105000.00', product: 'Kartu Nama' }],
            grand_total: '105000.00',
        });

        expect(html).toContain('Kartu Nama');
        expect(html).toContain('3 pcs');
        expect(html).not.toContain('3 pcs x Rp 35.000');
        expect(html).toContain('Subtotal item');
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

    it('prints Jasa desain when the pricing breakdown carries a positive fee', () => {
        const html = renderReceipt({
            orders: [{
                ...pricedOrder,
                pricing_breakdown: {
                    ...pricedOrder.pricing_breakdown!,
                    design_fee: '25000.00',
                    line_total: '1155000.00',
                },
            }],
        });

        expect(html).toContain('<span>+ Jasa desain</span>');
        expect(html).toContain('Rp 25.000');
        expect(html.indexOf('+ Laminating Glossy')).toBeLessThan(html.indexOf('+ Jasa desain'));
        expect(html.indexOf('+ Jasa desain')).toBeLessThan(html.indexOf('Catatan: Cetak dua sisi'));
    });

    it('omits Jasa desain for a missing or zero design fee', () => {
        expect(renderReceipt({ orders: [pricedOrder] })).not.toContain('Jasa desain');

        const zero = renderReceipt({
            orders: [{
                ...pricedOrder,
                pricing_breakdown: { ...pricedOrder.pricing_breakdown!, design_fee: '0.00' },
            }],
        });

        expect(zero).not.toContain('Jasa desain');
    });

    it('prints Biaya setup and v2 spec details for new orders', () => {
        const html = renderReceipt({
            orders: [{
                ...pricedOrder,
                variant_name: 'Hitam XL',
                sides: 2,
                page_count: 40,
                setup_fee: '5000.00',
                pricing_breakdown: {
                    ...pricedOrder.pricing_breakdown!,
                    setup_fee: '25000.00',
                    line_total: '1155000.00',
                },
            }],
        });

        expect(html).toContain('Hitam XL · 2 Sisi · 40 hal');
        expect(html).toContain('<span>+ Biaya setup</span>');
        expect(html).toContain('Rp 25.000');
        expect(html).toMatch(/class="flex justify-between gap-2 tabular-nums"><span>\+ Biaya setup<\/span><span class="text-right whitespace-nowrap">Rp 25\.000<\/span>/);
        expect(html.indexOf('+ Laminating Glossy')).toBeLessThan(html.indexOf('+ Biaya setup'));
        expect(html.indexOf('+ Biaya setup')).toBeLessThan(html.indexOf('Catatan: Cetak dua sisi'));
    });

    it('falls back to order setup_fee and renders no v2 details for default orders', () => {
        const html = renderReceipt({
            orders: [{
                ...pricedOrder,
                setup_fee: '10000.00',
                pricing_breakdown: {
                    ...pricedOrder.pricing_breakdown!,
                    line_total: '1140000.00',
                },
            }],
        });

        expect(html).toContain('<span>+ Biaya setup</span>');
        expect(html).toContain('Rp 10.000');
        expect(html).not.toContain('2 Sisi');
        expect(html).not.toContain(' hal</p>');

        const legacy = renderReceipt({ orders: [pricedOrder] });
        expect(legacy).not.toContain('Biaya setup');
        expect(legacy).not.toContain('2 Sisi');
    });

    it('labels priced attribute rows with their pricing unit and m2 multiplier', () => {
        const html = renderReceipt({
            orders: [{
                ...pricedOrder,
                pricing_breakdown: {
                    base_amount: '200000.00',
                    attributes: [
                        { id: 'a1', name: 'Mata Ayam', quantity: 4, amount: '8000.00', pricing_unit: 'per_pcs', multiplier: 4 },
                        { id: 'a2', name: 'Laminating Glossy', quantity: 1, amount: '30000.00', pricing_unit: 'per_m2', multiplier: 6 },
                    ],
                    line_total: '238000.00',
                },
            }],
        });

        expect(html).toContain('Mata Ayam x 4 pcs');
        expect(html).toContain('Laminating Glossy (6 m2)');
    });

    it('renders the production ticket money-free even when priced rows exist', () => {
        const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
        queryClient.setQueryData(['invoice', 'ticket', 'inv-1'], {
            invoice: {
                ...baseInvoice,
                orders: [{
                    ...pricedOrder,
                    pricing_breakdown: { ...pricedOrder.pricing_breakdown!, design_fee: '25000.00' },
                }],
            },
        });

        const html = renderToStaticMarkup(
            <QueryClientProvider client={queryClient}>
                <MemoryRouter initialEntries={['/orders/inv-1/ticket']}>
                    <Routes>
                        <Route path="/orders/:id/ticket" element={<TicketPage />} />
                    </Routes>
                </MemoryRouter>
            </QueryClientProvider>
        );

        expect(html).toContain('Tiket Perintah Kerja');
        expect(html).toContain('Spanduk Flexi China 280g');
        expect(html).not.toContain('Rp');
        expect(html).not.toContain('Jasa desain');
        expect(html).not.toContain('Harga dasar');
        expect(html).not.toContain('Subtotal');
    });

    it('renders the 80mm default receipt settings when custom settings are absent', () => {
        const html = renderReceipt({
            branch: { id: 'b-1', name: 'Cabang Utama', address: 'Jl. Mawar 1', phone: '08123456789' },
        });

        expect(html).toContain('w-[80mm]');
        expect(html).toContain('text-[11px]');
        expect(html).toContain('w-[55mm]');
        expect(html).toContain('@page { size: 80mm auto; margin: 2mm; }');
        expect(html).toContain('receipt-sheet');
        expect(html).toContain('receipt-thermal-80mm');
        expect(html).toContain('font-mono');
        expect(html).toContain('data-columns="44"');
        expect(html).toContain('print-color-exact');
        expect(html).toMatch(/<article[^>]*class="[^"]*\bp-2\b/);
        expect(html).toContain('leading-snug');
        expect(html).not.toContain('leading-tight');
        expect(html).toContain('border-dashed border-black');
        expect(html).not.toContain('receipt-58mm');
        expect(html).not.toContain('receipt-thermal-58mm');
        expect(html).toContain('Syarat &amp; Ketentuan:');
        expect(html).toContain('6. Wajib tunjukkan nota saat pengambilan.');
        expect(html).toContain('Terima kasih atas pesanan Anda.');
        expect(html).not.toContain('data-testid="payment-info"');
    });

    it('renders 58mm receipt settings with width-specific article and logo classes', () => {
        const html = renderReceipt({
            branch: {
                id: 'b-1',
                name: 'Cabang Utama',
                receipt_settings: {
                    paper_width: '58mm',
                    header_note: null,
                    payment_info: null,
                    terms: ['1. Pesanan ACC & DP tidak dapat dibatalkan.'],
                    footer: 'Terima kasih atas pesanan Anda.',
                },
            },
        });

        expect(html).toContain('w-[58mm]');
        expect(html).toContain('text-[10.5px]');
        expect(html).toContain('leading-tight');
        expect(html).not.toContain('leading-snug');
        expect(html).toContain('w-[40mm]');
        expect(html).toContain('@page { size: 58mm auto; margin: 2mm; }');
        expect(html).toContain('receipt-sheet');
        expect(html).toContain('receipt-thermal-58mm');
        expect(html).toContain('receipt-58mm');
        expect(html).toContain('font-mono');
        expect(html).toContain('p-1.5');
        expect(html).toContain('data-columns="32"');
        expect(html).toContain('print-color-exact');
        expect(html).toContain('max-w-[80mm]');
        expect(html).not.toContain('max-w-[58mm]');
        expect(html).not.toContain('w-[80mm] text-[11px]');
        expect(html).not.toContain('w-[55mm]');
        expect(html).not.toContain('receipt-thermal-80mm');
        expect(html).not.toContain('data-columns="44"');
    });

    it('renders custom 80mm article and logo classes explicitly', () => {
        const html = renderReceipt({
            branch: {
                id: 'b-1',
                name: 'Cabang Utama',
                receipt_settings: {
                    paper_width: '80mm',
                    header_note: null,
                    payment_info: null,
                    terms: ['1. Pesanan ACC & DP tidak dapat dibatalkan.'],
                    footer: 'Terima kasih atas pesanan Anda.',
                },
            },
        });

        expect(html).toContain('w-[80mm]');
        expect(html).toContain('text-[11px]');
        expect(html).toContain('w-[55mm]');
        expect(html).toContain('@page { size: 80mm auto; margin: 2mm; }');
        expect(html).toContain('receipt-sheet');
        expect(html).toContain('receipt-thermal-80mm');
        expect(html).toContain('data-columns="44"');
        expect(html).not.toContain('receipt-58mm');
    });

    it('renders a real Code-128 barcode of the invoice number after the footer terms', () => {
        const html = renderReceipt();
        const encoded = encodeCode128B('INV-001');

        expect(encoded).not.toBeNull();
        expect(html).toContain('receipt-barcode-wrap');
        expect(html).toContain('border-t border-dashed border-black');
        expect(html).toContain('data-testid="receipt-barcode"');
        expect(html.split('data-testid="receipt-barcode"')).toHaveLength(2);
        expect(html).toContain('aria-label="Barcode INV-001"');
        expect(html).toContain('h-[10mm]');
        expect(html).toContain('max-w-[68mm]');
        expect(html.indexOf('data-testid="receipt-barcode"')).toBeGreaterThan(
            html.indexOf('Syarat &amp; Ketentuan:')
        );
        expect(html.indexOf('data-testid="receipt-barcode"')).toBeGreaterThan(
            html.indexOf('Terima kasih atas pesanan Anda.')
        );

        const rects = [...html.matchAll(/<rect[^>]*x="(\d+)"[^>]*width="(\d+)"/g)].map((match) => ({
            x: Number(match[1]),
            width: Number(match[2]),
        }));
        const expectedRuns: Array<{ x: number; width: number }> = [];
        let runStart = -1;
        const modules = encoded?.modules ?? '';
        for (let index = 0; index < modules.length; index += 1) {
            if (modules[index] === '1') {
                if (runStart === -1) {
                    runStart = index;
                }
            } else if (runStart !== -1) {
                expectedRuns.push({ x: runStart, width: index - runStart });
                runStart = -1;
            }
        }
        if (runStart !== -1) {
            expectedRuns.push({ x: runStart, width: modules.length - runStart });
        }
        expect(rects).toEqual(expectedRuns);
    });

    it('renders the compact 58mm barcode width and omits an unencodable barcode', () => {
        const compact = renderReceipt({
            branch: {
                id: 'b-1',
                name: 'Cabang Utama',
                receipt_settings: {
                    paper_width: '58mm',
                    header_note: null,
                    payment_info: null,
                    terms: ['1. Pesanan ACC & DP tidak dapat dibatalkan.'],
                    footer: 'Terima kasih atas pesanan Anda.',
                },
            },
        });

        expect(compact).toContain('max-w-[48mm]');
        expect(compact).not.toContain('max-w-[68mm]');

        const unencodable = renderReceipt({ invoice_number: 'INV-€01' });

        expect(unencodable).not.toContain('data-testid="receipt-barcode"');
        expect(unencodable).not.toContain('<rect');
        expect(unencodable).toContain('No. Nota  : INV-€01');
    });

    it('renders header_note directly beneath the branch phone and omits it when empty', () => {
        const html = renderReceipt({
            branch: {
                id: 'b-1',
                name: 'Cabang Utama',
                phone: '08123456789',
                receipt_settings: {
                    paper_width: '80mm',
                    header_note: 'WA CS 0899',
                    payment_info: null,
                    terms: ['1. Pesanan ACC & DP tidak dapat dibatalkan.'],
                    footer: 'Terima kasih atas pesanan Anda.',
                },
            },
        });

        expect(html).toContain('WA CS 0899');
        expect(html.indexOf('08123456789')).toBeLessThan(html.indexOf('WA CS 0899'));
        expect(html.indexOf('WA CS 0899')).toBeLessThan(html.indexOf('No. Nota'));

        const absent = renderReceipt({
            branch: {
                id: 'b-1',
                name: 'Cabang Utama',
                phone: '08123456789',
                receipt_settings: {
                    paper_width: '80mm',
                    header_note: '   ',
                    payment_info: null,
                    terms: ['1. Pesanan ACC & DP tidak dapat dibatalkan.'],
                    footer: 'Terima kasih atas pesanan Anda.',
                },
            },
        });
        const header = absent.slice(
            absent.indexOf('08123456789'),
            absent.indexOf('</header>')
        );

        expect(header).not.toContain('<p>');
    });

    it('renders payment_info in a dashed box only for unpaid and down-payment invoices', () => {
        const branch = {
            id: 'b-1',
            name: 'Cabang Utama',
            receipt_settings: {
                paper_width: '80mm' as const,
                header_note: null,
                payment_info: 'Transfer BCA 123456 a.n. Alja',
                terms: ['1. Pesanan ACC & DP tidak dapat dibatalkan.'],
                footer: 'Terima kasih atas pesanan Anda.',
            },
        };

        for (const status of [0, 1]) {
            const html = renderReceipt({ status, branch });
            const tag = html.match(/<div[^>]*data-testid="payment-info"[^>]*>/)?.[0] ?? '';

            expect(html).toContain('Transfer BCA 123456 a.n. Alja');
            expect(tag).toContain('border-dashed');
        }

        for (const status of [2, 3]) {
            const html = renderReceipt({ status, branch });

            expect(html).not.toContain('Transfer BCA 123456 a.n. Alja');
            expect(html).not.toContain('data-testid="payment-info"');
        }

        const empty = renderReceipt({
            status: 0,
            branch: {
                ...branch,
                receipt_settings: { ...branch.receipt_settings, payment_info: '   ' },
            },
        });

        expect(empty).not.toContain('data-testid="payment-info"');
    });

    it('renders custom terms lines and footer in place of the defaults', () => {
        const html = renderReceipt({
            branch: {
                id: 'b-1',
                name: 'Cabang Utama',
                receipt_settings: {
                    paper_width: '80mm',
                    header_note: null,
                    payment_info: null,
                    terms: ['1. Baris pertama kustom.', 'Baris kedua kustom.'],
                    footer: 'Sampai jumpa di cabang kami.',
                },
            },
        });

        expect(html).toContain('Syarat &amp; Ketentuan:');
        expect(html).toContain('<p>1. Baris pertama kustom.</p>');
        expect(html).toContain('<p>Baris kedua kustom.</p>');
        expect(html).toContain('Sampai jumpa di cabang kami.');
        expect(html).not.toContain('6. Wajib tunjukkan nota saat pengambilan.');
        expect(html).not.toContain('Terima kasih atas pesanan Anda.');
        expect(html.indexOf('1. Baris pertama kustom.')).toBeLessThan(
            html.indexOf('Sampai jumpa di cabang kami.')
        );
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

        expect(html).toMatch(/<span>Tunai<\/span><span[^>]*>Rp 200\.000/);
        expect(html).toMatch(/<span>Kembali<\/span><span[^>]*>Rp 100\.000/);
        expect(html).toMatch(/Transfer · 30 Nov/);
        expect(html).toMatch(/Tunai · 30 Nov/);
        expect(html.indexOf('Transfer · 30 Nov')).toBeLessThan(html.indexOf('Tunai · 30 Nov'));
        expect(html).not.toContain('Pembayaran: Tunai - DP');
    });

    it('prints BOM, setup, discount and min-charge itemized rows', () => {
        const html = renderReceipt({
            orders: [{
                ...pricedOrder,
                pricing_breakdown: {
                    ...pricedOrder.pricing_breakdown!,
                    setup_fee: '15000.00',
                    min_charge_applied: true,
                    min_charge_adjustment: '5000.00',
                    bom_items: [{
                        id: 'bom-1',
                        name: 'Plastik Packing',
                        quantity: 100,
                        unit: 'pcs',
                        unit_price: '100.00',
                        amount: '10000.00',
                    }],
                    discounts: [{ type: 'quantity_tier', label: 'Diskon Grosir', percent: '10.00', amount: '18000.00' }],
                },
            }],
        });

        expect(html).toContain('+ Plastik Packing');
        expect(receiptText(html)).toContain('100 pcs × Rp 100');
        expect(html).toContain('+ Biaya setup');
        expect(html).toContain('- Diskon Grosir (10%)');
        expect(html).toContain('-Rp 18.000');
        expect(html).toContain('+ Penyesuaian Min. Order');
        expect(html).toContain('Rp 5.000');
    });

    it('prints manual-price rows with Harga khusus and non-priced finishing', () => {
        const html = renderReceipt({
            orders: [{
                ...pricedOrder,
                is_manual_price: true,
                pricing_breakdown: {
                    base_amount: '100000.00',
                    product_base_amount: '100000.00',
                    base_unit_price: '50000.00',
                    charge_multiplier: 2,
                    raw_units: 2,
                    charge_unit: 'pcs',
                    is_manual_price: true,
                    attributes: [],
                    line_total: '100000.00',
                },
                attribute_names: ['Laminating'],
                selected_attributes: ['attr-laminating'],
                attribute_quantities: { 'attr-laminating': 1 },
            }],
        });

        expect(html).toContain('Harga khusus');
        expect(receiptText(html)).toContain('2 pcs × Rp 50.000');
        expect(html).toContain('Finishing: Laminating');
        expect(html).not.toContain('+ Laminating');
    });

    it('prints drift note and no current-catalog formula', () => {
        const html = renderReceipt({
            orders: [{
                ...pricedOrder,
                pricing_breakdown: {
                    ...pricedOrder.pricing_breakdown!,
                    historical_drift: true,
                },
            }],
        });

        expect(html).toContain('Harga sesuai transaksi saat pemesanan');
        expect(receiptText(html)).not.toContain('× Rp');
    });

    it('prints a numbered heading with the item count', () => {
        const second: Order = { ...baseOrder, id: 'order-2', product: 'Brosur A5' };
        const html = renderReceipt({ orders: [pricedOrder, second] });

        expect(html).toContain('RINCIAN PESANAN (2 Item)');
        expect(html).toContain('1. Spanduk Flexi China 280g');
        expect(html).toContain('2. Brosur A5');
    });

    it('prints deadline, priority and customer phone in the meta block', () => {
        const html = renderReceipt({
            customer: { id: 'c-1', name: 'Budi Santoso', phone: '0812-xxxx' },
            deadline: '2026-12-20',
            priority: 2,
        });

        expect(html).toContain('No. Nota  : INV-001');
        expect(html).toContain('Pelanggan : Budi Santoso (0812-xxxx)');
        expect(html).toContain('Tenggat   : 20 Des 2026');
        expect(html).toContain('Prioritas : Tinggi');

        const normal = renderReceipt({ priority: 0 });

        expect(normal).not.toContain('Prioritas :');
    });
});

describe('ReceiptPage live interactions', () => {
    let dom: MiniDom;
    let container: MiniElement;
    let root: Root;
    let createRootFn: typeof import('react-dom/client').createRoot;
    let mounted = false;

    beforeAll(async () => {
        dom = installMiniDom();
        const reactDomClient = await import('react-dom/client');
        createRootFn = reactDomClient.createRoot;
    });

    beforeEach(() => {
        container = dom.createContainer();
        root = createRootFn(container as unknown as Element);
        mounted = false;
        dom.document.activeElement = dom.document.body;
        receiptMock.mockReset();
        navigateSpy.mockReset();
    });

    afterEach(async () => {
        if (mounted) {
            await act(async () => {
                root.unmount();
            });
            mounted = false;
        }
        container.remove();
        for (const child of [...dom.document.body.childNodes]) {
            if (child !== (container as unknown as MiniElement)) {
                dom.document.body.removeChild(child);
            }
        }
        dom.document.activeElement = dom.document.body;
    });

    function buttonsByLabel(label: string): MiniElement[] {
        const buttons = container.querySelectorAll('button') as MiniElement[];

        return buttons.filter((button) => button.getAttribute('aria-label') === label);
    }

    function buttonByText(text: string): MiniElement | undefined {
        const buttons = container.querySelectorAll('button') as MiniElement[];

        return buttons.find((button) => (button.textContent ?? '').trim() === text);
    }

    async function mountReceipt(): Promise<void> {
        const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });

        await act(async () => {
            root.render(
                <QueryClientProvider client={queryClient}>
                    <MemoryRouter initialEntries={['/orders/inv-1/receipt']}>
                        <Routes>
                            <Route path="/orders/:id/receipt" element={<ReceiptPage />} />
                        </Routes>
                    </MemoryRouter>
                </QueryClientProvider>
            );
        });
        mounted = true;
        await flushQueries();
    }

    async function flushQueries(): Promise<void> {
        for (let index = 0; index < 20; index += 1) {
            await act(async () => {
                await Promise.resolve();
                await new Promise((resolve) => {
                    setTimeout(resolve, 0);
                });
            });
        }
    }

    it('shows sanitized error with Coba lagi refetch and Kembali navigate', async () => {
        receiptMock
            .mockRejectedValueOnce(new Error('Network Error'))
            .mockResolvedValueOnce({ invoice: { ...baseInvoice, orders: [] } });
        await mountReceipt();

        expect(container.textContent).toContain('Tidak dapat memuat nota.');
        expect(container.textContent).toContain('Network Error');

        const retry = buttonByText('Coba lagi');
        expect(retry).toBeDefined();
        const back = buttonByText('Kembali');
        expect(back).toBeDefined();

        await act(async () => {
            fireEvent(back!, 'click');
        });
        expect(navigateSpy).toHaveBeenCalledWith(-1);

        await act(async () => {
            fireEvent(retry!, 'click');
        });
        await flushQueries();

        expect(receiptMock.mock.calls.length).toBeGreaterThanOrEqual(2);
    });

    it('toggles preview width between 80mm and 58mm without persisting settings', async () => {
        receiptMock.mockResolvedValue({ invoice: { ...baseInvoice, orders: [pricedOrder] } });
        await mountReceipt();

        expect(container.textContent).toContain('Kertas 80mm');
        const preview80 = buttonsByLabel('Pratinjau 80mm')[0];
        const preview58 = buttonsByLabel('Pratinjau 58mm')[0];
        expect(preview80).toBeDefined();
        expect(preview58).toBeDefined();
        expect(preview80!.getAttribute('aria-pressed')).toBe('true');
        expect(preview58!.getAttribute('aria-pressed')).toBe('false');

        await act(async () => {
            fireEvent(preview58!, 'click');
        });

        const preview80After = buttonsByLabel('Pratinjau 80mm')[0];
        const preview58After = buttonsByLabel('Pratinjau 58mm')[0];

        expect(preview58After).toBeDefined();
        expect(preview80After).toBeDefined();
        expect(preview58After!.getAttribute('aria-pressed')).toBe('true');
        expect(preview80After!.getAttribute('aria-pressed')).toBe('false');

        const articles = container.querySelectorAll('article') as MiniElement[];
        const article = articles[0];
        expect(article).toBeDefined();
        expect(article!.getAttribute('data-columns')).toBe('32');
        expect(article!.className).toContain('receipt-58mm');
        expect(container.textContent).toContain('Kertas 58mm');

        const divs = container.querySelectorAll('div') as MiniElement[];
        const toolbar = divs.find((div) => div.className.includes('no-print'));
        expect(toolbar).toBeDefined();
        expect(toolbar!.className).toContain('max-w-[80mm]');
        expect(toolbar!.className).not.toContain('max-w-[58mm]');
        // The @page rule is rendered as a <style> child of the article.
        const styles = container.querySelectorAll('style') as MiniElement[];
        const styleText = styles.map((s) => s.textContent ?? '').join('\n');
        expect(styleText).toContain('@page { size: 58mm auto');
    });
});
