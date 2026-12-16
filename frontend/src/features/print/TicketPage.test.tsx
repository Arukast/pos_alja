import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { renderToStaticMarkup } from 'react-dom/server';
import { MemoryRouter, Route, Routes } from 'react-router';
import { describe, expect, it } from 'vitest';

import type { Invoice, Order } from '../../api/types';
import { formatDate } from '../../lib/dates';
import { TicketPage } from './TicketPage';

const baseOrder: Order = {
    id: 'order-1',
    product_id: 'p-1',
    product: 'Spanduk Flexy',
    material_id: 'm-flexy',
    material: 'Flexy',
    customer_type: 'Reguler',
    file_name: 'banner.pdf',
    notes: null,
    area: '2.00',
    width: '2',
    length: '1',
    quantity: '1',
    selected_attributes: [],
    ordered_at: '2026-11-27',
    designer_id: null,
    status: 0,
    pickup_status: 0,
    requires_design: false,
    design_mode: 'file_ready',
    design_status: 0,
    design_approved_at: null,
    priority: 1,
    is_manual_price: false,
};

const baseInvoice: Invoice = {
    id: 'inv-1',
    invoice_number: 'INV-001',
    branch: null,
    customer: null,
    designer: null,
    created_date: '2026-11-27',
    deadline: '2026-12-02',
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
    orders: [baseOrder],
    payments: [],
};

