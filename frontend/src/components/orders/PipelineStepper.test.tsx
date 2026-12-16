import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';

import type { PipelineOrderInput } from './pipelineState';
import { PipelineStepper } from './PipelineStepper';

function baseOrder(overrides: Partial<PipelineOrderInput> = {}): PipelineOrderInput {
    return {
        status: 1,
        requires_design: true,
        design_status: 2,
        design_approved_at: '2026-12-16T09:00:00',
        ordered_at: '2026-12-15T08:30:00',
        pickup_status: 0,
        ...overrides,
    };
}

const labels = ['Antrean', 'Desain / Prepress', 'Cetak &amp; Finishing', 'Siap Diambil', 'Selesai'];

function countOccurrences(html: string, needle: string): number {
    return html.split(needle).length - 1;
}

describe('PipelineStepper', () => {
    it('renders an ordered list with Tahap produksi label, all five stages, and one aria-current', () => {
        const html = renderToStaticMarkup(<PipelineStepper order={baseOrder()} variant="full" />);

        expect(html).toContain('<ol');
        expect(html).toContain('aria-label="Tahap produksi"');
        for (const label of labels) {
            expect(html).toContain(label);
        }
        expect(countOccurrences(html, 'aria-current="step"')).toBe(1);
        expect(html).toContain('Cetak &amp; Finishing');
        expect(html).toContain('15 Des 2026');
        expect(html).toContain('16 Des 2026');
    });

    it('conveys stage state with sr-only text, not colour/icon alone', () => {
        const html = renderToStaticMarkup(
            <PipelineStepper order={baseOrder({ status: 0, design_status: 1, requires_design: true })} />
        );

        expect(html).toContain('class="sr-only"');
        expect(html).toContain('Aktif');
        expect(html).toContain('Menunggu');
    });

    it('shows Tidak diperlukan sr-only text for skipped design', () => {
        const html = renderToStaticMarkup(
            <PipelineStepper order={baseOrder({ requires_design: false, design_status: 0 })} />
        );

        expect(html).toContain('Tidak diperlukan');
        expect(html).toContain('sr-only');
    });

    it('shows Gagal for failed production and no cancelled note', () => {
        const html = renderToStaticMarkup(<PipelineStepper order={baseOrder({ status: 3 })} />);

        expect(html).toContain('Gagal');
        expect(html).not.toContain('Dibatalkan');
        expect(html).not.toContain('Alasan:');
    });

    it('renders the cancelled terminal note above the list only for cancelled orders', () => {
        const withReason = renderToStaticMarkup(
            <PipelineStepper
                order={baseOrder({ status: 4, requires_design: false })}
                context={{ cancelReason: 'Pelanggan membatalkan' }}
            />
        );
        const withoutReason = renderToStaticMarkup(
            <PipelineStepper order={baseOrder({ status: 0 })} context={{ invoiceStatus: 3 }} />
        );

        expect(withReason).toContain('Dibatalkan');
        expect(withReason).toContain('Alasan: Pelanggan membatalkan');
        expect(withReason.indexOf('Dibatalkan')).toBeLessThan(withReason.indexOf('<ol'));
        expect(withoutReason).toContain('Dibatalkan');
        expect(withoutReason).not.toContain('Alasan:');
    });

    it('renders blocked notes as warning badges', () => {
        const html = renderToStaticMarkup(
            <PipelineStepper
                order={baseOrder({ status: 0, blocked_reasons: ['payment', 'design'] })}
            />
        );

        expect(html).toContain('Menunggu pembayaran');
        expect(html).toContain('Menunggu desain');
        expect(html).toContain('bg-warning-container');
        expect(html).toContain('text-on-warning-container');
    });

    it('wraps responsively: compact in two columns, full wrapping before five-across', () => {
        const compact = renderToStaticMarkup(<PipelineStepper order={baseOrder()} variant="compact" />);
        const full = renderToStaticMarkup(<PipelineStepper order={baseOrder()} variant="full" />);

        expect(compact).toContain('grid-cols-2');
        expect(full).toContain('lg:grid-cols-3');
        expect(full).toContain('2xl:grid-cols-5');
    });

    it('compact and full variants both render all five labels', () => {
        const compact = renderToStaticMarkup(<PipelineStepper order={baseOrder()} variant="compact" />);
        const full = renderToStaticMarkup(<PipelineStepper order={baseOrder()} variant="full" />);

        for (const label of labels) {
            expect(compact).toContain(label);
            expect(full).toContain(label);
        }
        expect(countOccurrences(compact, 'aria-current="step"')).toBe(1);
        expect(countOccurrences(full, 'aria-current="step"')).toBe(1);
    });

    it('production-shaped fixture markup contains no money text', () => {
        const html = renderToStaticMarkup(
            <PipelineStepper
                order={baseOrder({
                    status: 1,
                    is_outsourced: true,
                    outsource_status: 'at_vendor',
                    outsource_sent_at: '2026-12-16T11:00:00',
                })}
                variant="full"
            />
        );

        expect(html).not.toContain('Rp');
        expect(html).not.toContain('Total');
        expect(html).not.toContain('Harga');
        expect(html).not.toContain('Biaya');
        expect(html).not.toContain('Diskon');
        expect(html).toContain('Di makloon · 16 Des 2026');
    });
});
