import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act } from 'react';
import type { Root } from 'react-dom/client';
import { renderToStaticMarkup } from 'react-dom/server';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';

import { api } from '../../api/queries';
import type { Invoice, Order } from '../../api/types';
import { AuthProvider } from '../../auth/AuthProvider';
import { AuthContext } from '../../auth/context';
import type { AuthUser } from '../../auth/types';
import { buildWhatsAppUrl, waOrderReadyMessage, waPaymentReminderMessage } from '../../lib/whatsapp';
import {
    clickElement,
    fireEvent,
    installMiniDom,
    MiniElement,
    type MiniDom,
} from '../../test/miniDom';
import { buildFollowUpPayload, FollowUpDialog } from './FollowUpDialog';
import { buildDeliveryPayload, cancelEligibility, OrdersPage } from './OrdersPage';

const navigateSpy = vi.hoisted(() => vi.fn());

vi.mock('react-router', async (importOriginal) => {
    const actual = await importOriginal<typeof import('react-router')>();

    return {
        ...actual,
        useNavigate: () => navigateSpy,
    };
});

const order = (overrides: Partial<Order> = {}): Order => ({
    id: 'order-1',
    product_id: 'p-banner',
    material_id: 'm-flexy',
    product: 'Spanduk Flexy',
    material: 'Flexy',
    customer_type: 'Reguler',
    discount_amount: '0.00',
    file_name: 'spanduk_toko.pdf',
    notes: null,
    area: '2.00',
    width: '2',
    length: '1',
    quantity: '1',
    selected_attributes: [],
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
    ...overrides,
});

const invoice = (overrides: Partial<Invoice> = {}): Invoice => ({
    id: 'inv-1',
    invoice_number: 'INV-001',
    branch: null,
    customer: { id: 'cust-1', name: 'Toko Sinar', phone: null },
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
    accounts_receivable: '100000.00',
    grand_total: '100000.00',
    orders: [order()],
    ...overrides,
});

const pricedOrder = order({
    width: '2.5',
    length: '2',
    area: '5.00',
    selected_attributes: ['attr-laminating'],
    attribute_names: ['Laminating Glossy'],
    attribute_quantities: { 'attr-laminating': 2 },
    pricing_breakdown: {
        base_amount: '200000.00',
        attributes: [{ id: 'attr-laminating', name: 'Laminating Glossy', quantity: 2, amount: '930000.00' }],
        line_total: '1130000.00',
    },
});

const listKey = ['orders', 'list', '', '', '0', '0', 'priority', 'desc', 1] as const;

function renderOrdersPage(current: Invoice, detailInvoiceId?: string): string {
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    queryClient.setQueryData(listKey, {
        data: [current],
        links: { first: null, last: null, prev: null, next: null },
        meta: { current_page: 1, last_page: 1, per_page: 20, total: 1 },
    });

    if (detailInvoiceId) {
        queryClient.setQueryData(['invoice', 'detail', detailInvoiceId], { invoice: current });
    }

    return renderToStaticMarkup(
        <QueryClientProvider client={queryClient}>
            <AuthProvider>
                <MemoryRouter>
                    <OrdersPage initialDetailInvoiceId={detailInvoiceId} />
                </MemoryRouter>
            </AuthProvider>
        </QueryClientProvider>
    );
}

describe('OrdersPage cancel action', () => {
    it('offers cancellation for an unpaid invoice whose orders all wait in the queue', () => {
        const html = renderOrdersPage(invoice());

        expect(cancelEligibility(invoice())).toEqual({ allowed: true, reason: null });
        // Batalkan is destructive: only in the overflow menu, never a visible button.
        expect(html).not.toContain('>Batalkan<');
        expect(html).toContain('aria-label="Aksi lainnya untuk INV-001"');
    });

    it('allows cancellation for paid and DP invoices with no picked-up items', () => {
        for (const current of [
            invoice({ status: 1, dp_amount: '50000.00', accounts_receivable: '50000.00' }),
            invoice({ status: 2, dp_amount: '0.00', accounts_receivable: '0.00' }),
        ]) {
            expect(cancelEligibility(current)).toEqual({ allowed: true, reason: null });
            const html = renderOrdersPage(current);
            expect(html).not.toContain('>Batalkan<');
            expect(html).toContain('aria-label="Aksi lainnya untuk INV-001"');
        }
    });

    it('allows cancellation after production started when nothing has been picked up', () => {
        const started = invoice({ orders: [order({ status: 1 })] });

        expect(cancelEligibility(started)).toEqual({ allowed: true, reason: null });
        const html = renderOrdersPage(started);
        expect(html).not.toContain('>Batalkan<');
        expect(html).toContain('aria-label="Aksi lainnya untuk INV-001"');
    });

    it('hides cancellation for a cancelled invoice', () => {
        const cancelled = invoice({ status: 3 });
        const html = renderOrdersPage(cancelled);

        expect(cancelEligibility(cancelled)).toEqual({
            allowed: false,
            reason: 'Invoice sudah dibatalkan.',
        });
        expect(html).not.toContain('>Batalkan<');
        expect(html).toContain('>Terkunci<');
        expect(html).toContain('aria-label="Terkunci: Invoice sudah dibatalkan."');
        expect(html).toContain('title="Invoice sudah dibatalkan."');
    });

    it('hides cancellation when any item or part of the invoice was picked up', () => {
        const reason = 'Invoice yang sudah diambil sebagian atau seluruhnya tidak dapat dibatalkan.';

        for (const blocked of [
            invoice({ orders: [order({ pickup_status: 1 })] }),
            invoice({ pickup_status: 1 }),
            invoice({ pickup_status: 2 }),
        ]) {
            expect(cancelEligibility(blocked)).toEqual({ allowed: false, reason });
            const html = renderOrdersPage(blocked);
            expect(html).not.toContain('>Batalkan<');
            expect(html).toContain('>Terkunci<');
            expect(html).toContain(`aria-label="Terkunci: ${reason}"`);
            expect(html).toContain(`title="${reason}"`);
        }
    });
});

