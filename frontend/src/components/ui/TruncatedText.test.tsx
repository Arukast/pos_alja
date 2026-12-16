import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';

import { TruncatedText } from './TruncatedText';

describe('TruncatedText', () => {
    it('renders the full text in the DOM with title and truncation classes', () => {
        const text = 'Spanduk 3 x 1 meter bahan flexi finishing mata ayam di semua sisi';
        const html = renderToStaticMarkup(<TruncatedText text={text} />);

        expect(html).toContain(text);
        expect(html).toContain(`title="${text}"`);
        expect(html).toContain('block min-w-0 overflow-hidden text-ellipsis whitespace-nowrap');
        expect(html).toMatch(/^<span[^>]*>/);
    });

    it('renders a paragraph when as="p" and merges className', () => {
        const html = renderToStaticMarkup(
            <TruncatedText text="Nama berkas sangat panjang.png" as="p" className="text-on-surface-variant" />
        );

        expect(html).toMatch(/^<p[^>]*>/);
        expect(html).toContain('Nama berkas sangat panjang.png');
        expect(html).toContain('title="Nama berkas sangat panjang.png"');
        expect(html).toContain('text-on-surface-variant');
        expect(html).toContain('overflow-hidden');
        expect(html).toContain('text-ellipsis');
    });

    it('renders a div when as="div"', () => {
        const html = renderToStaticMarkup(<TruncatedText text="INV deskripsi pekerjaan" as="div" />);

        expect(html).toMatch(/^<div[^>]*>/);
        expect(html).toContain('INV deskripsi pekerjaan');
    });
});
