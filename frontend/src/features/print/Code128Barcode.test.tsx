import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';

import { encodeCode128B } from '../../lib/code128';
import { Code128Barcode } from './Code128Barcode';

describe('Code128Barcode', () => {
    it('renders INV-001 rect runs summing to the 1-module count', () => {
        const html = renderToStaticMarkup(<Code128Barcode value="INV-001" className="barcode-h-10mm" />);
        const encoded = encodeCode128B('INV-001');

        expect(encoded).not.toBeNull();
        expect(html).toContain('role="img"');
        expect(html).toContain('aria-label="Barcode INV-001"');
        expect(html).toContain('data-testid="receipt-barcode"');
        expect(html).toContain('shape-rendering="crispEdges"');
        expect(html).toContain('preserveAspectRatio="none"');
        expect(html).toContain('viewBox="0 0 152 40"');
        expect(html).toContain('fill="#000"');
        expect(html).toContain('height="40"');
        expect(html).toContain('barcode-h-10mm');

        const rectWidths = [...html.matchAll(/<rect[^>]*width="(\d+)"/g)].map((match) =>
            Number(match[1]),
        );
        const expectedOnes = encoded?.modules.split('').filter((module) => module === '1').length ?? 0;
        expect(rectWidths.length).toBeGreaterThan(0);
        expect(rectWidths.reduce((sum, width) => sum + width, 0)).toBe(expectedOnes);
    });

    it.each(['', 'INV-€01'])('renders nothing for unsupported value %j', (value) => {
        expect(renderToStaticMarkup(<Code128Barcode value={value} />)).toBe('');
    });
});
