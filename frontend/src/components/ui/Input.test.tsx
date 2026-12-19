import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';

import { Input } from './Input';

describe('Input validation message', () => {
    it('announces the error to assistive technology', () => {
        const html = renderToStaticMarkup(<Input label="Uang diterima" error="Wajib diisi." />);

        expect(html).toContain('role="alert"');
        expect(html).toContain('Wajib diisi.');
    });

    it('renders the end adornment and reserves right padding for it', () => {
        const html = renderToStaticMarkup(
            <Input
                label="Kata Sandi"
                type="password"
                endAdornment={<button type="button">Tampilkan</button>}
            />
        );

        expect(html).toContain('Tampilkan');
        expect(html).toContain('pr-11');
        expect(html).toContain('class="absolute inset-y-0 right-0 flex items-center justify-center"');
        expect(html).not.toMatch(/absolute inset-y-0 right-0 flex items-center justify-center[^"]*(?:h-full|bg-surface-container)/);
        expect(html).toContain('border-control-border');
        expect(html).toContain('bg-surface');
        expect(html).toContain('text-body-md');
    });

    it('omits end-adornment padding when no adornment is given', () => {
        const html = renderToStaticMarkup(<Input label="Nama" />);

        expect(html).not.toContain('pr-11');
        expect(html).toContain('block h-10 w-full');
        expect(html).toContain('coarse:min-h-11');
    });

    it('uses the shared 20px label row without a label accessory', () => {
        const html = renderToStaticMarkup(<Input label="Nama" required />);

        expect(html).toContain('class="min-h-5 flex items-center text-label-md text-on-surface"');
        expect(html).not.toContain('items-center gap-2');
        expect(html).not.toContain('class="block text-label-md text-on-surface"');
    });

    it('renders the label accessory after the label and required asterisk in a flex row', () => {
        const html = renderToStaticMarkup(
            <Input label="Kode" required labelAccessory={<span>Opsional</span>} />
        );

        expect(html).toContain('class="min-h-5 flex items-center gap-2 text-label-md text-on-surface"');
        expect(html).not.toContain('class="block text-label-md text-on-surface"');
        expect(html.indexOf('Kode')).toBeLessThan(html.indexOf('*'));
        expect(html.indexOf('*')).toBeLessThan(html.indexOf('Opsional'));
        expect(html).toContain('Opsional');
    });
});
