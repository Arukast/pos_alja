import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';

import { PageBanner, type RoleTone } from './PageBanner';

const ALL_TONES: RoleTone[] = ['owner', 'manager', 'cashier', 'designer', 'production', 'neutral'];

function renderBanner(props: Parameters<typeof PageBanner>[0]): string {
    return renderToStaticMarkup(<PageBanner {...props} />);
}

describe('PageBanner compact unboxed header', () => {
    it('renders an unboxed header with a headline-md h1', () => {
        const html = renderBanner({ title: 'Judul banner', description: 'Deskripsi banner' });

        expect(html).toContain('<header class="min-w-0">');
        expect(html).toContain('<h1 class="text-headline-md text-on-surface">Judul banner</h1>');
    });

    it('renders the description with body-md on-surface-variant tokens', () => {
        const html = renderBanner({ title: 'Judul banner', description: 'Deskripsi banner' });

        expect(html).toContain(
            '<p class="text-body-md text-on-surface-variant mt-1 max-w-3xl">Deskripsi banner</p>'
        );
    });

    it('omits the description paragraph when description is omitted', () => {
        const html = renderBanner({ title: 'Judul banner' });

        expect(html).toContain('<h1 class="text-headline-md text-on-surface">Judul banner</h1>');
        expect(html).not.toContain('text-body-md');
        expect(html.match(/<p[\s>]/g)).toBeNull();
    });

    it('renders identical markup for every RoleTone and ignores deprecated tone', () => {
        const expected =
            '<header class="min-w-0"><h1 class="text-headline-md text-on-surface">Judul banner</h1>' +
            '<p class="text-body-md text-on-surface-variant mt-1 max-w-3xl">Deskripsi banner</p></header>';

        for (const tone of ALL_TONES) {
            expect(renderBanner({ title: 'Judul banner', description: 'Deskripsi banner', tone })).toBe(expected);
        }
    });

    it('ignores deprecated eyebrow and renders no tint, border, or CMYK decoration', () => {
        const html = renderBanner({
            eyebrow: 'KASIR',
            tone: 'owner',
            title: 'Judul banner',
            description: 'Deskripsi banner',
        });

        expect(html).not.toContain('KASIR');
        expect(html).not.toContain('Ruang Kerja');
        expect(html).not.toContain('bg-primary-container');
        expect(html).not.toContain('bg-info-container');
        expect(html).not.toContain('bg-secondary-container');
        expect(html).not.toContain('bg-surface-container');
        expect(html).not.toContain('bg-brand-reference-cyan');
        expect(html).not.toContain('rounded-panel');
        expect(html).not.toContain('text-headline-lg');
        expect(html).not.toContain('text-label-sm');
        expect(html).not.toContain('uppercase');
        expect(html).not.toContain('border');
    });
});
