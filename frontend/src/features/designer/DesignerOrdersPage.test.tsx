import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act } from 'react';
import type { Root } from 'react-dom/client';
import { renderToStaticMarkup } from 'react-dom/server';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';

import { clickElement, installMiniDom, MiniElement, type MiniDom } from '../../test/miniDom';

import type { Attribute, Invoice, Order, Payment } from '../../api/types';
import { AuthProvider } from '../../auth/AuthProvider';
import type { AuthUser } from '../../auth/types';
import { formatDateTime } from '../../lib/dates';
import { DesignerOrdersPage } from './DesignerOrdersPage';

const auth: { current: AuthUser | null } = { current: null };

vi.mock('../../auth/useAuth', () => ({
    useAuth: () => ({ user: auth.current, loading: false, login: vi.fn(), logout: vi.fn(), refresh: vi.fn() }),
}));

const navigateSpy = vi.hoisted(() => vi.fn());

vi.mock('react-router', async (importOriginal) => {
    const actual = await importOriginal<typeof import('react-router')>();

    return {
        ...actual,
        useNavigate: () => navigateSpy,
    };
});

const invoice: Invoice = {
    id: 'inv-1',
    invoice_number: 'INV-001',
    branch: null,
    customer: null,
    designer: null,
    created_date: '2026-11-27',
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
    orders: [{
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
        unit_price: '100000.00',
        subtotal: '100000.00',
        ordered_at: '2026-11-27',
        designer_id: null,
        status: 0,
        pickup_status: 0,
        requires_design: false,
        design_mode: 'design_service',
        design_status: 2,
        design_approved_at: null,
        priority: 1,
        is_manual_price: false,
    }],
};

const laminatingAttribute: Attribute = {
    id: 'attr-laminating',
    name: 'Laminating Glossy',
    type: 'finishing',
    type_name: 'Finishing',
    price: '930.00',
    is_active: true,
    branch_id: null,
    branch: null,
    pricing_unit: 'per_m2',
    material_id: null,
};

const pricedOrder: Order = {
    ...(invoice.orders ?? [])[0],
    width: '2.5',
    length: '2',
    area: '5.00',
    selected_attributes: [laminatingAttribute.id],
    attribute_quantities: { [laminatingAttribute.id]: 2 },
    pricing_breakdown: {
        base_amount: '200000.00',
        attributes: [{
            id: laminatingAttribute.id,
            name: 'Laminating Glossy',
            quantity: 2,
            amount: '930000.00',
        }],
        line_total: '1130000.00',
    },
};

const singlePayment: Payment = {
    id: 'pay-1',
    amount: '100000.00',
    cash_received: null,
    change_amount: null,
    payment_method: 'Transfer',
    type: 'down_payment',
    cashier_name: 'Siti',
    created_at: '2026-11-27T10:00:00',
};

const earlierPayment: Payment = {
    ...singlePayment,
    id: 'pay-old',
    amount: '20000.00',
    created_at: '2026-11-27T09:00:00',
};

const laterPayment: Payment = {
    ...singlePayment,
    id: 'pay-new',
    amount: '80000.00',
    payment_method: 'QRIS',
    type: 'settlement',
    cashier_name: 'Andi',
    created_at: '2026-11-27T11:00:00',
};

function itemTable(html: string): string {
    const match = /<div role="region" aria-label="Item pesanan"[\s\S]*?<\/table>/.exec(html);

    if (!match) {
        throw new Error('Item table was not rendered.');
    }

    return match[0];
}

function renderOrdersPage(currentInvoice: Invoice = invoice, attributes: Attribute[] = []): string {
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    queryClient.setQueryData(['invoice', 'detail', null], { invoice: currentInvoice });
    queryClient.setQueryData(['quote-options', 'edit'], { attributes });
    queryClient.setQueryData(['designer', 'invoices', '', '', 'priority', 'desc', 1], {
        data: [currentInvoice],
        links: { first: null, last: null, prev: null, next: null },
        meta: { current_page: 1, last_page: 1, per_page: 20, total: 1 },
    });

    return renderToStaticMarkup(
        <QueryClientProvider client={queryClient}>
            <AuthProvider>
                <MemoryRouter initialEntries={['/designer/orders']}>
                    <DesignerOrdersPage />
                </MemoryRouter>
            </AuthProvider>
        </QueryClientProvider>
    );
}

