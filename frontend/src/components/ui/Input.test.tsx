import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';

import { Input } from './Input';

describe('Input validation message', () => {
    it('announces the error to assistive technology', () => {
        const html = renderToStaticMarkup(<Input label="Uang diterima" error="Wajib diisi." />);

        expect(html).toContain('role="alert"');
        expect(html).toContain('Wajib diisi.');
    });
});
