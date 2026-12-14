import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { renderToStaticMarkup } from 'react-dom/server';
import { MemoryRouter } from 'react-router';
import { describe, expect, it } from 'vitest';

import type { Invoice, Order } from '../../api/types';
import { AuthProvider } from '../../auth/AuthProvider';
import { buildFollowUpPayload, FollowUpDialog } from './FollowUpDialog';
import { cancelEligibility, OrdersPage } from './OrdersPage';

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
        expect(html).toContain('>Batalkan<');
    });

    it('hides the cancel action and explains why when an order already entered production', () => {
        const blocked = invoice({ orders: [order({ status: 1 })] });
        const html = renderOrdersPage(blocked);

        expect(cancelEligibility(blocked)).toEqual({
            allowed: false,
            reason: 'Semua pesanan harus masih menunggu produksi.',
        });
        expect(html).not.toContain('>Batalkan<');
        expect(html).toContain('>Terkunci<');
        expect(html).toContain('title="Semua pesanan harus masih menunggu produksi."');
    });

    it('hides the cancel action for a paid invoice with a blocking explanation', () => {
        const paid = invoice({ status: 1 });
        const html = renderOrdersPage(paid);

        expect(cancelEligibility(paid)).toEqual({
            allowed: false,
            reason: 'Hanya invoice yang belum dibayar dapat dibatalkan.',
        });
        expect(html).not.toContain('>Batalkan<');
        expect(html).toContain('>Terkunci<');
        expect(html).toContain('title="Hanya invoice yang belum dibayar dapat dibatalkan."');
    });

    it('hides cancellation when a down payment already exists', () => {
        const downPaid = invoice({ dp_amount: '50000.00' });
        const html = renderOrdersPage(downPaid);

        expect(cancelEligibility(downPaid)).toEqual({
            allowed: false,
            reason: 'Hanya invoice yang belum dibayar dapat dibatalkan.',
        });
        expect(html).not.toContain('>Batalkan<');
        expect(html).toContain('title="Hanya invoice yang belum dibayar dapat dibatalkan."');
    });
});

describe('OrdersPage DP override action', () => {
    it('offers Atur Minimal DP only for an unpaid invoice with no payment', () => {
        expect(renderOrdersPage(invoice())).toContain('>Atur Minimal DP<');
        expect(renderOrdersPage(invoice({ status: 1 }))).not.toContain('>Atur Minimal DP<');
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
        ).not.toContain('>Atur Minimal DP<');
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
        expect(renderOrdersPage(invoice())).toContain('>Atur Diskon<');
        expect(renderOrdersPage(invoice({ status: 1 }))).toContain('>Atur Diskon<');
        expect(renderOrdersPage(invoice({ status: 2 }))).not.toContain('>Atur Diskon<');
        expect(renderOrdersPage(invoice({ status: 3 }))).not.toContain('>Atur Diskon<');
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

        expect(html).toContain('>Diinput oleh</th>');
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
        expect(html).toContain('>Diinput oleh</th>');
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

        expect(html).toMatch(/class="text-light-muted-strong flex justify-between gap-2 text-xs tabular-nums dark:text-gray-400"><span>Harga dasar \(produk \+ bahan\)<\/span><span class="text-right whitespace-nowrap">Rp 200\.000<\/span>/);
        expect(html).toMatch(/class="text-light-muted-strong flex justify-between gap-2 text-xs tabular-nums dark:text-gray-400"><span>Laminating Glossy x 2<\/span><span class="text-right whitespace-nowrap">Rp 930\.000<\/span>/);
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
        expect(table.match(/desain_baru\.pdf/g)).toHaveLength(1);
    });
});
