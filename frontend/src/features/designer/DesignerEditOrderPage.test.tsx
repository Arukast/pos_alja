import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { renderToStaticMarkup } from 'react-dom/server';
import { MemoryRouter, Route, Routes } from 'react-router';
import { describe, expect, it } from 'vitest';

import type { Quote, QuoteOptions } from '../../api/queries';
import type { Invoice, Order } from '../../api/types';
import { AuthProvider } from '../../auth/AuthProvider';
import { DesignerEditOrderPage } from './DesignerEditOrderPage';
import { lockedItemSubmission } from './orderSpecs';
import { invoiceItemPreviewRequest } from './quotePreview';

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
        material: 'Flexy',
        customer_type: 'Reguler',
        discount_amount: '0.00',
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
        design_mode: 'design_service',
        design_status: 2,
        design_approved_at: null,
        priority: 1,
        is_manual_price: false,
    }],
};

const options: QuoteOptions = {
    categories: [],
    products: [{
        id: 'p-banner',
        name: 'Spanduk Flexy',
        selling_unit: 'm2',
        price: '0.00',
        branch_id: 'br-1',
        branch_name: null,
        is_active: true,
        category: null,
        materials: [{ id: 'm-flexy', name: 'Flexy', yield_quantity: '1' }],
        material_ids: ['m-flexy'],
        requires_material: true,
        requires_design: true,
        uses_attributes: false,
        attribute_types: [],
        attribute_type_ids: [],
        compatible_attributes: [],
        attribute_ids: [],
    }],
    materials: [{ id: 'm-flexy', name: 'Flexy', type: 'roll', dimensions: null }],
    attributes: [],
    attribute_types: [],
    priority_surcharges: {
        high: { type: 'percent', value: '0.00' },
        urgent: { type: 'percent', value: '0.00' },
    },
};

function renderEditPage(
    currentInvoice: Invoice = invoice,
    currentOptions: QuoteOptions = options,
    preview?: { key: string; data: Array<{ quote: Quote }> }
): string {
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    queryClient.setQueryData(['invoice', 'detail', 'inv-1'], { invoice: currentInvoice });
    queryClient.setQueryData(['quote-options', 'edit'], currentOptions);

    if (preview) {
        queryClient.setQueryData(['invoice-items-preview', preview.key], preview.data);
    }

    return renderToStaticMarkup(
        <QueryClientProvider client={queryClient}>
            <AuthProvider>
                <MemoryRouter initialEntries={['/designer/orders/inv-1/edit']}>
                    <Routes>
                        <Route path="/designer/orders/:id/edit" element={<DesignerEditOrderPage />} />
                    </Routes>
                </MemoryRouter>
            </AuthProvider>
        </QueryClientProvider>
    );
}

