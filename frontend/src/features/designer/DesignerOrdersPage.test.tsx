import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { renderToStaticMarkup } from 'react-dom/server';
import { MemoryRouter } from 'react-router';
import { describe, expect, it } from 'vitest';

import type { Invoice } from '../../api/types';
import { AuthProvider } from '../../auth/AuthProvider';
import { DesignerOrdersPage } from './DesignerOrdersPage';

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
        ordered_at: '2026-11-27',
        status: 0,
        pickup_status: 0,
        requires_design: false,
        design_status: 2,
        design_approved_at: null,
        priority: 1,
        is_manual_price: false,
    }],
};

function renderOrdersPage(currentInvoice: Invoice = invoice): string {
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    queryClient.setQueryData(['invoice', 'detail', null], { invoice: currentInvoice });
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

describe('DesignerOrdersPage', () => {
    it('renders a sortable invoice header using the wrapper query key', () => {
        const html = renderOrdersPage();

        expect(html).toMatch(/<th[^>]*aria-sort="none"[^>]*>/);
        expect(html).toMatch(/<button[^>]*aria-label="Urutkan Invoice"[^>]*>/);
        expect(html).toContain('<h2 class="font-semibold">Pesanan</h2>');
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

    it('keeps the item table wide enough to scroll instead of collapsing columns at 390px', () => {
        const html = renderOrdersPage();

        expect(html).toMatch(/<table[^>]*aria-label="Item pesanan"[^>]*class="[^"]*min-w-\[36rem\]!/);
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

    it('shows the invoice design summary and the maximum priority across its orders', () => {
        const designInvoice: Invoice = {
            ...invoice,
            orders: [
                { ...(invoice.orders ?? [])[0], id: 'order-1', requires_design: true, design_status: 0, priority: 2 },
                { ...(invoice.orders ?? [])[0], id: 'order-2', requires_design: true, design_status: 2, priority: 5 },
            ],
        };

        const html = renderOrdersPage(designInvoice);

        expect(html).toContain('>Desain<');
        expect(html).toContain('>Prioritas<');
        expect(html).toContain('>Menunggu Desain<');
        expect(html).toContain('>Sangat Tinggi<');
        expect(html).toContain('title="Prioritas 5"');
    });
});
