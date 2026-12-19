import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';

import { AreaBadge, formatArea } from './AreaBadge';

describe('formatArea', () => {
    it('formats whole and fractional areas with id-ID commas', () => {
        expect(formatArea(6)).toBe('6 m²');
        expect(formatArea(0.96)).toBe('0,96 m²');
        expect(formatArea('2.5')).toBe('2,5 m²');
    });

    it('falls back to a dash for missing or invalid values', () => {
        expect(formatArea(null)).toBe('-');
        expect(formatArea('bukan angka')).toBe('-');
        expect(formatArea(Number.NaN)).toBe('-');
    });
});

describe('AreaBadge', () => {
    it('renders the server badge as solid and authoritative', () => {
        const html = renderToStaticMarkup(<AreaBadge value={6} source="server" />);

        expect(html).toContain('data-area-source="server"');
        expect(html).toContain('aria-label="Luas area: 6 m²"');
        expect(html).toContain('border-outline-variant');
        expect(html).toContain('bg-surface-container');
        expect(html).toContain('text-on-surface');
        expect(html).not.toContain('border-dashed');
        expect(html).not.toContain('title="Pratinjau luas lokal"');
        expect(html).toContain('>6 m²</output>');
    });

    it('renders the local badge as a dashed preview', () => {
        const html = renderToStaticMarkup(<AreaBadge value={0.96} source="local" />);

        expect(html).toContain('data-area-source="local"');
        expect(html).toContain('aria-label="Luas area (perkiraan lokal): 0,96 m²"');
        expect(html).toContain('title="Pratinjau luas lokal"');
        expect(html).toContain('border-dashed');
        expect(html).toContain('border-outline');
        expect(html).toContain('text-on-surface-variant');
        expect(html).toContain('>0,96 m²</output>');
    });

    it('shows a dash for a null local value', () => {
        const html = renderToStaticMarkup(<AreaBadge value={null} source="local" />);

        expect(html).toContain('>-</output>');
        expect(html).toContain('aria-label="Luas area (perkiraan lokal): -"');
    });
});
