import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';

vi.mock('../../auth/useAuth', () => ({
    useAuth: () => ({ user: { role: 'owner' } }),
}));

import { nextSort } from '../../lib/sorting';
import { CategoriesPage, categoryColumns } from './CategoriesPage';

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
    it('test_column_sort_keys_are_exactly_name_description_and_is_active', () => {
        expect(categoryColumns(false).map((column) => column.sortKey ?? null)).toEqual([
            'name',
            'description',
            null,
            'is_active',
            null,
        ]);
        expect(categoryColumns(true).map((column) => column.sortKey ?? null)).toEqual([
            'name',
            'description',
            null,
            'is_active',
        ]);
    });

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
        expect(categoryColumns(false).at(-1)?.className).toContain('sticky right-0');
        expect(categoryColumns(false).at(-1)?.className).toContain('w-px');
        expect(categoryColumns(false).at(-1)?.className).toContain('whitespace-nowrap');
        expect(categoryColumns(false).at(-1)?.className).toContain('text-right');
        expect(html.match(/aria-sort=/g)).toHaveLength(3);

        expect(renderCategories('manager')).toMatch(/<button[^>]*aria-label="Urutkan Nama"/);
    });

    it('test_untouched_page_reads_unsorted_key_without_active_aria_sort', () => {
        const html = renderCategories();

        expect(html).toContain('Banner');
        expect(html.match(/aria-sort=/g)).toHaveLength(3);
        expect(html.match(/aria-sort="none"/g)).toHaveLength(3);
        expect(html).not.toMatch(/aria-sort="ascending"/);
        expect(html).not.toMatch(/aria-sort="descending"/);
    });

    it('subscribes to the unsorted five-slot query key', () => {
        const unsortedKey = ['owner', 'categories', '', '', 1] as const;
        const sortedKey = ['owner', 'categories', 'name', 'asc', 1] as const;

        const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
        client.setQueryData(unsortedKey, {
            data: [{ id: 'c1', name: 'Default order', description: null, is_active: true, products_count: 1 }],
        });
        client.setQueryData(sortedKey, {
            data: [{ id: 'c2', name: 'Sorted order', description: null, is_active: true, products_count: 2 }],
        });

        const buildSpy = vi.spyOn(client.getQueryCache(), 'build');

        const html = renderToStaticMarkup(
            <QueryClientProvider client={client}>
                <CategoriesPage eyebrow="Administrasi" queryKeyPrefix="owner" />
            </QueryClientProvider>
        );

        expect(html).toContain('Default order');
        expect(html).not.toContain('Sorted order');
        expect(buildSpy).toHaveBeenCalledWith(
            client,
            expect.objectContaining({ queryKey: [...unsortedKey] })
        );
    });
});
