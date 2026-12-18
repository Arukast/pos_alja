import { onlineManager, QueryClient, QueryClientProvider } from '@tanstack/react-query';
import type { ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';

import type { ProductionQueueItem } from '../../api/types';
import { AuthProvider } from '../../auth/AuthProvider';
import { formatDate } from '../../lib/dates';
import { ProductionQueuePage, productionQueueFilters, type ProductionQueueTab } from './ProductionQueuePage';

type ResourceTableProps = {
    density?: string;
    expandedRow?: (row: ProductionQueueItem) => ReactNode;
    [key: string]: unknown;
};

const resourceTables: ResourceTableProps[] = [];

vi.mock('../../components/ResourceTable', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../../components/ResourceTable')>();

    return {
        ...actual,
        ResourceTable: (props: ResourceTableProps) => {
            resourceTables.push(props);

            return (actual.ResourceTable as unknown as (props: ResourceTableProps) => ReactNode)(props);
        },
    };
});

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
    resourceTables.length = 0;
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
        expect(html).toContain('aria-label="Mulai ');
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

    it('renders print-floor status triggers at 48px coarse size with Gagal in overflow', () => {
        const startHtml = renderQueue();
        expect(buttonTagFor(startHtml, 'Mulai ')).toContain('h-10');
        expect(buttonTagFor(startHtml, 'Mulai ')).toContain('coarse:min-h-12');
        expect(buttonTagFor(startHtml, 'Bahan Terbuang ')).toContain('h-10');
        expect(buttonTagFor(startHtml, 'Bahan Terbuang ')).not.toContain('coarse:min-h-12');

        const completeHtml = renderQueue({
            items: [{ ...actionable, id: 'order-4', status: 1 }],
        });
        expect(buttonTagFor(completeHtml, 'Selesaikan ')).toContain('coarse:min-h-12');
        // Gagal is destructive: overflow-only, never a visible bare icon.
        expect(completeHtml).not.toContain('aria-label="Gagal ');
        expect(completeHtml).toContain('aria-haspopup="menu"');
        expect(buttonTagFor(completeHtml, 'Bahan Terbuang ')).not.toContain('coarse:min-h-12');

        const failedHtml = renderQueue({
            items: [{ ...actionable, id: 'order-3', status: 3, has_waste: false }],
        });
        expect(buttonTagFor(failedHtml, 'Proses Ulang ')).toContain('coarse:min-h-12');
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

    it('passes compact density and a rincian toggle for the pipeline stepper', () => {
        const html = renderQueue({ items: [{ ...actionable, id: 'order-stepper', status: 1 }] });
        const table = resourceTables.at(-1);

        expect(table).toBeDefined();
        expect(table!.density).toBe('compact');
        expect(table!.expandedRow).toBeTypeOf('function');
        expect(html).toContain('aria-label="Tampilkan rincian"');
        expect(html).toContain('>Rincian<');
    });

    it('relocates Pelanggan and Operator into the wide cells and restores merged Area/Diterima sort affordances', () => {
        const operatorName = 'QA Production Bandung Yang Sangat Panjang Sekali';
        const html = renderQueue({
            items: [{ ...actionable, operator: { id: 'op-1', name: operatorName } }],
        });

        expect(html).not.toContain('>Pelanggan</th>');
        expect(html).not.toContain('>Operator</th>');
        // Area/Diterima sorts live as stacked sub-headers inside the merged
        // Jml/Tenggat columns (Unit 1 sortKeys restored, no extra columns).
        expect(html).toContain('aria-label="Urutkan Area"');
        expect(html).toContain('aria-label="Urutkan Diterima"');
        expect(html).toContain('aria-label="Urutkan Jml"');
        expect(html).not.toContain('>Area</th>');
        expect(html).not.toContain('>Diterima</th>');
        const table = resourceTables.at(-1);
        const columns = table!.columns as Array<{ header: string; sortKey?: string; subHeader?: { label: string; sortKey: string } }>;
        expect(columns.find((column) => column.header === 'Jml')).toMatchObject({
            sortKey: 'quantity',
            subHeader: { label: 'Area', sortKey: 'area' },
        });
        expect(columns.find((column) => column.header === 'Tenggat')).toMatchObject({
            subHeader: { label: 'Diterima', sortKey: 'ordered_at' },
        });
        expect(html).toContain('2 m²');
        expect(html).toContain('Diterima:');
        expect(html).toContain('Toko Sinar');
        // Operator survives as single-line truncated text with the full value in title/DOM.
        expect(html).toContain(`title="${operatorName}"`);
        expect(html).toContain(operatorName);
        expect(html).toMatch(/overflow-hidden[^"]*text-ellipsis[^"]*whitespace-nowrap/);
        // Essential actions stay present.
        expect(html).toContain('Mulai');
    });

    it('renders the full money-free pipeline stepper in the expanded row for a processing order', () => {
        renderQueue({ items: [{ ...actionable, id: 'order-stepper', status: 1 }] });
        const expandedRow = resourceTables.at(-1)!.expandedRow!;

        expect(expandedRow).toBeTypeOf('function');

        const html = renderToStaticMarkup(
            <>{expandedRow({ ...actionable, id: 'order-stepper', status: 1 })}</>
        );

        expect(html).toContain('data-variant="full"');
        expect(html).toContain('aria-label="Tahap produksi"');
        expect(html).toContain('Antrean');
        expect(html).toContain('Desain / Prepress');
        expect(html).toContain('Cetak &amp; Finishing');
        expect(html).toContain('Siap Diambil');
        expect(html).toContain('Tidak diperlukan');
        expect(html).not.toContain('Rp');
        expect(html).not.toContain('Harga');
        expect(html).not.toContain('Biaya');
        expect(html).not.toContain('Diskon');
        expect(html).not.toContain('Alasan:');
        // Only the queue stage carries the ordered_at timestamp; the
        // processing stage must not gain a fabricated production timestamp.
        expect(html.match(new RegExp(formatDate(actionable.ordered_at), 'g'))).toHaveLength(1);
    });

    it('shows the file proof card in the item column and mobile file line', () => {
        const html = renderQueue();

        expect(html).toContain('>PDF<');
        // Mobile file line wraps the block FileProofCard in a block div, not a span.
        expect(html).toContain('<div class="mt-1 block lg:hidden">');
        expect(html).not.toContain('<span class="mt-1 block lg:hidden"><div');
        // Two cards (title+visible each) plus the file name in both the
        // mobile and desktop copies of each row-action aria-label.
        expect(html.match(/banner_toko\.pdf/g)).toHaveLength(8);
        expect(html).toContain('title="banner_toko.pdf"');
        // Invoice and numeric columns stay fully visible, never truncated.
        expect(html).toContain('INV-001');
        expect(html).not.toContain('title="INV-001"');
        expect(html).toContain('tabular-nums');
        expect(html).toContain('whitespace-nowrap');
    });

    it('middle-truncates a long file name in the proof card while keeping the full title', () => {
        const longName = 'desain-spanduk-promosi-toko-baru-final-revisi-2.pdf';
        const html = renderQueue({
            items: [{ ...actionable, id: 'order-long', file_name: longName }],
        });

        expect(html).toContain(`title="${longName}"`);
        expect(html).toContain('…');
        expect(html).toContain('sr-only');
    });

    it('falls back to a dash in the item column when there is no file name', () => {
        const html = renderQueue({
            items: [{ ...actionable, id: 'order-nofile', file_name: null }],
        });

        expect(html).not.toContain('>PDF<');
        expect(html).not.toContain('title="banner_toko.pdf"');
        expect(html).toContain('aria-label="Mulai INV-001"');
    });
});