function renderTicket(invoice: Invoice): string {
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    queryClient.setQueryData(['invoice', 'ticket', 'inv-1'], { invoice });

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

describe('TicketPage per-item deadline', () => {
    it('displays the effective item deadline override on the item row', () => {
        const html = renderTicket({
            ...baseInvoice,
            orders: [
                {
                    ...baseOrder,
                    deadline: '2026-11-28',
                    effective_deadline: '2026-11-28',
                },
            ],
        });

        expect(html).toContain(formatDate('2026-11-28'));
    });

    it('falls back to the invoice deadline when an item has no effective deadline', () => {
        const html = renderTicket({
            ...baseInvoice,
            orders: [
                {
                    ...baseOrder,
                    deadline: null,
                    effective_deadline: null,
                },
            ],
        });

        expect(html).toContain(formatDate('2026-12-02'));
    });

    it('shows both an overridden item deadline and the fallback on a multi-item ticket', () => {
        const html = renderTicket({
            ...baseInvoice,
            orders: [
                {
                    ...baseOrder,
                    id: 'order-1',
                    effective_deadline: '2026-11-28',
                },
                {
                    ...baseOrder,
                    id: 'order-2',
                    product: 'Kartu Nama',
                    file_name: 'kartu.pdf',
                    effective_deadline: null,
                },
            ],
        });

        expect(html).toContain(formatDate('2026-11-28'));
        expect(html).toContain(formatDate('2026-12-02'));
    });
});

describe('TicketPage Makloon badge', () => {
    it('shows a Makloon badge only on outsourced item rows', () => {
        const html = renderTicket({
            ...baseInvoice,
            orders: [
                {
                    ...baseOrder,
                    id: 'order-outsourced',
                    product: 'Buku Offset',
                    file_name: 'buku.pdf',
                    is_outsourced: true,
                },
                {
                    ...baseOrder,
                    id: 'order-inhouse',
                    product: 'Spanduk Flexy',
                    file_name: 'banner.pdf',
                    is_outsourced: false,
                },
                {
                    ...baseOrder,
                    id: 'order-legacy',
                    product: 'Kartu Nama',
                    file_name: 'kartu.pdf',
                },
            ],
        });

        expect(html).toContain('>Makloon<');
        expect((html.match(/>Makloon</g) ?? []).length).toBe(1);
    });

    it('omits the Makloon badge when is_outsourced is false or undefined', () => {
        const html = renderTicket({
            ...baseInvoice,
            orders: [
                { ...baseOrder, id: 'order-1', is_outsourced: false },
                { ...baseOrder, id: 'order-2' },
            ],
        });

        expect(html).not.toContain('Makloon');
    });

    it('keeps ticket output free of vendor and cost details for outsourced items', () => {
        const html = renderTicket({
            ...baseInvoice,
            orders: [
                {
                    ...baseOrder,
                    is_outsourced: true,
                    outsource_status: 'at_vendor',
                    outsource_vendor_name: 'Vendor Offset',
                    outsource_cost: '75000.00',
                    outsource_notes: 'Rahasia vendor',
                },
            ],
        });

        expect(html).toContain('>Makloon<');
        expect(html).not.toContain('Vendor Offset');
        expect(html).not.toContain('75.000');
        expect(html).not.toContain('75000');
        expect(html).not.toContain('at_vendor');
        expect(html).not.toContain('Rahasia vendor');
        expect(html).not.toContain('Rp');
    });
});

describe('TicketPage A5 SPK geometry', () => {
    it('renders the A5 portrait sheet with black bordered grid and no A4/gray remnants', () => {
        const html = renderTicket(baseInvoice);

        expect(html).toContain('spk-job-ticket-a5');
        expect(html).toContain('@page { size: A5 portrait; margin: 8mm; }');
        expect(html).toContain('border-black');
        expect(html).toContain('print-color-exact');
        expect(html).toContain('print-brand-stripe-bar');
        expect(html).toContain('no-print');
        expect(html).toContain('Kembali');
        expect(html).toContain('Cetak tiket');
        expect(html).toContain('max-w-[148mm]');
        expect(html).toContain('print-avoid-break');
        expect(html).not.toContain('@page { size: A4');
        expect(html).not.toContain('297mm');
        expect(html).not.toContain('max-w-[210mm]');
        expect(html).not.toContain('Luas (m²)');
        expect(html).not.toContain('text-gray-600');
        expect(html).not.toContain('border-gray-300');
    });
});

describe('TicketPage identity grid', () => {
    it('shows large bold invoice number, date-only deadline, created date, customer, inputter and source', () => {
        const html = renderTicket({
            ...baseInvoice,
            branch: { id: 'branch-1', name: 'Cabang Bandung' },
            customer: { id: 'cust-1', name: 'Sinta', phone: '0812' },
            designer: { id: 'des-1', name: 'Rina Desainer' },
            source: 0,
        });

        expect(html).toContain('Tiket Perintah Kerja');
        expect(html).toContain('Cabang Bandung');
        expect(html).toContain('>Normal<');
        expect(html).toContain('title="Prioritas 1"');
        expect(html).toMatch(/class="[^"]*text-2xl[^"]*font-bold[^"]*"[^>]*>INV-001</);
        expect(html).toContain('Invoice');
        expect(html).toContain('Tenggat');
        expect(html).toContain(formatDate('2026-12-02'));
        expect(html).not.toContain('WIB');
        expect(html).toContain('Dibuat');
        expect(html).toContain(formatDate('2026-11-27'));
        expect(html).toContain('Pelanggan');
        expect(html).toContain('Sinta');
        expect(html).toContain('0812');
        expect(html).toContain('Diinput oleh');
        expect(html).toContain('Rina Desainer');
        expect(html).toContain('Sumber: Offline');
    });

    it('shows Online source when source is 1', () => {
        const html = renderTicket({ ...baseInvoice, source: 1 });

        expect(html).toContain('Sumber: Online');
    });
});

describe('TicketPage SPK item fields', () => {
    const finishingIds = [
        '11111111-1111-4111-8111-111111111111',
        '22222222-2222-4222-8222-222222222222',
    ];
    const populatedOrder: Order = {
        ...baseOrder,
        quantity: '3',
        attribute_names: ['Mata Ayam', 'Laminasi Doff'],
        selected_attributes: finishingIds,
        attribute_quantities: { [finishingIds[1]]: 4 },
        operator: { id: 'op-1', name: 'Budi Operator' },
    };

    it('renders Bahan, Dimensi, Jml, Finishing checkboxes, File and Operator from enriched fields', () => {
        const html = renderTicket({ ...baseInvoice, orders: [populatedOrder] });

        expect(html).toContain('Bahan');
        expect(html).toContain('Flexy');
        expect(html).toContain('Dimensi');
        expect(html).toContain('200 × 100 cm');
        expect(html).toContain('Jml');
        expect(html).toContain('>3<');
        expect(html).toContain('Finishing');
        expect(html).toMatch(/aria-hidden="true"[^>]*border-black[^>]*><\/span><span[^>]*>Mata Ayam<\/span>/);
        expect(html).toContain('Laminasi Doff x 4');
        expect(html).not.toContain(finishingIds[0]);
        expect(html).not.toContain(finishingIds[1]);
        expect(html).toContain('File');
        expect(html).toContain('banner.pdf');
        expect(html).toContain('Operator');
        expect(html).toContain('Budi Operator');
    });

    it('renders dash fallbacks when material, dimensions, finishing, file and operator are missing', () => {
        const html = renderTicket({
            ...baseInvoice,
            orders: [
                {
                    ...baseOrder,
                    material: null,
                    width: null,
                    length: null,
                    area: '0',
                    file_name: null,
                    attribute_names: [],
                    selected_attributes: [],
                    attribute_quantities: {},
                    operator: null,
                },
            ],
        });

        expect(html).toContain('Bahan');
        expect(html).toContain('Dimensi');
        expect(html).toContain('Finishing');
        expect(html).toContain('File');
        expect(html).toContain('Operator');
        expect((html.match(/>-<\//g) ?? []).length).toBeGreaterThanOrEqual(5);
    });

    it('renders dash for Operator when operator is absent', () => {
        const html = renderTicket({
            ...baseInvoice,
            orders: [{ ...baseOrder, operator: undefined }],
        });

        expect(html).toContain('Operator');
        expect((html.match(/>-<\//g) ?? []).length).toBeGreaterThanOrEqual(1);
    });

    it('renders per-item Catatan only when notes are non-empty after trimming', () => {
        const html = renderTicket({
            ...baseInvoice,
            orders: [
                { ...baseOrder, id: 'order-1', notes: 'Tolong cek warna' },
                { ...baseOrder, id: 'order-2', notes: '   ' },
                { ...baseOrder, id: 'order-3', notes: null },
            ],
        });

        expect(html).toContain('Catatan');
        expect(html).toContain('Tolong cek warna');
        expect((html.match(/Catatan/g) ?? []).length).toBe(1);
    });

    it('omits Catatan entirely when all notes are empty', () => {
        const html = renderTicket({ ...baseInvoice, orders: [{ ...baseOrder, notes: '   ' }] });

        expect(html).not.toContain('Catatan');
    });
});

describe('TicketPage preserved checklist, sign-off and empty state', () => {
    it('keeps production checklist, counts and three sign-off boxes including Operator', () => {
        const html = renderTicket({
            ...baseInvoice,
            orders: [
                { ...baseOrder, id: 'order-1', status: 0 },
                { ...baseOrder, id: 'order-2', status: 1 },
                { ...baseOrder, id: 'order-3', status: 2 },
            ],
        });

        expect(html).toContain('Daftar periksa produksi');
        expect(html).toContain('Antrean');
        expect(html).toContain('Diproses');
        expect(html).toContain('Selesai');
        expect((html.match(/1 item/g) ?? []).length).toBe(3);
        expect(html).toContain('Tanda tangan');
        expect(html).toContain('Desainer');
        expect(html).toContain('Produksi');
        expect(html).toContain('>Operator<');
    });

    it('shows Belum ada item. inside a bordered cell when there are no orders', () => {
        const html = renderTicket({ ...baseInvoice, orders: [] });

        expect(html).toContain('Belum ada item.');
        expect(html).toContain('border-black');
    });
});

describe('TicketPage numeric dimensions from the API', () => {
    it('renders numeric area without crashing when width and length are null', () => {
        const html = renderTicket({
            ...baseInvoice,
            orders: [
                {
                    ...baseOrder,
                    width: null,
                    length: null,
                    area: 184.7,
                },
            ],
        });

        expect(html).toContain('Dimensi');
        expect(html).toContain('184,7 m²');
    });

    it('renders numeric width and length without crashing', () => {
        const html = renderTicket({
            ...baseInvoice,
            orders: [
                {
                    ...baseOrder,
                    width: 3,
                    length: 1,
                    area: 184.7,
                    quantity: 2 as unknown as string,
                },
            ],
        });

        expect(html).toContain('300 × 100 cm');
        expect(html).toContain('>2<');
    });
});

describe('TicketPage A5 money-free regression', () => {
    it('renders no money strings even when new SPK fields are populated and money-bearing fields exist on the payload', () => {
        const html = renderTicket({
            ...baseInvoice,
            orders: [
                {
                    ...baseOrder,
                    material: 'Flexy',
                    width: '2',
                    length: '1',
                    operator: { id: 'op-1', name: 'Budi Operator' },
                    attribute_names: ['Mata Ayam'],
                    selected_attributes: ['attr-1'],
                    attribute_quantities: { 'attr-1': 2 },
                    pricing_breakdown: {
                        base_amount: '50000.00',
                        design_fee: '10000.00',
                        attributes: [],
                        line_total: '150000.00',
                    },
                    unit_price: '50000.00',
                    subtotal: '150000.00',
                    cost: '30000.00',
                    profit: '20000.00',
                    outsource_cost: '25000.00',
                    outsource_vendor_name: 'Vendor Rahasia',
                } as Order,
            ],
        });

        expect(html).toContain('Bahan');
        expect(html).toContain('Budi Operator');
        expect(html).not.toContain('Rp');
        expect(html).not.toContain('Subtotal');
        expect(html).not.toContain('Harga dasar');
        expect(html).not.toContain('Jasa desain');
        expect(html).not.toContain('Vendor Rahasia');
        expect(html).not.toContain('50000');
        expect(html).not.toContain('150000');
        expect(html).not.toContain('25000');
        expect(html).not.toContain('pricing_breakdown');
    });
});