describe('OrdersPage DP override action', () => {
    it('offers Atur Minimal DP only for an unpaid invoice with no payment', () => {
        // Unpaid: Detail / Nota / Tindak Lanjut are visible, so Atur Minimal DP sits in overflow.
        const unpaid = renderOrdersPage(invoice());
        expect(unpaid).toContain('aria-label="Aksi lainnya untuk INV-001"');
        expect(unpaid).not.toContain('aria-label="Atur Minimal DP"');
        expect(renderOrdersPage(invoice({ status: 1 }))).not.toContain('aria-label="Atur Minimal DP"');
        expect(
            renderOrdersPage(
                invoice({
                    payments: [
                        {
                            id: 'pay-1',
                            amount: '10000.00',
                            cash_received: null,
                            change_amount: null,
                            payment_method: 'Cash',
                            type: 'down_payment',
                            cashier_name: 'Kasir',
                            created_at: '2026-11-30T10:00:00+07:00',
                        },
                    ],
                })
            )
        ).not.toContain('aria-label="Atur Minimal DP"');
    });

    it('shows the effective minimum DP and the override reason in the detail modal', () => {
        const html = renderOrdersPage(
            invoice({ effective_min_dp_percent: '50.00', min_dp_override_reason: 'Kesepakatan khusus' }),
            'inv-1'
        );

        expect(html).toContain('>Minimal DP</dt>');
        expect(html).toContain('50%');
        expect(html).toContain('Alasan: Kesepakatan khusus');
    });

    it('offers Atur Minimal DP from the detail modal only for an eligible invoice', () => {
        const detail = (current: Invoice) =>
            /Detail INV-001[\s\S]*$/.exec(renderOrdersPage(current, 'inv-1'))?.[0] ?? '';

        expect(detail(invoice())).toContain('>Atur Minimal DP<');
        expect(detail(invoice({ status: 1 }))).not.toContain('>Atur Minimal DP<');
        expect(detail(invoice({ status: 2 }))).not.toContain('>Atur Minimal DP<');
    });
});

describe('OrdersPage discount action', () => {
    it('offers Atur Diskon only for unpaid and DP invoices', () => {
        // Unpaid: Atur Diskon sits in the overflow menu behind the trigger.
        const unpaid = renderOrdersPage(invoice());
        expect(unpaid).toContain('aria-label="Aksi lainnya untuk INV-001"');
        expect(unpaid).not.toContain('aria-label="Atur Diskon"');
        // DP: Detail / Nota / Tindak Lanjut are visible, so Atur Diskon also sits in overflow.
        const dp = renderOrdersPage(invoice({ status: 1 }));
        expect(dp).toContain('aria-label="Aksi lainnya untuk INV-001"');
        expect(dp).not.toContain('aria-label="Atur Diskon"');
        expect(renderOrdersPage(invoice({ status: 2 }))).not.toContain('aria-label="Atur Diskon"');
        expect(renderOrdersPage(invoice({ status: 3 }))).not.toContain('aria-label="Atur Diskon"');
    });
});

describe('OrdersPage Nota entry points', () => {
    it('shows Nota as the second visible row action', () => {
        const html = renderOrdersPage(invoice());

        expect(html).toContain('aria-label="Detail"');
        expect(html).toContain('aria-label="Nota"');
        expect(html).toContain('aria-label="Tindak Lanjut"');
        expect(html.indexOf('aria-label="Detail"')).toBeLessThan(html.indexOf('aria-label="Nota"'));
        expect(html.indexOf('aria-label="Nota"')).toBeLessThan(
            html.indexOf('aria-label="Tindak Lanjut"')
        );
    });

    it('shows the Cetak Nota link in the detail modal only when a detail is loaded', () => {
        const withDetail = renderOrdersPage(invoice(), 'inv-1');

        expect(withDetail).toContain('href="/orders/inv-1/receipt"');
        expect(withDetail).toMatch(/>\s*Cetak Nota\s*</);

        const withoutDetail = renderOrdersPage(invoice());

        expect(withoutDetail).not.toContain('href="/orders/inv-1/receipt"');
        expect(withoutDetail).not.toContain('Cetak Nota');
    });
});

describe('OrdersPage follow-up toggle', () => {
    it('sends the flag with a trimmed optional note and omits a blank note', () => {
        expect(buildFollowUpPayload(true, '  Hubungi besok  ')).toEqual({
            follow_up: true,
            follow_up_note: 'Hubungi besok',
        });
        expect(buildFollowUpPayload(false, '   ')).toEqual({
            follow_up: false,
            follow_up_note: undefined,
        });
    });

    it('renders the stored follow-up state and note in the dialog', () => {
        const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
        const html = renderToStaticMarkup(
            <QueryClientProvider client={queryClient}>
                <FollowUpDialog
                    invoice={invoice({ follow_up: true, follow_up_note: 'Hubungi besok' })}
                    onClose={() => undefined}
                />
            </QueryClientProvider>
        );

        expect(html).toContain('type="checkbox"');
        expect(html).toContain('checked=""');
        expect(html).toContain('Hubungi besok');
    });
});

describe('OrdersPage order priority', () => {
    it('renders a 1-3 priority select for every order with the current value selected', () => {
        const html = renderOrdersPage(
            invoice({ orders: [order({ priority: 3 })] }),
            'inv-1'
        );

        expect(html).toContain('>Prioritas<');
        expect(html).toMatch(/<option value="3" selected="">3 Urgent<\/option>/);
        expect(html).toContain('<option value="1">1 Normal</option>');
        expect(html).not.toContain('<option value="4">');
        expect(html).not.toContain('<option value="5">');
        const prioritySelect = html.match(/<label[^>]*>Prioritas<\/label><select[^>]*>([\s\S]*?)<\/select>/);
        expect(prioritySelect?.[1]).not.toContain('value="0"');
    });

    it('sorts the list by priority descending by default', () => {
        const html = renderOrdersPage(invoice());

        expect(html).toMatch(/<th[^>]*aria-sort="descending"[^>]*><button[^>]*aria-label="Urutkan Prioritas"/);
    });
});

