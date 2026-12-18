import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';

import { Select } from './Select';

describe('Select label row', () => {
    it('uses the shared 20px label row and keeps the 40px control', () => {
        const html = renderToStaticMarkup(
            <Select label="Cabang" required>
                <option value="all">Semua cabang</option>
            </Select>
        );

        expect(html).toContain('class="min-h-5 flex items-center text-label-md text-on-surface"');
        expect(html).toContain('block h-10 w-full');
        expect(html).toContain('coarse:min-h-11');
        expect(html.indexOf('Cabang')).toBeLessThan(html.indexOf('*'));
    });

    it('announces the error to assistive technology', () => {
        const html = renderToStaticMarkup(
            <Select label="Cabang" error="Wajib dipilih.">
                <option value="all">Semua cabang</option>
            </Select>
        );

        expect(html).toContain('role="alert"');
        expect(html).toContain('Wajib dipilih.');
    });
});
