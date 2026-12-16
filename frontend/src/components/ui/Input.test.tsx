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
});