describe('OrdersPage priority fee', () => {
    it('shows the priority fee row between Harga Jual and Diskon', () => {
        const html = renderOrdersPage(
            invoice({
                priority: 2,
                priority_fee_type: 'percent',
                priority_fee_value: '10.00',
                priority_fee: '10000.00',
                grand_total: '110000.00',
                accounts_receivable: '110000.00',
            }),
            'inv-1'
        );

        expect(html).toContain('<span>Biaya prioritas (Tinggi 10%)</span>');
        expect(html).toContain('Rp 10.000');
        expect(html.indexOf('<span>Harga Jual</span>')).toBeLessThan(html.indexOf('Biaya prioritas'));
        expect(html.indexOf('Biaya prioritas')).toBeLessThan(html.indexOf('<span>Diskon</span>'));
    });

    it('omits the priority fee row when the fee is zero', () => {
        const html = renderOrdersPage(invoice(), 'inv-1');

        expect(html).not.toContain('Biaya prioritas');
    });
});

describe('OrdersPage filters', () => {
    it('offers unpaid, cancelled (status 3), and follow-up filters', () => {
        const html = renderOrdersPage(invoice());

        expect(html).toContain('items-end');
        expect(html).toContain('flex h-10 min-w-0 items-center');
        expect(html).not.toContain('sm:pb-1');
        expect(html).toContain('>Belum lunas<');
        expect(html).toContain('>Tindak lanjut saja<');
        expect(html).toContain('<option value="3">Dibatalkan</option>');
        expect(html).toContain('>Status pembayaran<');
    });
});

