import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';

import { Pagination } from './Pagination';

const render = (props: Partial<Parameters<typeof Pagination>[0]> = {}): string => renderToStaticMarkup(
    <Pagination page={2} lastPage={5} total={42} perPage={10} onPageChange={vi.fn()} {...props} />
);

describe('Pagination', () => {
    it('renders arrows, numbers, and summary', () => {
        const html = render();

        expect(html).toContain('aria-label="Halaman sebelumnya"');
        expect(html).toContain('aria-label="Halaman berikutnya"');
        expect(html).toContain('Menampilkan 11–20 dari 42');
        expect(html).toContain('>1<');
        expect(html).toContain('>5<');
        expect(render({ total: undefined })).toContain('Halaman 2 dari 5');
    });

    it('omits the summary when showSummary is false', () => {
        const html = render({ showSummary: false });

        expect(html).toContain('aria-label="Paginasi"');
        expect(html).toContain('aria-label="Halaman berikutnya"');
        expect(html).not.toContain('Menampilkan');
        expect(html).not.toContain('Halaman 2 dari 5');
        expect(render()).toContain('Menampilkan 11–20 dari 42');
    });

    it('renders a gap with an accessible page-jump label for many pages', () => {
        const html = render({ page: 150, lastPage: 313, total: undefined });

        expect(html.match(/aria-label="Lompat ke halaman"/g)).toHaveLength(2);
        expect(html).toContain('>149<');
        expect(html).toContain('>151<');
        expect(html).toContain('>313<');
    });

    it('renders nothing for an empty result or a single page', () => {
        expect(render({ total: 0 })).toBe('');
        expect(render({ total: undefined, lastPage: 1 })).toBe('');
    });
});
