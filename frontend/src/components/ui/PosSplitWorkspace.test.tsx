import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';

import { PosSplitWorkspace } from './PosSplitWorkspace';

describe('PosSplitWorkspace', () => {
    it('renders labelled regions in customer, catalog, cart DOM order', () => {
        const html = renderToStaticMarkup(
            <PosSplitWorkspace
                customer={<p>CUSTOMER_MARKER</p>}
                catalog={<p>CATALOG_MARKER</p>}
                cart={<p>CART_MARKER</p>}
            />
        );

        expect(html).toContain('aria-label="Pelanggan"');
        expect(html).toContain('aria-label="Katalog dan kalkulator"');
        expect(html).toContain('aria-label="Keranjang"');
        expect(html.indexOf('CUSTOMER_MARKER')).toBeLessThan(html.indexOf('CATALOG_MARKER'));
        expect(html.indexOf('CATALOG_MARKER')).toBeLessThan(html.indexOf('CART_MARKER'));
    });

    it('uses the split grid, scrollable catalog, and overflow-hidden cart at xl', () => {
        const html = renderToStaticMarkup(
            <PosSplitWorkspace
                customer={<p>Pelanggan</p>}
                catalog={<p>Katalog</p>}
                cart={<p>Keranjang</p>}
            />
        );

        expect(html).toContain('xl:grid-cols-[minmax(0,1fr)_400px]');
        expect(html).toContain('2xl:grid-cols-[minmax(0,1fr)_440px]');
        expect(html).toContain('gap-4');
        expect(html).toContain('xl:overflow-y-auto');
        expect(html).toContain('xl:overflow-hidden');
        expect(html).toContain('xl:row-span-2');
        expect(html).toContain('xl:col-start-2');
    });

    it('honours custom region labels and never uses the 56px topbar offset', () => {
        const html = renderToStaticMarkup(
            <PosSplitWorkspace
                customer={<p>C</p>}
                catalog={<p>K</p>}
                cart={<p>J</p>}
                customerLabel="Pembeli"
                catalogLabel="Daftar item"
                cartLabel="Tinjauan"
            />
        );

        expect(html).toContain('aria-label="Pembeli"');
        expect(html).toContain('aria-label="Daftar item"');
        expect(html).toContain('aria-label="Tinjauan"');
        expect(html).not.toContain('100vh-56px');
        expect(html).not.toContain('100vh - 56px');
    });
});