describe('OrdersPage submitter and item labels', () => {
    it('labels the invoice submitter as Diinput oleh in the table, mobile line and detail modal', () => {
        const html = renderOrdersPage(
            invoice({ designer: { id: 'u-1', name: 'Dewi' } }),
            'inv-1'
        );

        expect(html).not.toContain('>Diinput oleh</th>');
        expect(html).toContain('Diinput oleh: Dewi');
        expect(html).toContain('>Diinput oleh</dt>');
        expect(html).not.toContain('>Desainer</th>');
        expect(html).not.toContain('Desainer: Dewi');
        expect(html).not.toContain('>Desainer</dt>');
    });

    it('omits the Diinput oleh mobile line and detail row when there is no submitter', () => {
        const html = renderOrdersPage(invoice({ designer: null }), 'inv-1');

        expect(html).not.toContain('Diinput oleh:');
        expect(html).not.toContain('>Diinput oleh</dt>');
        expect(html).not.toContain('>Diinput oleh</th>');
    });

    it('shows the product first with its own file line, spec, dimensions and claimant', () => {
        const html = renderOrdersPage(
            invoice({
                designer: { id: 'u-1', name: 'Dewi' },
                orders: [order({
                    product: 'Spanduk Flexy',
                    material: 'Flexy',
                    file_name: 'spanduk_toko.pdf',
                    notes: 'Cetak dua sisi',
                    designer: { id: 'u-2', name: 'Rani' },
                    requires_design: true,
                })],
            }),
            'inv-1'
        );
        const table = /<div role="region" aria-label="Item pesanan"[\s\S]*?<\/table>/.exec(html)?.[0] ?? '';

        expect(table).toContain('>Spanduk Flexy</p>');
        expect(table).toContain('Flexy');
        expect(table).toContain('spanduk_toko.pdf');
        expect(table).not.toContain('Flexy · spanduk_toko.pdf');
        expect(table).toContain('Lebar 2 m x Panjang 1 m');
        expect(table).toContain('Catatan: Cetak dua sisi');
        expect(table).toContain('Desainer: Rani');
        expect(table.indexOf('Spanduk Flexy')).toBeLessThan(table.indexOf('spanduk_toko.pdf'));
        expect(table.indexOf('spanduk_toko.pdf')).toBeLessThan(table.indexOf('>Flexy</p>'));
        expect(table.lastIndexOf('Catatan: Cetak dua sisi')).toBeGreaterThan(table.indexOf('Desainer: Rani'));
        expect(table).not.toContain('Dewi');
    });

    it('shows the compact pipeline stepper and file proof card in the detail modal', () => {
        const html = renderOrdersPage(
            invoice({
                orders: [order({
                    product: 'Spanduk Flexy',
                    material: 'Flexy',
                    file_name: 'spanduk_toko.pdf',
                    notes: 'Cetak dua sisi',
                })],
            }),
            'inv-1'
        );
        const table = /<div role="region" aria-label="Item pesanan"[\s\S]*?<\/table>/.exec(html)?.[0] ?? '';

        expect(table).toContain('aria-label="Tahap produksi"');
        expect(table).toContain('data-variant="compact"');
        for (const label of ['Antrean', 'Desain / Prepress', 'Cetak &amp; Finishing', 'Siap Diambil', 'Selesai']) {
            expect(table).toContain(label);
        }
        expect(table).toContain('title="spanduk_toko.pdf"');
        expect(table).toContain('>PDF<');
        expect(table).not.toContain('<p class="text-on-surface-variant text-xs">spanduk_toko.pdf</p>');
        expect(table.indexOf('Spanduk Flexy')).toBeLessThan(table.indexOf('spanduk_toko.pdf'));
        expect(table.indexOf('spanduk_toko.pdf')).toBeLessThan(table.indexOf('>Flexy</p>'));
        expect(table.indexOf('Catatan: Cetak dua sisi')).toBeLessThan(table.indexOf('aria-label="Tahap produksi"'));
    });

    it('fits the detail item table in the modal: xl dialog, no 40rem min-width, wide Prioritas cell, stepper before Pengiriman', () => {
        const html = renderOrdersPage(invoice(), 'inv-1');

        expect(html).toContain('max-w-4xl');
        expect(html).not.toContain('min-w-[40rem]');
        expect(html).toContain('min-w-[10rem]');
        expect(html.indexOf('aria-label="Tahap produksi"')).toBeLessThan(html.indexOf('>Pengiriman</h3>'));
        expect(html.indexOf('>Subtotal</th>')).toBeLessThan(html.indexOf('>Pengiriman</h3>'));
    });

    it('passes invoice cancellation context to the stepper and invents no reason otherwise', () => {
        const cancelledTable = /<div role="region" aria-label="Item pesanan"[\s\S]*?<\/table>/.exec(
            renderOrdersPage(invoice({ status: 3, cancel_reason: 'Pelanggan membatalkan' }), 'inv-1')
        )?.[0] ?? '';

        expect(cancelledTable).toContain('Dibatalkan');
        expect(cancelledTable).toContain('Alasan: Pelanggan membatalkan');

        const activeTable = /<div role="region" aria-label="Item pesanan"[\s\S]*?<\/table>/.exec(
            renderOrdersPage(invoice({ status: 0 }), 'inv-1')
        )?.[0] ?? '';

        expect(activeTable).not.toContain('Alasan:');
    });

    it('shows Gagal in the stepper for a failed order with no cancelled note or reason', () => {
        const table = /<div role="region" aria-label="Item pesanan"[\s\S]*?<\/table>/.exec(
            renderOrdersPage(invoice({ orders: [order({ status: 3 })] }), 'inv-1')
        )?.[0] ?? '';

        expect(table).toContain('aria-label="Tahap produksi"');
        expect(table).toContain('Gagal');
        expect(table).not.toContain('Dibatalkan');
        expect(table).not.toContain('Alasan:');
    });

    it('hides Desainer when the order does not require design', () => {
        const html = renderOrdersPage(
            invoice({ orders: [order({ requires_design: false, designer: { id: 'u-2', name: 'Rani' } })] }),
            'inv-1'
        );
        const table = /<div role="region" aria-label="Item pesanan"[\s\S]*?<\/table>/.exec(html)?.[0] ?? '';

        expect(table).not.toContain('Desainer:');
    });

    it('omits dimension and note lines when the order has none', () => {
        const html = renderOrdersPage(
            invoice({
                orders: [order({ width: null, length: null, area: '0.00', notes: null })],
            }),
            'inv-1'
        );
        const table = /<div role="region" aria-label="Item pesanan"[\s\S]*?<\/table>/.exec(html)?.[0] ?? '';

        expect(table).not.toContain('Lebar');
        expect(table).not.toContain('Luas');
        expect(table).not.toContain('Catatan:');
    });

    it('prints base and attribute rows after dimensions in the detail modal', () => {
        const html = renderOrdersPage(invoice({ orders: [pricedOrder] }), 'inv-1');
        const table = /<div role="region" aria-label="Item pesanan"[\s\S]*?<\/table>/.exec(html)?.[0] ?? '';

        expect(table).toContain('Lebar 2,5 m x Panjang 2 m');
        expect(table).toContain('Harga dasar (produk + bahan)');
        expect(table).toContain('Rp 200.000');
        expect(table).toContain('Laminating Glossy x 2');
        expect(table).toContain('Rp 930.000');
        expect(table.indexOf('Lebar 2,5 m x Panjang 2 m')).toBeLessThan(table.indexOf('Harga dasar (produk + bahan)'));
        expect(table.indexOf('Harga dasar (produk + bahan)')).toBeLessThan(table.indexOf('Laminating Glossy x 2'));
    });

    it('does not repeat priced attribute names in the modal spec line', () => {
        const html = renderOrdersPage(invoice({ orders: [pricedOrder] }), 'inv-1');
        const table = /<div role="region" aria-label="Item pesanan"[\s\S]*?<\/table>/.exec(html)?.[0] ?? '';

        expect(table.match(/Laminating Glossy/g)).toHaveLength(1);
        expect(table).toContain('>Flexy</p>');
        expect(table).not.toContain('Flexy | Laminating Glossy');
    });

    it('keeps the existing spec line and prints no priced rows without attributes', () => {
        for (const value of [null, { base_amount: '200000.00', attributes: [], line_total: '1130000.00' }]) {
            const html = renderOrdersPage(
                invoice({ orders: [{ ...pricedOrder, pricing_breakdown: value }] }),
                'inv-1'
            );
            const table = /<div role="region" aria-label="Item pesanan"[\s\S]*?<\/table>/.exec(html)?.[0] ?? '';

            expect(table).toContain('Flexy | Laminating Glossy');
            expect(table).not.toContain('Harga dasar (produk + bahan)');
        }
    });

    it('right-aligns priced modal rows', () => {
        const html = renderOrdersPage(invoice({ orders: [pricedOrder] }), 'inv-1');

        expect(html).toMatch(/class="text-on-surface-variant flex justify-between gap-2 text-xs tabular-nums"><span>Harga dasar \(produk \+ bahan\)<\/span><span class="text-right whitespace-nowrap">Rp 200\.000<\/span>/);
        expect(html).toMatch(/class="text-on-surface-variant flex justify-between gap-2 text-xs tabular-nums"><span>Laminating Glossy x 2<\/span><span class="text-right whitespace-nowrap">Rp 930\.000<\/span>/);
    });

    it('prints the Jasa desain row after the priced attribute rows', () => {
        const html = renderOrdersPage(
            invoice({
                orders: [{
                    ...pricedOrder,
                    pricing_breakdown: { ...pricedOrder.pricing_breakdown!, design_fee: '25000.00' },
                }],
            }),
            'inv-1'
        );
        const table = /<div role="region" aria-label="Item pesanan"[\s\S]*?<\/table>/.exec(html)?.[0] ?? '';

        expect(table).toContain('<span>Jasa desain</span>');
        expect(table).toContain('Rp 25.000');
        expect(table.indexOf('Laminating Glossy x 2')).toBeLessThan(table.indexOf('Jasa desain'));
    });

    it('omits the Jasa desain row without a positive fee', () => {
        const html = renderOrdersPage(invoice({ orders: [pricedOrder] }), 'inv-1');
        const table = /<div role="region" aria-label="Item pesanan"[\s\S]*?<\/table>/.exec(html)?.[0] ?? '';

        expect(table).not.toContain('Jasa desain');
    });

    it('reconciles a discounted standard order in the detail modal', () => {
        const discountedOrder = order({
            subtotal: '122000.00',
            pricing_breakdown: {
                base_amount: '99000.00',
                product_base_amount: '100000.00',
                base_unit_price: '20000.00',
                charge_multiplier: 5,
                raw_units: 5,
                charge_unit: 'pcs',
                attributes: [{
                    id: 'attr-laminating',
                    name: 'Laminating',
                    quantity: 1,
                    pricing_unit: 'flat',
                    multiplier: 1,
                    billed_units: 1,
                    unit_price: '10000.00',
                    amount: '10000.00',
                }],
                bom_items: [{
                    id: 'bom-1',
                    name: 'Plastik Packing',
                    quantity: 100,
                    unit: 'pcs',
                    unit_price: '100.00',
                    amount: '10000.00',
                }],
                setup_fee: '15000.00',
                discounts: [{ type: 'quantity_tier', label: 'Diskon Grosir', percent: '10.00', amount: '18000.00' }],
                min_charge_applied: true,
                min_charge_adjustment: '5000.00',
                line_total: '122000.00',
            },
        });
        const html = renderOrdersPage(invoice({ orders: [discountedOrder] }), 'inv-1');
        const table = /<div role="region" aria-label="Item pesanan"[\s\S]*?<\/table>/.exec(html)?.[0] ?? '';

        expect(table).toContain('Harga dasar (produk + bahan)');
        expect(table).toContain('Rp 100.000');
        expect(table).toContain('5 pcs × Rp 20.000');
        expect(table).toContain('Plastik Packing');
        expect(table).toContain('Rp 10.000');
        expect(table).toContain('Laminating');
        expect(table).toContain('Biaya setup');
        expect(table).toContain('Rp 15.000');
        expect(table).toContain('- Diskon Grosir (10%)');
        expect(table).toContain('-Rp 18.000');
        expect(table).toContain('Penyesuaian Min. Order');
        expect(table).toContain('Rp 5.000');
        expect(table).not.toContain('Rp 99.000');

        const labels = [
            'Harga dasar (produk + bahan)',
            'Plastik Packing',
            'Laminating',
            'Biaya setup',
            '- Diskon Grosir (10%)',
            'Penyesuaian Min. Order',
        ];
        for (let index = 1; index < labels.length; index += 1) {
            expect(table.indexOf(labels[index - 1]!)).toBeLessThan(table.indexOf(labels[index]!));
        }
    });

    it('shows Harga khusus for a manual-price order in the detail modal', () => {
        const manualOrder = order({
            attribute_names: ['Laminating'],
            pricing_breakdown: {
                base_amount: '100000.00',
                product_base_amount: '100000.00',
                is_manual_price: true,
                attributes: [],
                line_total: '100000.00',
            },
        });
        const html = renderOrdersPage(invoice({ orders: [manualOrder] }), 'inv-1');
        const table = /<div role="region" aria-label="Item pesanan"[\s\S]*?<\/table>/.exec(html)?.[0] ?? '';

        expect(table).toContain('Harga khusus');
        expect(table).toContain('Rp 100.000');
        expect(table).not.toContain('Harga dasar (produk + bahan)');
        expect(table.match(/Laminating/g)).toHaveLength(1);
    });

    it('shows drift amounts and the historical note in the detail modal', () => {
        const driftOrder = order({
            attribute_names: ['Laminating Glossy'],
            pricing_breakdown: {
                base_amount: '0.00',
                historical_drift: true,
                attributes: [{ id: 'attr-laminating', name: 'Laminating Glossy', quantity: 2, amount: '930000.00' }],
                line_total: '930000.00',
            },
        });
        const html = renderOrdersPage(invoice({ orders: [driftOrder] }), 'inv-1');
        const table = /<div role="region" aria-label="Item pesanan"[\s\S]*?<\/table>/.exec(html)?.[0] ?? '';

        expect(table).toContain('Laminating Glossy');
        expect(table).toContain('Rp 930.000');
        expect(table).toContain('Harga sesuai transaksi saat pemesanan');
        expect(table).not.toContain('Harga dasar (produk + bahan)');
        expect(table).not.toContain('× Rp');
    });

    it('shows every totals row with zero DP and Sisa and adds Pelunasan once settled', () => {
        const zero = renderOrdersPage(
            invoice({
                discount: '0.00',
                dp_amount: '0.00',
                accounts_receivable: '0.00',
            }),
            'inv-1'
        );

        for (const label of ['Harga Jual', 'Diskon', 'Total', 'DP', 'Sisa']) {
            expect(zero).toContain(`<span>${label}</span>`);
        }
        expect(zero).not.toContain('>Total</dt>');
        expect(zero).toMatch(/<span>DP<\/span><span[^>]*>Rp 0<\/span>/);
        expect(zero).toMatch(/<span>Sisa<\/span><span[^>]*>Rp 0<\/span>/);

        const settled = renderOrdersPage(
            invoice({
                discount: '0.00',
                grand_total: '100000.00',
                dp_amount: '20000.00',
                accounts_receivable: '0.00',
            }),
            'inv-1'
        );
        expect(settled).toContain('<span>Pelunasan</span>');
        expect(settled).toContain('Rp 80.000');
    });

    it('falls back to Item when the order has no product but keeps its file name', () => {
        const html = renderOrdersPage(
            invoice({
                orders: [order({ product: null, material: null, file_name: 'desain_baru.pdf' })],
            }),
            'inv-1'
        );
        const table = /<div role="region" aria-label="Item pesanan"[\s\S]*?<\/table>/.exec(html)?.[0] ?? '';

        expect(table).toContain('>Item</p>');
        expect(table).toContain('desain_baru.pdf');
        // FileProofCard renders the name in both the title attribute and visible text.
        expect(table.match(/desain_baru\.pdf/g)).toHaveLength(2);
    });
});

