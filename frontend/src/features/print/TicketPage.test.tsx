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
