import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';

vi.mock('../../auth/useAuth', () => ({
    useAuth: () => ({ user: { role: 'owner' } }),
}));

import { nextSort } from '../../lib/sorting';
import { CategoriesPage } from './CategoriesPage';

function renderCategories(prefix: 'owner' | 'manager' = 'owner'): string {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    client.setQueryData([prefix, 'categories', '', '', 1], {
        data: [{ id: 'c1', name: 'Banner', description: 'Spanduk', is_active: true, products_count: 3 }],
    });

    return renderToStaticMarkup(
        <QueryClientProvider client={client}>
            <CategoriesPage eyebrow="Administrasi" queryKeyPrefix={prefix} />
        </QueryClientProvider>
    );
}

describe('CategoriesPage sorting', () => {
    it('test_next_sort_for_nama_starts_ascending_then_descending', () => {
        const firstClick = nextSort(null, 'name');
        expect(firstClick).toEqual({ sort: 'name', direction: 'asc' });
        expect(nextSort(firstClick, 'name')).toEqual({ sort: 'name', direction: 'desc' });
    });

    it('test_static_markup_offers_sort_buttons_only_on_name_description_and_status', () => {
        const html = renderCategories();

        expect(html).toContain('Banner');
        expect(html).toMatch(/<button[^>]*aria-label="Urutkan Nama"/);
        expect(html).toMatch(/<button[^>]*aria-label="Urutkan Deskripsi"/);
        expect(html).toMatch(/<button[^>]*aria-label="Urutkan Status"/);
        expect(html).not.toContain('Urutkan Produk');
        expect(html).not.toContain('Urutkan Aksi');
        expect(html).toMatch(/>Produk<\/th>/);
        expect(html).toMatch(/>Aksi<\/th>/);
        expect(html.match(/aria-sort=/g)).toHaveLength(3);

        expect(renderCategories('manager')).toMatch(/<button[^>]*aria-label="Urutkan Nama"/);
    });
});
