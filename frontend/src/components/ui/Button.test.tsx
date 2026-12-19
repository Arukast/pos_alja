import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';

import { Button } from './Button';

describe('Button destructive variants', () => {
    it('danger renders a leading alert icon and keeps the label', () => {
        const html = renderToStaticMarkup(<Button variant="danger">Hapus</Button>);

        expect(html).toContain('<svg');
        expect(html).toContain('aria-hidden="true"');
        expect(html).toContain('Hapus');
        expect(html.indexOf('<svg')).toBeLessThan(html.indexOf('Hapus'));
        expect(html).toContain('bg-error');
        expect(html).toContain('text-on-error');
        expect(html).toContain('rounded-button');
        expect(html).toContain('min-h-10');
        expect(html).toContain('coarse:min-h-11');
    });

    it('danger-outline renders a leading alert icon and keeps the label', () => {
        const html = renderToStaticMarkup(<Button variant="danger-outline">Hapus</Button>);

        expect(html).toContain('<svg');
        expect(html).toContain('aria-hidden="true"');
        expect(html).toContain('Hapus');
        expect(html.indexOf('<svg')).toBeLessThan(html.indexOf('Hapus'));
        expect(html).toContain('border-error');
        expect(html).toContain('text-error');
    });

    it('primary renders no leading alert icon', () => {
        const html = renderToStaticMarkup(<Button variant="primary">Simpan</Button>);

        expect(html).not.toContain('<svg');
        expect(html).toContain('bg-primary');
        expect(html).toContain('text-on-primary');
        expect(html).toContain('hover:bg-primary-hover');
    });

    it('loading disables the button, sets aria-busy, and retains the label', () => {
        const html = renderToStaticMarkup(
            <Button variant="primary" loading>
                Menyimpan
            </Button>
        );

        expect(html).toContain('disabled=""');
        expect(html).toContain('aria-busy="true"');
        expect(html).toContain('Memuat');
        expect(html).toContain('Menyimpan');
    });
});
