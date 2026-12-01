import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { renderToStaticMarkup } from 'react-dom/server';
import { MemoryRouter } from 'react-router';
import { describe, expect, it } from 'vitest';

import type { DesignQueueItem } from '../../api/types';
import { AuthProvider } from '../../auth/AuthProvider';
import { DesignQueuePage } from './DesignQueuePage';

const baseItem: DesignQueueItem = {
    id: 'order-1',
    invoice_number: 'INV-001',
    customer_name: 'Toko Sinar',
    product_name: 'Spanduk Flexy',
    file_name: 'spanduk_toko.pdf',
    notes: null,
    area: '2.00',
    quantity: '1',
    ordered_at: '2026-11-27',
    deadline: '2026-12-02',
    priority: 3,
    invoice_status: 0,
    design_status: 0,
};

function renderQueue(items: DesignQueueItem[] = [baseItem]): string {
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    queryClient.setQueryData(['design', 'queue', '', '', '', '', 1], {
        data: items,
        links: { first: null, last: null, prev: null, next: null },
        meta: { current_page: 1, last_page: 1, per_page: 20, total: items.length },
    });

    return renderToStaticMarkup(
        <QueryClientProvider client={queryClient}>
            <AuthProvider>
                <MemoryRouter initialEntries={['/designer/designs']}>
                    <DesignQueuePage />
                </MemoryRouter>
            </AuthProvider>
        </QueryClientProvider>
    );
}

describe('DesignQueuePage', () => {
    it('renders the design queue rows with status and priority but no money columns', () => {
        const html = renderQueue();

        expect(html).toContain('INV-001');
        expect(html).toContain('spanduk_toko.pdf');
        expect(html).toContain('>Prioritas<');
        expect(html).toContain('>Pembayaran<');
        expect(html).toContain('Belum Dibayar');
        expect(html).toContain('Menunggu Desain');
        expect(html).toContain('Mulai');
        expect(html).not.toContain('Rp');
        expect(html).not.toContain('Harga');
        expect(html).not.toContain('Subtotal');
    });

    it('shows the paid invoice badge on a queue row', () => {
        const html = renderQueue([{ ...baseItem, id: 'order-paid', invoice_status: 2 }]);

        expect(html).toContain('Lunas');
        expect(html).not.toContain('Belum Dibayar');
    });

    it('keeps the product name and quantity in the compact card row', () => {
        const html = renderQueue();

        expect(html).toContain('Spanduk Flexy');
        expect(html).toContain('Jml: 1');
    });

    it('offers the status filter with the actionable default', () => {
        const html = renderQueue();

        expect(html).toContain('Menunggu &amp; Sedang Desain');
        expect(html).toMatch(/<option value="0">Menunggu Desain<\/option>/);
        expect(html).toMatch(/<option value="1">Sedang Desain<\/option>/);
        expect(html).toMatch(/<option value="2">Disetujui<\/option>/);
    });

    it('shows the action that matches each design status', () => {
        const html = renderQueue([
            { ...baseItem, id: 'order-1', design_status: 0 },
            { ...baseItem, id: 'order-2', invoice_number: 'INV-002', design_status: 1 },
            { ...baseItem, id: 'order-3', invoice_number: 'INV-003', design_status: 2 },
        ]);

        expect(html).toContain('Mulai');
        expect(html).toContain('Setujui');
        expect(html).toContain('Revisi');
    });
});