describe('OrdersPage delivery details and edit form', () => {
    it('shows delivery fields, editable logistics controls, and Biaya kirim in totals', () => {
        const html = renderOrdersPage(
            invoice({
                delivery_method: 'delivery',
                delivery_fee: '20000.00',
                delivery_address: 'Jl. Mawar 1',
                delivery_courier: 'JNE',
                delivery_tracking_number: 'JNE-123',
                grand_total: '120000.00',
                accounts_receivable: '120000.00',
            }),
            'inv-1'
        );

        expect(html).toContain('Metode pengiriman');
        expect(html).toMatch(/<option value="delivery" selected="">/);
        expect(html).toContain('Jl. Mawar 1');
        expect(html).toContain('value="JNE"');
        expect(html).toContain('JNE-123');
        expect(html).toContain('>Simpan Pengiriman<');
        expect(html).toContain('<span>Biaya kirim</span>');
        expect(html).toContain('Rp 20.000');
        expect(html).toContain('>Rp 100.000<');
    });

    it('omits the Biaya kirim row when the delivery fee is zero', () => {
        const html = renderOrdersPage(invoice({ delivery_fee: '0.00' }), 'inv-1');

        expect(html).not.toContain('<span>Biaya kirim</span>');
    });

    it('hides the delivery edit form for a cancelled invoice', () => {
        const cancelled = renderOrdersPage(invoice({ status: 3 }), 'inv-1');

        expect(cancelled).not.toContain('Metode pengiriman');
        expect(cancelled).not.toContain('>Simpan Pengiriman<');

        const active = renderOrdersPage(invoice({ status: 0 }), 'inv-1');

        expect(active).toContain('Metode pengiriman');
        expect(active).toContain('>Simpan Pengiriman<');
    });

    it('builds trimmed delivery payloads and clears courier fields for pickup', () => {
        expect(buildDeliveryPayload({
            deliveryMethod: 'delivery',
            deliveryAddress: '  Jl. Melati 2  ',
            deliveryCourier: '  SiCepat  ',
            deliveryTrackingNumber: '   ',
        })).toEqual({
            delivery_method: 'delivery',
            delivery_address: 'Jl. Melati 2',
            delivery_courier: 'SiCepat',
            delivery_tracking_number: null,
        });

        expect(buildDeliveryPayload({
            deliveryMethod: 'pickup',
            deliveryAddress: 'Jl. Diabaikan',
            deliveryCourier: 'JNE',
            deliveryTrackingNumber: 'JNE-1',
        })).toEqual({
            delivery_method: 'pickup',
            delivery_address: null,
            delivery_courier: null,
            delivery_tracking_number: null,
        });
    });
});