describe('DesignerEditOrderPage', () => {
    it('offers a separate product select and material select for an editable invoice', () => {
        const html = renderEditPage();

        expect(html).toContain('>Produk<');
        expect(html).not.toContain('>Produk dan bahan<');
        expect(html).toContain('>Bahan<');
        expect(html).toMatch(/<option value="m-flexy"[^>]*>Flexy<\/option>/);
    });

    it('keeps a saved inactive material in the Bahan select', () => {
        const savedInvoice: Invoice = {
            ...invoice,
            orders: [{ ...(invoice.orders ?? [])[0], material_id: 'm-lama', material: 'Bahan Lama' }],
        };

        const html = renderEditPage(savedInvoice);

        expect(html).toMatch(/<option value="m-lama"[^>]*>Bahan Lama \(nonaktif\)<\/option>/);
    });

    it('keeps a saved material that is no longer compatible with the product', () => {
        const savedInvoice: Invoice = {
            ...invoice,
            orders: [{ ...(invoice.orders ?? [])[0], material_id: 'm-kertas', material: 'Kertas' }],
        };
        const compatibleOptions: QuoteOptions = {
            ...options,
            products: [{ ...options.products[0], material_ids: ['m-flexy'] }],
            materials: [...options.materials, { id: 'm-kertas', name: 'Kertas', type: null, dimensions: null }],
        };

        const html = renderEditPage(savedInvoice, compatibleOptions);

        expect(html).toMatch(/<option value="m-kertas"[^>]*>Kertas \(tidak kompatibel\)<\/option>/);
    });

    it('offers a Prioritas select initialized from the saved order', () => {
        const prioritizedInvoice: Invoice = {
            ...invoice,
            orders: [{ ...(invoice.orders ?? [])[0], priority: 3 }],
        };

        const html = renderEditPage(prioritizedInvoice);

        expect(html).toContain('>Prioritas<');
        expect(html).toMatch(/<option value="3" selected="">3 Urgent<\/option>/);
    });

    it('offers design mode and fee controls and hides the fee for a file-ready line', () => {
        const designInvoice: Invoice = {
            ...invoice,
            orders: [{
                ...(invoice.orders ?? [])[0],
                requires_design: true,
                design_mode: 'design_service',
                design_status: 0,
                design_approved_at: null,
            }],
        };

        const html = renderEditPage(designInvoice);

        expect(html).toContain('>Mode desain<');
        expect(html).toContain('>Biaya desain<');
        expect(html).toContain('>Jasa desain<');
        expect(html).toContain('>File siap cetak<');

        const fileReadyInvoice: Invoice = {
            ...designInvoice,
            orders: [{ ...(designInvoice.orders ?? [])[0], design_mode: 'file_ready' }],
        };

        const fileReadyHtml = renderEditPage(fileReadyInvoice);

        expect(fileReadyHtml).toContain('>Mode desain<');
        expect(fileReadyHtml).not.toContain('>Biaya desain<');
        expect(fileReadyHtml).toMatch(/<option value="file_ready" selected="">File siap cetak<\/option>/);
    });

    it('shows the debounced recalculated total before saving', () => {
        const order = (invoice.orders ?? [])[0];
        const requests = [invoiceItemPreviewRequest(
            {
                product_id: order.product_id ?? '',
                material_id: order.material_id,
                selected_attributes: order.selected_attributes,
                quantity: order.quantity,
                width: order.width ?? '',
                length: order.length ?? '',
            },
            order.attribute_quantities ?? {},
            invoice.customer?.type ?? 'Reguler'
        )];

        const html = renderEditPage(invoice, options, {
            key: JSON.stringify(requests),
            data: [{
                quote: {
                    subtotal: '90000.00',
                    area: 2,
                    quantity: 1,
                    unit_price: '45000.00',
                    charge_multiplier: 1,
                    quantity_discount_percent: '0.00',
                    discount_amount: '0.00',
                },
            }],
        });

        expect(html).toContain('Perkiraan total');
        expect(html).toContain('Rp 90.000');
    });

    it('renders a production-locked line read-only with a lock badge', () => {
        const lockedInvoice: Invoice = {
            ...invoice,
            orders: [{ ...(invoice.orders ?? [])[0], status: 1 }],
        };

        const html = renderEditPage(lockedInvoice);

        expect(html).toContain('Terkunci: Sudah diproduksi');
        expect(html).toContain('Tambah item');
        expect(html).not.toContain('>Produk<');
        expect(html).not.toContain('>Hapus<');
    });

    it('renders a design-approved line read-only and keeps the other line editable', () => {
        const mixedInvoice: Invoice = {
            ...invoice,
            orders: [
                {
                    ...(invoice.orders ?? [])[0],
                    requires_design: true,
                    design_status: 2,
                    design_approved_at: '2026-11-28T10:00:00',
                },
                { ...(invoice.orders ?? [])[0], id: 'order-2' },
            ],
        };

        const html = renderEditPage(mixedInvoice);

        expect(html).toContain('Terkunci: Desain disetujui');
        expect(html.split('>Produk<').length - 1).toBe(1);
        expect(html.split('>Hapus<').length - 1).toBe(1);
        expect(html).toContain('Tambah item');
    });

    it('submits a locked line with its stored raw dimensions instead of the editable fallbacks', () => {
        const locked = {
            ...(invoice.orders ?? [])[0],
            status: 1,
            quantity: '2.00',
            width: null,
            length: null,
        } as Order;

        const payload = lockedItemSubmission(locked);

        expect(payload.id).toBe('order-1');
        expect(payload.quantity).toBe('2.00');
        expect(payload.width).toBeNull();
        expect(payload.length).toBeNull();
    });
});