function designerUser(id = 'u-1'): AuthUser {
    return {
        id,
        name: 'Dewi',
        username: 'dewi',
        email: null,
        role: 'designer',
        phone: null,
        address: null,
        branch: null,
        must_change_password: false,
    };
}

function ownInvoice(overrides: Partial<Invoice> = {}, order: Partial<Order> = {}): Invoice {
    return {
        ...invoice,
        designer: { id: 'u-1', name: 'Dewi' },
        orders: [{ ...(invoice.orders ?? [])[0], ...order }],
        ...overrides,
    };
}

describe('DesignerOrdersPage', () => {
    it('renders a sortable invoice header using the wrapper query key', () => {
        const html = renderOrdersPage();

        expect(html).toMatch(/<th[^>]*aria-sort="none"[^>]*>/);
        expect(html).toMatch(/<button[^>]*aria-label="Urutkan Invoice"[^>]*>/);
        expect(html).toContain('<h2 class="font-semibold">Pesanan</h2>');
    });

    it('keeps the Pesanan Baru button label and adds the F2 kbd badge', () => {
        const html = renderOrdersPage();

        expect(html).toContain('>Pesanan Baru</button>');
        expect(html).toContain('aria-keyshortcuts="F2"');
        expect(html).not.toContain('aria-label="Pintasan F2"');
        expect(html).toContain('<span class="sr-only">Pintasan F2</span>');
        expect(html).toContain('aria-hidden="true">F2</span>');
    });

    it('fits Total at desktop widths: no separate Ubah Item column (edit lives in the Invoice cell)', () => {
        const html = renderOrdersPage();

        expect(html).not.toContain('>Ubah Item</th>');
        expect(html).toContain('aria-label="Urutkan Total"');
        expect(html).toContain('aria-label="Urutkan Pengambilan"');
        expect(html).toMatch(/Terkunci|Edit/);
    });

    it('sorts the list by priority descending by default', () => {
        const html = renderOrdersPage();

        expect(html).toMatch(/<th[^>]*aria-sort="descending"[^>]*><button[^>]*aria-label="Urutkan Prioritas"/);
    });

    it('lets a long item name wrap so the detail table fits a 390px viewport', () => {
        const html = renderOrdersPage();

        expect(html).toContain('spanduk_toko.pdf');
        expect(html).toContain('[overflow-wrap:anywhere]');
    });

    it('does not force a wide item table at 390px', () => {
        const html = renderOrdersPage();

        expect(html).toContain('aria-label="Item pesanan"');
        expect(html).not.toContain('min-w-[36rem]!');
    });

    it('renders a compact lock badge with the reason in the title for a paid invoice', () => {
        const html = renderOrdersPage({ ...invoice, status: 2 });

        expect(html).toContain('>Terkunci<');
        expect(html).toContain('title="lunas"');
        expect(html).toContain('aria-label="Terkunci: lunas"');
        expect(html).not.toContain('>Edit<');
        expect(html).not.toContain('Terkunci —');
    });

    it('shows a compact lock badge with the dibatalkan reason for a cancelled invoice', () => {
        const html = renderOrdersPage({
            ...invoice,
            status: 3,
            orders: [{ ...(invoice.orders ?? [])[0], status: 4 }],
        });

        expect(html).toContain('>Terkunci<');
        expect(html).toContain('title="dibatalkan"');
        expect(html).toContain('aria-label="Terkunci: dibatalkan"');
        expect(html).not.toContain('>Edit<');
    });

    it('keeps the edit link when a single line already started production', () => {
        const html = renderOrdersPage({
            ...invoice,
            orders: [{ ...(invoice.orders ?? [])[0], status: 1 }],
        });

        expect(html).toContain('>Edit<');
        expect(html).not.toContain('>Terkunci<');
    });

    it('keeps the edit link when a single line is design-approved', () => {
        const html = renderOrdersPage({
            ...invoice,
            orders: [{
                ...(invoice.orders ?? [])[0],
                requires_design: true,
                design_mode: 'design_service',
                design_status: 2,
                design_approved_at: '2026-11-28T10:00:00',
            }],
        });

        expect(html).toContain('>Edit<');
        expect(html).not.toContain('>Terkunci<');
    });

    it('shows the invoice design summary and the maximum priority across its orders', () => {
        const designInvoice: Invoice = {
            ...invoice,
            orders: [
                { ...(invoice.orders ?? [])[0], id: 'order-1', requires_design: true, design_status: 0, priority: 2 },
                { ...(invoice.orders ?? [])[0], id: 'order-2', requires_design: true, design_status: 2, priority: 3 },
            ],
        };

        const html = renderOrdersPage(designInvoice);

        expect(html).toContain('>Desain<');
        expect(html).toContain('>Prioritas<');
        expect(html).toContain('>Menunggu Desain<');
        expect(html).toContain('>Urgent<');
        expect(html).toContain('title="Prioritas 3"');
    });

    it('renders the detail modal in nota section order with three item columns', () => {
        const html = renderOrdersPage({
            ...invoice,
            customer: { id: 'c-1', name: 'Budi', phone: '08123456789' },
            designer: { id: 'u-1', name: 'Dewi' },
            deadline: '2026-12-01',
            source: 1,
            payments: [singlePayment],
        });

        const meta = html.indexOf('>Tanggal</dt>');
        const items = html.indexOf('>Item</th>');
        const totals = html.indexOf('<span>Harga Jual</span>');
        const payments = html.indexOf('Pembayaran:');
        const footer = html.indexOf('>Cetak Tiket</a>');

        expect(meta).toBeGreaterThanOrEqual(0);
        expect(items).toBeGreaterThan(meta);
        expect(totals).toBeGreaterThan(items);
        expect(payments).toBeGreaterThan(totals);
        expect(footer).toBeGreaterThan(payments);

        expect(html).toContain('href="/orders/inv-1/ticket"');
        expect(html).toContain('aria-label="Tiket"');

        expect(html).toContain('>Pelanggan</dt>');
        expect(html).toContain('Budi');
        expect(html).toContain('(08123456789)');
        expect(html).toContain('>Diinput oleh</dt>');
        expect(html).toContain('Dewi');
        expect(html).toContain('>Tenggat</dt>');
        expect(html).toContain('>Sumber</dt>');
        expect(html).toContain('Online');
        expect(html).not.toContain('>Status</dt>');

        const table = itemTable(html);
        expect(table.match(/<th\b/g) ?? []).toHaveLength(3);
        expect(table).toContain('>Item</th>');
        expect(table).toContain('>Jml</th>');
        expect(table).toContain('>Subtotal</th>');
        expect(table).not.toContain('>Status</th>');
        expect(table).not.toContain('>Harga satuan</th>');
        expect(table).toContain('spanduk_toko.pdf');
        expect(table).toContain('>Antrean<');
        expect(table).toContain('1 x Rp 100.000');
    });

    it('shows the priority fee row between Harga Jual and Diskon', () => {
        const html = renderOrdersPage({
            ...invoice,
            priority: 3,
            priority_fee_type: 'flat',
            priority_fee_value: '25000.00',
            priority_fee: '25000.00',
            grand_total: '125000.00',
            accounts_receivable: '125000.00',
        });

        expect(html).toContain('<span>Biaya prioritas (Urgent)</span>');
        expect(html).toContain('Rp 25.000');
        expect(html.indexOf('<span>Harga Jual</span>')).toBeLessThan(html.indexOf('Biaya prioritas'));
        expect(html.indexOf('Biaya prioritas')).toBeLessThan(html.indexOf('<span>Diskon</span>'));
    });

    it('omits the priority fee row when the fee is zero', () => {
        expect(renderOrdersPage()).not.toContain('Biaya prioritas');
    });

    it('shows totals in Harga Jual, Diskon, Total, DP, Sisa order with no Tunai or Kembali', () => {
        const html = renderOrdersPage({
            ...invoice,
            discount: '10000.00',
            grand_total: '90000.00',
            dp_amount: '20000.00',
            accounts_receivable: '70000.00',
            payments: [{
                ...singlePayment,
                payment_method: 'Cash',
                cash_received: '100000.00',
                change_amount: '10000.00',
            }],
        });

        const positions = ['Harga Jual', 'Diskon', 'Total', 'DP', 'Sisa']
            .map((label) => html.indexOf(`<span>${label}</span>`));

        positions.forEach((position) => expect(position).toBeGreaterThanOrEqual(0));
        for (let index = 1; index < positions.length; index += 1) {
            expect(positions[index]).toBeGreaterThan(positions[index - 1]);
        }

        expect(html).toContain('Rp 100.000');
        expect(html).toContain('Rp 10.000');
        expect(html).toContain('Rp 90.000');
        expect(html).toContain('Rp 20.000');
        expect(html).toContain('Rp 70.000');
        expect(html).not.toContain('<span>Tunai</span>');
        expect(html).not.toContain('<span>Kembali</span>');
    });

    it('shows one latest-payment summary line and no history for a single payment', () => {
        const html = renderOrdersPage({ ...invoice, payments: [singlePayment] });

        expect(html).toMatch(/<p[^>]*>Pembayaran:[^<]*Transfer[^<]*DP[^<]*Rp 100\.000[^<]*Siti[^<]*<\/p>/);
        expect(html).toContain(formatDateTime(singlePayment.created_at));
        expect(html.match(/Pembayaran:/g) ?? []).toHaveLength(1);
        expect(html).not.toContain('<details');
        expect(html).not.toContain('<summary');
    });

    it('shows a native details history only when there is more than one payment', () => {
        const html = renderOrdersPage({ ...invoice, payments: [earlierPayment, laterPayment] });

        expect(html.match(/<details\b/g) ?? []).toHaveLength(1);
        expect(html).toMatch(/<summary[^>]*>Riwayat pembayaran \(2\)<\/summary>/);
        expect(html).toMatch(/<p[^>]*>Pembayaran:[^<]*QRIS[^<]*Pelunasan[^<]*Rp 80\.000[^<]*Andi[^<]*<\/p>/);

        const history = /<details[\s\S]*?<\/details>/.exec(html)?.[0] ?? '';
        expect(history).toContain('Rp 20.000');
        expect(history).toContain('Siti');
        expect(history).not.toContain('Rp 80.000');

        const single = renderOrdersPage({ ...invoice, payments: [singlePayment] });
        expect(single).not.toContain('<details');
    });

    it('keeps Cetak Tiket and Tutup and renders no cost or profit', () => {
        const html = renderOrdersPage({
            ...invoice,
            total_cost: '12345.67',
            total_profit: '76543.21',
            orders: [{ ...(invoice.orders ?? [])[0], cost: '1111.11', profit: '2222.22' }],
        });

        expect(html).toContain('>Cetak Tiket</a>');
        expect(html).toContain('href="/orders/inv-1/ticket"');
        expect(html).toContain('>Tutup</button>');
        expect(html).not.toContain('Rp 12.345,67');
        expect(html).not.toContain('Rp 76.543,21');
        expect(html).not.toContain('Rp 1.111,11');
        expect(html).not.toContain('Rp 2.222,22');
        expect(html).not.toContain('>Biaya<');
        expect(html).not.toContain('>Profit<');
    });

    it('omits the Diinput oleh detail row when there is no submitter', () => {
        const html = renderOrdersPage();

        expect(html).not.toContain('>Diinput oleh</dt>');
    });

    it('shows the submitter as Diinput oleh and the claimant as Desainer inside the item row', () => {
        const attribute: Attribute = {
            id: 'attr-1',
            name: 'Hijau',
            type: 'color',
            type_name: 'Warna',
            price: '0.00',
            is_active: true,
            branch_id: null,
            branch: null,
            pricing_unit: 'per_pcs',
            material_id: null,
        };
        const claimed: Invoice = {
            ...invoice,
            designer: { id: 'u-1', name: 'Dewi' },
            orders: [{
                ...(invoice.orders ?? [])[0],
                product: 'Spanduk Flexy',
                material: 'Flexy',
                file_name: 'spanduk_toko.pdf',
                selected_attributes: [attribute.id],
                designer: { id: 'u-2', name: 'Rani' },
                requires_design: true,
                notes: 'Cetak dua sisi',
            }],
        };

        const html = renderOrdersPage(claimed, [attribute]);
        const table = itemTable(html);

        expect(html).toContain('>Diinput oleh</dt>');
        expect(html).not.toContain('>Desainer</dt>');
        expect(table).toContain('>Spanduk Flexy<');
        expect(table).toContain('Flexy | Hijau');
        expect(table).toContain('spanduk_toko.pdf');
        expect(table).toContain('Lebar 2 m x Panjang 1 m');
        expect(table).toContain('Catatan: Cetak dua sisi');
        expect(table).toContain('Desainer: Rani');
        expect(table).not.toContain('Dewi');
        expect(table.indexOf('Spanduk Flexy')).toBeLessThan(table.indexOf('spanduk_toko.pdf'));
        expect(table.indexOf('spanduk_toko.pdf')).toBeLessThan(table.indexOf('Flexy | Hijau'));
        expect(table.lastIndexOf('Catatan: Cetak dua sisi')).toBeGreaterThan(table.indexOf('Desainer: Rani'));
    });

    it('shows the compact pipeline stepper and file proof card in the detail modal', () => {
        const html = renderOrdersPage({
            ...invoice,
            orders: [{
                ...(invoice.orders ?? [])[0],
                notes: 'Cetak dua sisi',
            }],
        });
        const table = itemTable(html);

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

    it('passes invoice cancellation context to the stepper and invents no reason otherwise', () => {
        const cancelledTable = itemTable(renderOrdersPage({ ...invoice, status: 3, cancel_reason: 'Pelanggan membatalkan' }));

        expect(cancelledTable).toContain('Dibatalkan');
        expect(cancelledTable).toContain('Alasan: Pelanggan membatalkan');

        const activeTable = itemTable(renderOrdersPage());

        expect(activeTable).not.toContain('Alasan:');
    });

    it('shows Gagal in the stepper for a failed order with no cancelled note or reason', () => {
        const table = itemTable(renderOrdersPage({
            ...invoice,
            orders: [{ ...(invoice.orders ?? [])[0], status: 3 }],
        }));

        expect(table).toContain('aria-label="Tahap produksi"');
        expect(table).toContain('Gagal');
        expect(table).not.toContain('Dibatalkan');
        expect(table).not.toContain('Alasan:');
    });

    it('prints attribute counts above one in the item spec line', () => {
        const attributes: Attribute[] = [
            {
                id: 'attr-1',
                name: 'Hijau',
                type: 'color',
                type_name: 'Warna',
                price: '0.00',
                is_active: true,
                branch_id: null,
                branch: null,
                pricing_unit: 'per_pcs',
                material_id: null,
            },
            {
                id: 'attr-2',
                name: 'Mata Ayam',
                type: 'finishing',
                type_name: 'Finishing',
                price: '0.00',
                is_active: true,
                branch_id: null,
                branch: null,
                pricing_unit: 'per_pcs',
                material_id: null,
            },
        ];
        const counted: Invoice = {
            ...invoice,
            orders: [{
                ...(invoice.orders ?? [])[0],
                selected_attributes: ['attr-1', 'attr-2'],
                attribute_quantities: { 'attr-1': 1, 'attr-2': 4 },
            }],
        };

        const table = itemTable(renderOrdersPage(counted, attributes));

        expect(table).toContain('Flexy | Hijau | Mata Ayam x 4');
        expect(table).not.toContain('Hijau x 1');
    });

    it('prints base and attribute rows after dimensions in the designer modal', () => {
        const table = itemTable(renderOrdersPage({ ...invoice, orders: [pricedOrder] }, [laminatingAttribute]));

        expect(table).toContain('Lebar 2,5 m x Panjang 2 m');
        expect(table).toContain('Harga dasar (produk + bahan)');
        expect(table).toContain('Rp 200.000');
        expect(table).toContain('Laminating Glossy x 2');
        expect(table).toContain('Rp 930.000');
        expect(table.indexOf('Lebar 2,5 m x Panjang 2 m')).toBeLessThan(table.indexOf('Harga dasar (produk + bahan)'));
        expect(table.indexOf('Harga dasar (produk + bahan)')).toBeLessThan(table.indexOf('Laminating Glossy x 2'));
    });

    it('does not repeat priced attribute names in the designer spec line', () => {
        const table = itemTable(renderOrdersPage({ ...invoice, orders: [pricedOrder] }, [laminatingAttribute]));

        expect(table.match(/Laminating Glossy/g)).toHaveLength(1);
        expect(table).toContain('>Flexy</p>');
        expect(table).not.toContain('Flexy | Laminating Glossy');
    });

    it('keeps the existing spec line and prints no priced rows without attributes', () => {
        for (const value of [null, { base_amount: '200000.00', attributes: [], line_total: '1130000.00' }]) {
            const table = itemTable(renderOrdersPage(
                { ...invoice, orders: [{ ...pricedOrder, pricing_breakdown: value }] },
                [laminatingAttribute]
            ));

            expect(table).toContain('Flexy | Laminating Glossy');
            expect(table).not.toContain('Harga dasar (produk + bahan)');
        }
    });

    it('right-aligns priced designer modal rows', () => {
        const html = renderOrdersPage({ ...invoice, orders: [pricedOrder] }, [laminatingAttribute]);

        expect(html).toMatch(/class="text-on-surface-variant flex justify-between gap-2 text-xs tabular-nums"><span>Harga dasar \(produk \+ bahan\)<\/span><span class="text-right whitespace-nowrap">Rp 200\.000<\/span>/);
        expect(html).toMatch(/class="text-on-surface-variant flex justify-between gap-2 text-xs tabular-nums"><span>Laminating Glossy x 2<\/span><span class="text-right whitespace-nowrap">Rp 930\.000<\/span>/);
    });

    it('prints Jasa desain after the priced attribute rows', () => {
        const withFee: Order = {
            ...pricedOrder,
            pricing_breakdown: { ...pricedOrder.pricing_breakdown!, design_fee: '25000.00' },
        };
        const table = itemTable(renderOrdersPage({ ...invoice, orders: [withFee] }, [laminatingAttribute]));

        expect(table).toContain('<span>Jasa desain</span>');
        expect(table).toContain('Rp 25.000');
        expect(table.indexOf('Laminating Glossy x 2')).toBeLessThan(table.indexOf('Jasa desain'));
    });

    it('omits the designer Jasa desain row without a positive fee', () => {
        const table = itemTable(renderOrdersPage({ ...invoice, orders: [pricedOrder] }, [laminatingAttribute]));

        expect(table).not.toContain('Jasa desain');
    });

    it('reconciles a discounted standard order in the designer modal', () => {
        const discountedOrder: Order = {
            ...(invoice.orders ?? [])[0],
            subtotal: '122000.00',
            pricing_breakdown: {
                base_amount: '99000.00',
                product_base_amount: '100000.00',
                base_unit_price: '20000.00',
                charge_multiplier: 5,
                raw_units: 5,
                charge_unit: 'pcs',
                attributes: [{
                    id: laminatingAttribute.id,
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
        };
        const table = itemTable(renderOrdersPage({ ...invoice, orders: [discountedOrder] }));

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

    it('hides the muted quantity discount line when the breakdown already shows the quantity tier discount', () => {
        const discountedOrder: Order = {
            ...(invoice.orders ?? [])[0],
            quantity_discount_percent: '10.00',
            subtotal: '182000.00',
            pricing_breakdown: {
                base_amount: '200000.00',
                attributes: [],
                discounts: [{ type: 'quantity_tier', label: 'Diskon Grosir', percent: '10.00', amount: '18000.00' }],
                line_total: '182000.00',
            },
        };
        const table = itemTable(renderOrdersPage({ ...invoice, orders: [discountedOrder] }));

        expect(table).toContain('- Diskon Grosir (10%)');
        expect(table).toContain('-Rp 18.000');
        expect(table).not.toContain('Diskon jumlah (10%)');
    });

    it('shows the muted quantity discount line when there is no quantity tier breakdown discount', () => {
        const legacyOrder: Order = {
            ...(invoice.orders ?? [])[0],
            quantity_discount_percent: '10.00',
            pricing_breakdown: null,
        };
        const legacyTable = itemTable(renderOrdersPage({ ...invoice, orders: [legacyOrder] }));

        expect(legacyTable).toContain('Diskon jumlah (10%)');

        const resellerOnlyOrder: Order = {
            ...(invoice.orders ?? [])[0],
            quantity_discount_percent: '10.00',
            pricing_breakdown: {
                base_amount: '200000.00',
                attributes: [],
                discounts: [{ type: 'reseller', label: 'Diskon Reseller', percent: '5.00', amount: '10000.00' }],
                line_total: '190000.00',
            },
        };
        const resellerTable = itemTable(renderOrdersPage({ ...invoice, orders: [resellerOnlyOrder] }));

        expect(resellerTable).toContain('- Diskon Reseller (5%)');
        expect(resellerTable).toContain('Diskon jumlah (10%)');
    });

    it('shows Harga khusus for a manual-price order in the designer modal', () => {
        const manualOrder: Order = {
            ...(invoice.orders ?? [])[0],
            selected_attributes: [laminatingAttribute.id],
            attribute_names: ['Laminating Glossy'],
            pricing_breakdown: {
                base_amount: '100000.00',
                product_base_amount: '100000.00',
                is_manual_price: true,
                attributes: [],
                line_total: '100000.00',
            },
        };
        const table = itemTable(renderOrdersPage({ ...invoice, orders: [manualOrder] }, [laminatingAttribute]));

        expect(table).toContain('Harga khusus');
        expect(table).toContain('Rp 100.000');
        expect(table).not.toContain('Harga dasar (produk + bahan)');
        expect(table.match(/Laminating Glossy/g)).toHaveLength(1);
    });

    it('shows drift amounts and the historical note in the designer modal', () => {
        const driftOrder: Order = {
            ...(invoice.orders ?? [])[0],
            quantity_discount_percent: '0.00',
            unit_price: undefined,
            attribute_names: ['Laminating Glossy'],
            pricing_breakdown: {
                base_amount: '0.00',
                historical_drift: true,
                attributes: [{ id: laminatingAttribute.id, name: 'Laminating Glossy', quantity: 2, amount: '930000.00' }],
                line_total: '930000.00',
            },
        };
        const table = itemTable(renderOrdersPage({ ...invoice, orders: [driftOrder] }));

        expect(table).toContain('Laminating Glossy');
        expect(table).toContain('Rp 930.000');
        expect(table).toContain('Harga sesuai transaksi saat pemesanan');
        expect(table).not.toContain('Harga dasar (produk + bahan)');
        expect(table).not.toContain('× Rp');
    });

    it('hides Desainer when the order does not require design', () => {
        const notRequired: Invoice = {
            ...invoice,
            orders: [{
                ...(invoice.orders ?? [])[0],
                requires_design: false,
                designer: { id: 'u-2', name: 'Rani' },
            }],
        };

        expect(itemTable(renderOrdersPage(notRequired))).not.toContain('Desainer:');
    });

    it('omits dimension and note lines when the order has none', () => {
        const bare: Invoice = {
            ...invoice,
            orders: [{
                ...(invoice.orders ?? [])[0],
                width: null,
                length: null,
                area: '0.00',
                notes: null,
            }],
        };
        const table = itemTable(renderOrdersPage(bare));

        expect(table).not.toContain('Lebar');
        expect(table).not.toContain('Luas');
        expect(table).not.toContain('Catatan:');
    });

    it('inserts Pelunasan after DP only when the invoice is settled with a down payment', () => {
        const settled = renderOrdersPage({
            ...invoice,
            discount: '0.00',
            grand_total: '100000.00',
            dp_amount: '20000.00',
            accounts_receivable: '0.00',
        });

        expect(settled).toContain('<span>Pelunasan</span>');
        expect(settled).toContain('Rp 80.000');
        expect(settled).toContain('<span>DP</span>');
        expect(settled).toContain('<span>Sisa</span>');
        expect(settled).toContain('Rp 0');

        const zero = renderOrdersPage({
            ...invoice,
            dp_amount: '0.00',
            accounts_receivable: '0.00',
        });
        expect(zero).toContain('<span>DP</span>');
        expect(zero).toContain('<span>Sisa</span>');
        expect(zero).not.toContain('<span>Pelunasan</span>');
    });

    it('offers Batalkan to the designer on their own unclaimed unstarted draft', () => {
        auth.current = designerUser();

        const html = renderOrdersPage(ownInvoice());

        // Batalkan is destructive: overflow-only, behind the contextual trigger.
        expect(html).not.toContain('>Batalkan<');
        expect(html).toContain('aria-label="Aksi lainnya untuk INV-001"');
    });

    it('keeps Batalkan on a draft the designer claimed themselves', () => {
        auth.current = designerUser();

        const html = renderOrdersPage(
            ownInvoice({}, { designer_id: 'u-1', designer: { id: 'u-1', name: 'Dewi' }, design_status: 1 })
        );

        expect(html).not.toContain('>Batalkan<');
        expect(html).toContain('aria-label="Aksi lainnya untuk INV-001"');
    });

    it('hides Batalkan on another designers invoice', () => {
        auth.current = designerUser();

        const html = renderOrdersPage(ownInvoice({ designer: { id: 'u-9', name: 'Sari' } }));

        expect(html).not.toContain('>Batalkan<');
    });

    it('hides Batalkan when an order is claimed by another designer', () => {
        auth.current = designerUser();

        const html = renderOrdersPage(
            ownInvoice({}, { designer_id: 'u-9', designer: { id: 'u-9', name: 'Sari' }, design_status: 1 })
        );

        expect(html).not.toContain('>Batalkan<');
    });

    it('hides Batalkan when a design is approved', () => {
        auth.current = designerUser();

        const approved = renderOrdersPage(
            ownInvoice({}, { requires_design: true, design_status: 2, design_approved_at: '2026-11-28T10:00:00' })
        );
        expect(approved).not.toContain('>Batalkan<');

        const stamped = renderOrdersPage(
            ownInvoice({}, { design_approved_at: '2026-11-28T10:00:00' })
        );
        expect(stamped).not.toContain('>Batalkan<');
    });

    it('hides Batalkan once an order leaves the queue or the invoice is not an unpaid draft', () => {
        auth.current = designerUser();

        expect(renderOrdersPage(ownInvoice({}, { status: 1 }))).not.toContain('>Batalkan<');
        expect(renderOrdersPage(ownInvoice({ status: 1 }))).not.toContain('>Batalkan<');
        expect(renderOrdersPage(ownInvoice({ status: 3 }))).not.toContain('>Batalkan<');
    });

    it('hides Batalkan from a logged-out visitor', () => {
        auth.current = null;

        expect(renderOrdersPage(ownInvoice())).not.toContain('>Batalkan<');
        expect(renderOrdersPage(invoice)).not.toContain('>Batalkan<');
    });
});

describe('DesignerOrdersPage Tiket navigation', () => {
    let dom: MiniDom;
    let container: MiniElement;
    let root: Root;
    let createRootFn: typeof import('react-dom/client').createRoot;

    beforeAll(async () => {
        dom = installMiniDom();
        const reactDomClient = await import('react-dom/client');
        createRootFn = reactDomClient.createRoot;
    });

    beforeEach(() => {
        auth.current = designerUser();
        navigateSpy.mockClear();
        container = dom.createContainer();
        root = createRootFn(container as unknown as Element);
    });

    afterEach(async () => {
        await act(async () => {
            root.unmount();
        });
        container.remove();
        for (const child of [...dom.document.body.childNodes]) {
            dom.document.body.removeChild(child);
        }
    });

    function elementsOf(node: MiniElement): MiniElement[] {
        return [
            node,
            ...node.childNodes
                .filter((child): child is MiniElement => child instanceof MiniElement)
                .flatMap(elementsOf),
        ];
    }

    async function mountPage(): Promise<void> {
        const queryClient = new QueryClient({
            defaultOptions: { queries: { retry: false, staleTime: Infinity } },
        });
        queryClient.setQueryData(['designer', 'invoices', '', '', 'priority', 'desc', 1], {
            data: [invoice],
            links: { first: null, last: null, prev: null, next: null },
            meta: { current_page: 1, last_page: 1, per_page: 20, total: 1 },
        });
        queryClient.setQueryData(['quote-options', 'edit'], { attributes: [] });

        await act(async () => {
            root.render(
                <QueryClientProvider client={queryClient}>
                    <MemoryRouter initialEntries={['/designer/orders']}>
                        <DesignerOrdersPage />
                    </MemoryRouter>
                </QueryClientProvider>
            );
        });
    }

    it('navigates client-side for the Tiket row action without a raw anchor', async () => {
        await mountPage();

        const ticketButton = elementsOf(container).find(
            (element) =>
                element.localName === 'button' && element.getAttribute('aria-label') === 'Tiket'
        );
        expect(ticketButton, 'Tiket icon button').toBeDefined();
        expect(
            elementsOf(container).some(
                (element) =>
                    element.localName === 'a'
                    && element.getAttribute('aria-label') === 'Tiket'
            )
        ).toBe(false);

        await act(async () => {
            clickElement(ticketButton!);
        });

        expect(navigateSpy).toHaveBeenCalledWith('/orders/inv-1/ticket');
    });
});