describe('OrdersPage outsource metadata and actions', () => {
    it('shows Makloon metadata and vendor actions for an outsourced order at vendor', () => {
        const html = renderOrdersPage(
            invoice({
                orders: [order({
                    status: 1,
                    is_outsourced: true,
                    outsource_status: 'at_vendor',
                    outsource_vendor_name: 'CV Offset Jaya',
                    outsource_notes: 'Buku 100 halaman',
                    outsource_cost: '75000.00',
                })],
            }),
            'inv-1'
        );

        expect(html).toContain('Makloon');
        expect(html).toContain('CV Offset Jaya');
        expect(html).toContain('Di Vendor');
        expect(html).toContain('Buku 100 halaman');
        expect(html).toContain('Rp 75.000');
        expect(html).toContain('>Terima dari Vendor<');
        expect(html).toContain('>Batalkan Makloon<');
        expect(html).not.toContain('>Kirim ke Makloon<');
    });

    it('offers Kirim ke Makloon only for pending in-house orders', () => {
        const eligible = renderOrdersPage(invoice({ orders: [order({ status: 0 })] }), 'inv-1');

        expect(eligible).toContain('>Kirim ke Makloon<');
        expect(eligible).not.toContain('>Terima dari Vendor<');
        expect(eligible).not.toContain('>Batalkan Makloon<');

        const started = renderOrdersPage(invoice({ orders: [order({ status: 1 })] }), 'inv-1');
        expect(started).not.toContain('>Kirim ke Makloon<');

        const received = renderOrdersPage(
            invoice({
                orders: [order({
                    status: 2,
                    is_outsourced: true,
                    outsource_status: 'received',
                    outsource_vendor_name: 'CV Offset Jaya',
                })],
            }),
            'inv-1'
        );
        expect(received).toContain('Diterima');
        expect(received).not.toContain('>Kirim ke Makloon<');
        expect(received).not.toContain('>Terima dari Vendor<');
        expect(received).not.toContain('>Batalkan Makloon<');
    });
});

describe('OrdersPage WhatsApp actions', () => {
    const phoneCustomer = { id: 'cust-1', name: 'Toko Sinar', phone: '081234567890' };

    it('shows Pesanan Selesai only for a completed unpicked order with a phone', () => {
        // The eligible row case renders as a link menuitem in the overflow menu;
        // it is asserted interactively in 'OrdersPage detail interactions' below.
        expect(
            renderOrdersPage(
                invoice({
                    customer: phoneCustomer,
                    orders: [order({ status: 1, pickup_status: 0 })],
                })
            )
        ).not.toContain('Pesanan Selesai');

        expect(
            renderOrdersPage(
                invoice({
                    customer: phoneCustomer,
                    orders: [order({ status: 2, pickup_status: 1 })],
                })
            )
        ).not.toContain('Pesanan Selesai');

        expect(
            renderOrdersPage(
                invoice({
                    customer: { id: 'cust-1', name: 'Toko Sinar', phone: null },
                    orders: [order({ status: 2, pickup_status: 0 })],
                })
            )
        ).not.toContain('Pesanan Selesai');
    });

    it('shows Pengingat Pembayaran with detail branch payment info and hides it when ineligible', () => {
        const paymentInfo = 'Transfer BCA 123 a.n. Alja Digital';
        const reminder = invoice({
            status: 1,
            accounts_receivable: '75000.00',
            customer: phoneCustomer,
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
            orders: [order({ status: 1 })],
        });
        const html = renderOrdersPage(reminder, 'inv-1');
        const expected = buildWhatsAppUrl(
            '081234567890',
            waPaymentReminderMessage({
                invoiceNumber: 'INV-001',
                customerName: 'Toko Sinar',
                accountsReceivable: '75000.00',
                paymentInfo,
            })
        );

        expect(expected).not.toBeNull();
        expect(html).toContain('Pengingat Pembayaran');
        expect(html).toContain(expected!);

        expect(
            renderOrdersPage(
                invoice({
                    customer: phoneCustomer,
                    accounts_receivable: '0.00',
                }),
                'inv-1'
            )
        ).not.toContain('Pengingat Pembayaran');

        expect(
            renderOrdersPage(
                invoice({
                    customer: phoneCustomer,
                    status: 3,
                    accounts_receivable: '50000.00',
                }),
                'inv-1'
            )
        ).not.toContain('Pengingat Pembayaran');

        expect(
            renderOrdersPage(
                invoice({
                    customer: { id: 'cust-2', name: 'Tanpa HP', phone: null },
                    accounts_receivable: '50000.00',
                }),
                'inv-1'
            )
        ).not.toContain('Pengingat Pembayaran');
    });
});

function elementsOf(root: MiniElement): MiniElement[] {
    return [
        root,
        ...root.childNodes
            .filter((child): child is MiniElement => child instanceof MiniElement)
            .flatMap(elementsOf),
    ];
}

