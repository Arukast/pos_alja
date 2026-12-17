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
        expect(html).toContain('border-control-border');
        expect(html).toContain('bg-surface');
        expect(html).toContain('text-body-md');
    });

    it('omits end-adornment padding when no adornment is given', () => {
        const html = renderToStaticMarkup(<Input label="Nama" />);

        expect(html).not.toContain('pr-11');
        expect(html).toContain('coarse:min-h-11');
    });

    it('keeps the default label class and markup without a label accessory', () => {
        const html = renderToStaticMarkup(<Input label="Nama" required />);

        expect(html).toContain('class="block text-label-md text-on-surface"');
        expect(html).not.toContain('flex items-center gap-2');
    });

    it('renders the label accessory after the label and required asterisk in a flex row', () => {
        const html = renderToStaticMarkup(
            <Input label="Kode" required labelAccessory={<span>Opsional</span>} />
        );

        expect(html).toContain('flex items-center gap-2');
        expect(html).toContain('text-label-md text-on-surface');
        expect(html).not.toContain('class="block text-label-md text-on-surface"');
        expect(html.indexOf('Kode')).toBeLessThan(html.indexOf('*'));
        expect(html.indexOf('*')).toBeLessThan(html.indexOf('Opsional'));
        expect(html).toContain('Opsional');
    });
});
