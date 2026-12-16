import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';

import { Badge } from './Badge';

describe('Badge tones', () => {
    it('danger renders a leading alert icon instead of the dot', () => {
        const html = renderToStaticMarkup(<Badge tone="danger">Gagal</Badge>);

        expect(html).toContain('bg-error-container');
        expect(html).toContain('text-on-error-container');
        expect(html).toContain('<svg');
        expect(html).toContain('aria-hidden="true"');
        expect(html).not.toContain('h-1.5 w-1.5');
        expect(html).toContain('Gagal');
    });

    it('secondary uses the secondary container tokens and keeps the dot', () => {
        const html = renderToStaticMarkup(<Badge tone="secondary">Desainer</Badge>);

        expect(html).toContain('bg-secondary-container');
        expect(html).toContain('text-on-secondary-container');
        expect(html).toContain('h-1.5 w-1.5');
        expect(html).toContain('Desainer');
    });

    it('neutral keeps the dot and uses draft container tokens', () => {
        const html = renderToStaticMarkup(<Badge tone="neutral">Draf</Badge>);

        expect(html).toContain('bg-draft-container');
        expect(html).toContain('text-on-draft-container');
        expect(html).toContain('h-1.5 w-1.5');
    });
});
