import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';

import { Textarea } from './Textarea';

describe('Textarea label row', () => {
    it('uses the shared 20px label row and keeps the existing control sizing', () => {
        const html = renderToStaticMarkup(<Textarea label="Catatan" />);

        expect(html).toContain('class="min-h-5 flex items-center text-label-md text-on-surface"');
        expect(html).toContain('min-h-24 w-full');
        expect(html).toContain('Catatan');
    });

    it('announces the error to assistive technology', () => {
        const html = renderToStaticMarkup(<Textarea label="Catatan" error="Wajib diisi." />);

        expect(html).toContain('role="alert"');
        expect(html).toContain('Wajib diisi.');
    });
});