function findButton(root: MiniElement, label: string, pick: 'first' | 'last' = 'first'): MiniElement {
    const matches = elementsOf(root).filter(
        (element) => element.localName === 'button' && element.textContent.trim() === label
    );
    const button = pick === 'last' ? matches.at(-1) : matches[0];

    expect(button, `button ${label}`).toBeDefined();

    return button!;
}

function findField(root: MiniElement, labelText: string): MiniElement {
    const label = elementsOf(root).find(
        (element) => element.localName === 'label' && element.textContent.trim().startsWith(labelText)
    );
    const id = label?.getAttribute('for');
    const field = id
        ? elementsOf(root).find(
              (element) =>
                  ['input', 'textarea', 'select'].includes(element.localName)
                  && element.getAttribute('id') === id
          )
        : undefined;

    expect(field, `field ${labelText}`).toBeDefined();

    return field!;
}

function setFieldValue(root: MiniElement, labelText: string, value: string): void {
    const field = findField(root, labelText);

    field.value = value;
    fireEvent(field, 'input', { data: value });
    fireEvent(field, 'change', { data: value });
}

describe('OrdersPage detail interactions', () => {
    let dom: MiniDom;
    let container: MiniElement;
    let root: Root;
    let createRootFn: typeof import('react-dom/client').createRoot;
    let queryClient: QueryClient;
    let currentInvoice: Invoice;

    beforeAll(async () => {
        dom = installMiniDom();
        const reactDomClient = await import('react-dom/client');
        createRootFn = reactDomClient.createRoot;
    });

    beforeEach(() => {
        navigateSpy.mockClear();
        const pageLinks = { first: null, last: null, prev: null, next: null };
        const pageMeta = { current_page: 1, last_page: 1, per_page: 20, total: 1 };

        currentInvoice = invoice();
        queryClient = new QueryClient({
            defaultOptions: { queries: { retry: false, staleTime: Infinity } },
        });
        container = dom.createContainer();
        root = createRootFn(container as unknown as Element);

        vi.spyOn(api, 'invoices').mockImplementation(async () => ({
            data: [currentInvoice],
            links: pageLinks,
            meta: pageMeta,
        }));
        vi.spyOn(api, 'invoice').mockImplementation(async () => ({ invoice: currentInvoice }));
        vi.spyOn(api, 'suppliers').mockResolvedValue({
            data: [],
            links: pageLinks,
            meta: pageMeta,
        });
        vi.spyOn(api, 'assignOutsource').mockResolvedValue({ order: order() });
        vi.spyOn(api, 'receiveOutsource').mockResolvedValue({ order: order() });
        vi.spyOn(api, 'cancelOutsource').mockResolvedValue({ order: order() });
        vi.spyOn(api, 'updateInvoiceDelivery').mockImplementation(async () => ({
            invoice: currentInvoice,
        }));
    });

    afterEach(async () => {
        await act(async () => {
            root.unmount();
        });
        container.remove();
        vi.restoreAllMocks();
    });

    async function mount(current: Invoice): Promise<void> {
        currentInvoice = current;
        const pageLinks = { first: null, last: null, prev: null, next: null };
        const pageMeta = { current_page: 1, last_page: 1, per_page: 20, total: 1 };

        queryClient.setQueryData(listKey, {
            data: [current],
            links: pageLinks,
            meta: pageMeta,
        });
        queryClient.setQueryData(['invoice', 'detail', current.id], { invoice: current });

        const authUser: AuthUser = {
            id: 'u-1',
            name: 'Owner',
            username: 'owner',
            email: null,
            role: 'owner',
            phone: null,
            address: null,
            branch: null,
            must_change_password: false,
            last_login_at: null,
        };

        await act(async () => {
            root.render(
                <QueryClientProvider client={queryClient}>
                    <AuthContext.Provider
                        value={{
                            user: authUser,
                            loading: false,
                            login: async () => authUser,
                            logout: async () => undefined,
                            refresh: async () => undefined,
                        }}
                    >
                        <MemoryRouter>
                            <OrdersPage initialDetailInvoiceId={current.id} />
                        </MemoryRouter>
                    </AuthContext.Provider>
                </QueryClientProvider>
            );
        });
    }

    function findOverflowTrigger(): MiniElement {
        const trigger = elementsOf(container).find(
            (element) => element.getAttribute('aria-haspopup') === 'menu'
        );
        expect(trigger, 'overflow trigger').toBeDefined();

        return trigger!;
    }

    function findMenuItem(label: string): MiniElement {
        const items = elementsOf(dom.document.body as unknown as MiniElement).filter(
            (element) => element.getAttribute('role') === 'menuitem'
        );
        const item = items.find((element) => element.textContent.trim() === label);
        expect(item, `menuitem ${label}`).toBeDefined();

        return item!;
    }

    function menuItemLabels(): string[] {
        return elementsOf(dom.document.body as unknown as MiniElement)
            .filter((element) => element.getAttribute('role') === 'menuitem')
            .map((element) => element.textContent.trim());
    }

    async function openOverflowMenu(): Promise<void> {
        await act(async () => {
            clickElement(findOverflowTrigger());
        });
    }

    it('offers Atur Diskon and Batalkan only in the overflow menu for an unpaid invoice', async () => {
        await mount(invoice());

        // Visible row icons: Detail / Nota / Tindak Lanjut.
        const visibleRowLabels = elementsOf(container)
            .filter(
                (element) =>
                    element.localName === 'button'
                    && ['Detail', 'Nota', 'Tindak Lanjut'].includes(
                        element.getAttribute('aria-label') ?? ''
                    )
            )
            .map((element) => element.getAttribute('aria-label'))
            .slice(0, 3);
        expect(visibleRowLabels).toEqual(['Detail', 'Nota', 'Tindak Lanjut']);
        expect(
            elementsOf(container).some(
                (element) => element.getAttribute('aria-label') === 'Atur Minimal DP'
            )
        ).toBe(false);
        expect(
            elementsOf(container).filter(
                (element) => element.localName === 'button' && element.textContent.trim() === 'Batalkan'
            )
        ).toHaveLength(0);

        await openOverflowMenu();

        expect(menuItemLabels()).toContain('Atur Minimal DP');
        expect(menuItemLabels()).toContain('Atur Diskon');
        const batalkan = findMenuItem('Batalkan');
        expect(batalkan.className).toContain('text-error');

        await act(async () => {
            clickElement(batalkan);
        });
        expect(container.textContent).toContain('Batalkan INV-001');
    });

    it('navigates to the receipt when the visible Nota action is clicked', async () => {
        await mount(invoice());

        const nota = elementsOf(container).find(
            (element) => element.localName === 'button' && element.getAttribute('aria-label') === 'Nota'
        );
        expect(nota, 'visible Nota action').toBeDefined();

        await act(async () => {
            clickElement(nota!);
        });

        expect(navigateSpy).toHaveBeenCalledWith('/orders/inv-1/receipt');
    });

    it('hides Atur Diskon from the overflow menu for a paid invoice', async () => {
        await mount(invoice({ status: 2, dp_amount: '0.00', accounts_receivable: '0.00' }));

        await openOverflowMenu();

        expect(menuItemLabels()).not.toContain('Atur Diskon');
        expect(menuItemLabels()).toContain('Batalkan');
    });

    it('offers Pesanan Selesai as an external link menuitem for a ready order with a phone', async () => {
        await mount(
            invoice({
                customer: { id: 'cust-1', name: 'Toko Sinar', phone: '081234567890' },
                branch: { id: 'branch-1', name: 'Cabang Alja' },
                orders: [order({ status: 2, pickup_status: 0 })],
            })
        );

        await openOverflowMenu();

        const item = findMenuItem('Pesanan Selesai');
        const expected = buildWhatsAppUrl(
            '081234567890',
            waOrderReadyMessage({
                invoiceNumber: 'INV-001',
                customerName: 'Toko Sinar',
                branchName: 'Cabang Alja',
            })
        );

        expect(item.localName).toBe('a');
        expect(item.getAttribute('href')).toBe(expected);
        expect(item.getAttribute('target')).toBe('_blank');
    });

    it('opens the assign dialog and calls assignOutsource from the detail order action', async () => {
        await mount(invoice({ orders: [order({ id: 'order-1', status: 0 })] }));

        await act(async () => {
            clickElement(findButton(container, 'Kirim ke Makloon'));
        });
        await act(async () => {
            setFieldValue(container, 'Nama vendor', 'CV Offset Jaya');
        });
        await act(async () => {
            setFieldValue(container, 'Biaya makloon', '150000');
        });
        await act(async () => {
            clickElement(findButton(container, 'Kirim ke Makloon', 'last'));
        });
        await act(async () => {
            await new Promise((resolve) => setTimeout(resolve, 0));
        });

        expect(api.assignOutsource).toHaveBeenCalledWith('order-1', {
            outsource_cost: 150000,
            vendor_name: 'CV Offset Jaya',
        });
    });

    it('opens the receive dialog and calls receiveOutsource', async () => {
        await mount(
            invoice({
                orders: [order({
                    id: 'order-1',
                    status: 1,
                    is_outsourced: true,
                    outsource_status: 'at_vendor',
                    outsource_vendor_name: 'CV Offset Jaya',
                })],
            })
        );

        await act(async () => {
            clickElement(findButton(container, 'Terima dari Vendor'));
        });
        await act(async () => {
            clickElement(findButton(container, 'Terima dari Vendor', 'last'));
        });
        await act(async () => {
            await new Promise((resolve) => setTimeout(resolve, 0));
        });

        expect(api.receiveOutsource).toHaveBeenCalledWith('order-1', {});
    });

    it('confirms and calls cancelOutsource from the detail order action', async () => {
        await mount(
            invoice({
                orders: [order({
                    id: 'order-1',
                    status: 1,
                    is_outsourced: true,
                    outsource_status: 'at_vendor',
                    outsource_vendor_name: 'CV Offset Jaya',
                })],
            })
        );

        await act(async () => {
            clickElement(findButton(container, 'Batalkan Makloon'));
        });
        await act(async () => {
            clickElement(findButton(container, 'Batalkan Makloon', 'last'));
        });
        await act(async () => {
            await new Promise((resolve) => setTimeout(resolve, 0));
        });

        expect(api.cancelOutsource).toHaveBeenCalledWith('order-1');
    });

    it('disables Alamat pengiriman, Kurir, and Nomor resi when the delivery method is pickup', async () => {
        await mount(invoice({ delivery_method: 'pickup' }));

        expect(findField(container, 'Alamat pengiriman').disabled).toBe(true);
        expect(findField(container, 'Kurir').disabled).toBe(true);
        expect(findField(container, 'Nomor resi').disabled).toBe(true);
    });

    it('enables Alamat pengiriman, Kurir, and Nomor resi for delivery and disables them when switching to pickup', async () => {
        await mount(invoice({ delivery_method: 'delivery' }));

        expect(findField(container, 'Alamat pengiriman').disabled).toBe(false);
        expect(findField(container, 'Kurir').disabled).toBe(false);
        expect(findField(container, 'Nomor resi').disabled).toBe(false);

        await act(async () => {
            setFieldValue(container, 'Metode pengiriman', 'pickup');
        });

        expect(findField(container, 'Alamat pengiriman').disabled).toBe(true);
        expect(findField(container, 'Kurir').disabled).toBe(true);
        expect(findField(container, 'Nomor resi').disabled).toBe(true);
    });

    it('submits the delivery edit form payload through updateInvoiceDelivery', async () => {
        await mount(
            invoice({
                delivery_method: 'delivery',
                delivery_address: 'Jl. Mawar 1',
                delivery_courier: 'JNE',
                delivery_tracking_number: 'JNE-123',
            })
        );

        await act(async () => {
            setFieldValue(container, 'Alamat pengiriman', 'Jl. Melati 2');
        });
        await act(async () => {
            setFieldValue(container, 'Kurir', 'SiCepat');
        });
        await act(async () => {
            setFieldValue(container, 'Nomor resi', 'SC-9');
        });
        await act(async () => {
            clickElement(findButton(container, 'Simpan Pengiriman'));
        });
        await act(async () => {
            await new Promise((resolve) => setTimeout(resolve, 0));
        });

        expect(api.updateInvoiceDelivery).toHaveBeenCalledWith('inv-1', {
            delivery_method: 'delivery',
            delivery_address: 'Jl. Melati 2',
            delivery_courier: 'SiCepat',
            delivery_tracking_number: 'SC-9',
        });
    });
});
