import { onlineManager, QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';

import type { ProductionQueueItem } from '../../api/types';
import { AuthProvider } from '../../auth/AuthProvider';
import { formatDate } from '../../lib/dates';
import { ProductionQueuePage, productionQueueFilters, type ProductionQueueTab } from './ProductionQueuePage';

const invoice: NonNullable<ProductionQueueItem['invoice']> = {
    id: 'inv-1',
    invoice_number: 'INV-001',
    deadline: '2026-12-02',
    pickup_status: 0,
    customer: { id: 'cust-1', name: 'Toko Sinar' },
    designer: null,
};

const actionable: ProductionQueueItem = {
    id: 'order-1',
    file_name: 'banner_toko.pdf',
    notes: null,
    area: '2.00',
    quantity: '1',
    material_id: 'mat-1',
    ordered_at: '2026-11-27',
    status: 0,
    pickup_status: 0,
    priority: 3,
    is_actionable: true,
    blocked_reasons: [],
    requires_design: false,
    design_status: 2,
    has_waste: false,
    invoice,
    operator: null,
};

const waiting: ProductionQueueItem = {
    ...actionable,
    id: 'order-2',
    file_name: 'kartu_nama.pdf',
    priority: 1,
    is_actionable: false,
    blocked_reasons: ['payment', 'design'],
    requires_design: true,
    design_status: 0,
    invoice: { ...invoice, id: 'inv-2', invoice_number: 'INV-002' },
};

const summary = {
    queued: 4,
    waiting_payment: 2,
    waiting_design: 1,
    processing: 1,
    completed_today: 0,
    failed: 0,
};

function renderQueue({
    tab = 'ready',
    items = tab === 'ready' ? [actionable] : [waiting],
    withSummary = true,
    offline = false,
}: {
    tab?: ProductionQueueTab;
    items?: ProductionQueueItem[];
    withSummary?: boolean;
    offline?: boolean;
} = {}): string {
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    if (withSummary) {
        queryClient.setQueryData(['production', 'summary'], summary);
    }
    queryClient.setQueryData(['production', 'queue', tab, '', '', '', '', 1], {
        data: items,
        links: { first: null, last: null, prev: null, next: null },
        meta: { current_page: 1, last_page: 1, per_page: 20, total: items.length },
    });

    if (offline) {
        onlineManager.setOnline(false);
    }
    try {
        return renderToStaticMarkup(
            <QueryClientProvider client={queryClient}>
                <AuthProvider>
                    <ProductionQueuePage initialTab={tab} />
                </AuthProvider>
            </QueryClientProvider>
        );
    } finally {
        if (offline) {
            onlineManager.setOnline(true);
        }
    }
}

function buttonTagFor(html: string, ariaLabelPrefix: string): string {
    const labelIndex = html.indexOf(`aria-label="${ariaLabelPrefix}`);
    expect(labelIndex).toBeGreaterThan(-1);
    const tagStart = html.lastIndexOf('<button', labelIndex);
    const tagEnd = html.indexOf('>', labelIndex);
    expect(tagStart).toBeGreaterThan(-1);
    expect(tagEnd).toBeGreaterThan(labelIndex);
    return html.slice(tagStart, tagEnd);
}

describe('ProductionQueuePage tabs', () => {
    it('sends no blocked filter and shows only actionable rows on the ready tab', () => {
        expect(productionQueueFilters('ready', '', '')).toEqual({
            status: undefined,
            search: undefined,
            blocked: undefined,
        });

        const html = renderQueue();

        expect(html).toContain('INV-001');
        expect(html).toContain('banner_toko.pdf');
        expect(html).not.toContain('INV-002');
        expect(html).not.toContain('Menunggu pembayaran');
        expect(html).toContain('>Mulai<');
    });

    it('requests blocked=1 and renders waiting rows on the waiting tab', () => {
        expect(productionQueueFilters('waiting', '', '')).toEqual({
            status: undefined,
            search: undefined,
            blocked: 1,
        });

        const html = renderQueue({ tab: 'waiting' });

        expect(html).toContain('INV-002');
        expect(html).not.toContain('INV-001');
        expect(html).toContain('Menunggu pembayaran');
        expect(html).toContain('Menunggu desain');
    });

    it('dims waiting rows and hides their action buttons', () => {
        const html = renderQueue({ tab: 'waiting' });

        expect(html).toContain('opacity-60');
        expect(html).not.toContain('aria-label="Mulai ');
        expect(html).not.toContain('aria-label="Selesaikan ');
        expect(html).not.toContain('aria-label="Gagal ');
        expect(html).not.toContain('aria-label="Proses Ulang ');
        expect(html).not.toContain('aria-label="Bahan Terbuang ');
    });

    it('renders the priority column and the waiting counts', () => {
        const html = renderQueue();

        expect(html).toContain('>Prioritas<');
        expect(html).toContain('Siap Produksi (4)');
        expect(html).toContain('Menunggu (3)');
    });

    it('keeps the standalone waste action on failed rows without the old reminder badge', () => {
        const html = renderQueue({
            items: [{ ...actionable, id: 'order-3', status: 3, has_waste: false }],
        });

        expect(html).not.toContain('Belum ada bahan terbuang');
        expect(html).toContain('aria-label="Bahan Terbuang INV-001 banner_toko.pdf"');
        expect(html).toContain('aria-label="Proses Ulang INV-001 banner_toko.pdf"');
        expect(html).not.toContain('Catat Bahan Terbuang');
    });

    it('displays the effective item deadline override before the invoice deadline', () => {
        const html = renderQueue({
            items: [
                {
                    ...actionable,
                    deadline: '2026-11-28',
                    effective_deadline: '2026-11-28',
                },
            ],
        });

        expect(html).toContain(formatDate('2026-11-28'));
        expect(html).not.toContain(formatDate('2026-12-02'));
    });

    it('gives the primary print-floor status triggers 48px coarse-pointer height', () => {
        const startHtml = renderQueue();
        expect(buttonTagFor(startHtml, 'Mulai ')).toContain('coarse:min-h-12');
        expect(buttonTagFor(startHtml, 'Bahan Terbuang ')).not.toContain('coarse:min-h-12');

        const completeHtml = renderQueue({
            items: [{ ...actionable, id: 'order-4', status: 1 }],
        });
        expect(buttonTagFor(completeHtml, 'Selesaikan ')).toContain('coarse:min-h-12');
        expect(buttonTagFor(completeHtml, 'Gagal ')).not.toContain('coarse:min-h-12');
        expect(buttonTagFor(completeHtml, 'Bahan Terbuang ')).not.toContain('coarse:min-h-12');
    });

    it('renders the summary error state for a paused summary query without cached data', () => {
        const html = renderQueue({ withSummary: false, offline: true });

        expect(html).toContain('Antrean cetak gagal dimuat');
        expect(html).toContain('Coba lagi');
    });

    it('keeps summary stats for a paused summary query with cached data', () => {
        const html = renderQueue({ offline: true });

        expect(html).not.toContain('Antrean cetak gagal dimuat');
        expect(html).toContain('Selesai Hari Ini');
    });

    it('falls back to the invoice deadline when the item has no effective deadline', () => {
        const html = renderQueue();

        expect(html).toContain(formatDate('2026-12-02'));
    });
});
