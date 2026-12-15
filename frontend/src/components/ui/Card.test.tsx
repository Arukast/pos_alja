import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';

import { CardHeader } from './Card';

describe('CardHeader', () => {
    it('stacks content on phones and switches to a row from sm', () => {
        const html = renderToStaticMarkup(
            <CardHeader>
                <h2>Judul</h2>
                <div>Aksi</div>
            </CardHeader>
        );

        expect(html).toContain('flex-col');
        expect(html).toContain('gap-3');
        expect(html).toContain('sm:flex-row');
        expect(html).toContain('sm:items-start');
        expect(html).toContain('sm:justify-between');
    });
});
