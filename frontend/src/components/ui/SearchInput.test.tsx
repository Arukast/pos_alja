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

    it('keeps a caller-supplied label accessory alongside the kbd', () => {
        const html = renderToStaticMarkup(
            <SearchInput label="Cari pesanan" labelAccessory={<span>Opsional</span>} />
        );

        expect(html).toContain('Opsional');
        expect(html).toContain('aria-hidden="true">/</span>');
        expect(html).toContain('data-shortcut-search="true"');
    });
});
