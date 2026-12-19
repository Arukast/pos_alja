import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';

import { SearchInput } from './SearchInput';

describe('SearchInput', () => {
    it('registers the shortcut target and preserves label, placeholder, and value', () => {
        const html = renderToStaticMarkup(
            <SearchInput label="Cari pesanan" placeholder="Cari nomor invoice" value="INV-1" readOnly />
        );

        expect(html).toContain('data-shortcut-search="true"');
        expect(html).toContain('aria-keyshortcuts="/ Control+K"');
        expect(html).toContain('Cari pesanan');
        expect(html).toContain('placeholder="Cari nomor invoice"');
        expect(html).toContain('value="INV-1"');
    });

    it('renders the slash kbd with the shortcut accessible label', () => {
        const html = renderToStaticMarkup(<SearchInput label="Cari pesanan" />);

        expect(html).toContain('<kbd');
        expect(html).not.toContain('aria-label="Pintasan / atau Ctrl+K untuk fokus ke pencarian"');
        expect(html).toContain('title="Pintasan / atau Ctrl+K untuk fokus ke pencarian"');
        expect(html).toContain('<span class="sr-only">Pintasan / atau Ctrl+K untuk fokus ke pencarian</span>');
        expect(html).toContain('aria-hidden="true">/</span>');
    });

    it('shares the 20px label row with plain fields while the kbd stays h-5 and the control stays h-10', () => {
        const html = renderToStaticMarkup(<SearchInput label="Cari pesanan" />);

        expect(html).toContain('class="min-h-5 flex items-center gap-2 text-label-md text-on-surface"');
        expect(html).toContain(
            'inline-flex h-5 min-w-5 items-center justify-center rounded-control border border-outline bg-surface-container px-1.5 font-mono text-mono-sm leading-none text-on-surface-variant'
        );
        expect(html).toContain('aria-hidden="true">/</span>');
        expect(html).toContain('block h-10 w-full');
        expect(html).toContain('coarse:min-h-11');
    });

    it('keeps a caller-supplied label accessory alongside the kbd', () => {
        const html = renderToStaticMarkup(
            <SearchInput label="Cari pesanan" labelAccessory={<span>Opsional</span>} />
        );

        expect(html).toContain('Opsional');
        expect(html).toContain('aria-hidden="true">/</span>');
        expect(html).toContain('data-shortcut-search="true"');
    });
});
