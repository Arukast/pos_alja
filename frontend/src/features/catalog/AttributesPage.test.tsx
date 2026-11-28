import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';

vi.mock('../../auth/useAuth', () => ({
    useAuth: () => ({ user: { role: 'owner' } }),
}));

import { api } from '../../api/queries';
import { attributePayload } from './attributePayload';
import {
    attributeColumns,
    attributeTypeColumns,
    AttributesPage,
    fetchAttributeTypes,
} from './AttributesPage';

function renderAttributes(prefix: 'owner' | 'manager'): string {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    client.setQueryData(['materials', 'all-options'], [
        { id: 'm-1', name: 'Mata Ayam', unit: 'pcs' },
    ]);
    client.setQueryData(['attribute-types'], { data: [] });
    client.setQueryData([prefix, 'attributes'], {
        data: [],
        links: { first: null, last: null, prev: null, next: null },
        meta: { current_page: 1, last_page: 1, per_page: 15, total: 0 },
    });

    return renderToStaticMarkup(
        <QueryClientProvider client={client}>
            <AttributesPage eyebrow="Administrasi" queryKeyPrefix={prefix} />
        </QueryClientProvider>
    );
}

function renderSortedAttributes(prefix: 'owner' | 'manager') {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    const listKey = [prefix, 'attributes', '', '', 1];
    client.setQueryData(listKey, {
        data: [],
        links: { first: null, last: null, prev: null, next: null },
        meta: { current_page: 1, last_page: 1, per_page: 15, total: 0 },
    });
    client.setQueryData(['attribute-types'], { data: [] });
    const buildSpy = vi.spyOn(client.getQueryCache(), 'build');

    const html = renderToStaticMarkup(
        <QueryClientProvider client={client}>
            <AttributesPage eyebrow="Administrasi" queryKeyPrefix={prefix} />
        </QueryClientProvider>
    );

    return { html, listKey, buildSpy };
}

describe('AttributesPage material link', () => {
    it('renders the Bahan select with Tanpa bahan for owner and manager', () => {
        const owner = renderAttributes('owner');

        expect(owner).toContain('Bahan');
        expect(owner).toContain('Tanpa bahan');
        expect(owner).toMatch(/<option value="m-1"/);

        expect(renderAttributes('manager')).toContain('Tanpa bahan');
    });

    it('emits material_id in the shared create/update payload, explicit null when empty', () => {
        const values = {
            name: 'Laminating',
            type: 'finishing',
            price: 1500,
            cost: 700,
            is_active: true,
            material_id: 'm-1',
        };

        expect(attributePayload(values)).toMatchObject({ material_id: 'm-1' });
        expect(attributePayload({ ...values, material_id: '' })).toMatchObject({ material_id: null });
    });
});

describe('AttributesPage sorting', () => {
    it('pins column sort keys to the backend allow-lists', () => {
        expect(attributeColumns([]).map((column) => column.sortKey ?? null)).toEqual([
            'name',
            null,
            null,
            null,
            'price',
            'cost',
            'is_active',
        ]);
        expect(attributeTypeColumns.map((column) => column.sortKey ?? null)).toEqual([
            'name',
            'slug',
            'sort_order',
            'is_active',
        ]);
    });

    it('forwards page, sort and direction from the attribute types queryFn', async () => {
        const attributeTypesSpy = vi.spyOn(api, 'attributeTypes').mockResolvedValue({ data: [] });

        try {
            await fetchAttributeTypes({ page: 2, sort: 'slug', direction: 'desc' });

            expect(attributeTypesSpy).toHaveBeenCalledTimes(1);
            expect(attributeTypesSpy.mock.calls[0][0]).toEqual({
                page: 2,
                sort: 'slug',
                direction: 'desc',
            });
        } finally {
            attributeTypesSpy.mockRestore();
        }
    });

    it('offers sort buttons only on approved attribute columns for owner and manager', () => {
        for (const prefix of ['owner', 'manager'] as const) {
            const { html } = renderSortedAttributes(prefix);

            expect(html).toMatch(/<button[^>]*aria-label="Urutkan Nama"/);
            expect(html).toMatch(/<button[^>]*aria-label="Urutkan Harga"/);
            expect(html).toMatch(/<button[^>]*aria-label="Urutkan Biaya"/);
            expect(html).toMatch(/<button[^>]*aria-label="Urutkan Status"/);
            expect(html).not.toContain('Urutkan Tipe');
            expect(html).not.toContain('Urutkan Cabang');
            expect(html).not.toContain('Urutkan Bahan');
            expect(html).not.toContain('Urutkan Aksi');
            expect(html).toMatch(/>Tipe<\/th>/);
            expect(html).toMatch(/>Cabang<\/th>/);
            expect(html).toMatch(/>Bahan<\/th>/);
            expect(html.match(/aria-sort=/g)).toHaveLength(4);
            expect(html.match(/aria-sort="none"/g)).toHaveLength(4);
        }
    });

    it('forwards table query params from the attributes list queryFn', async () => {
        const attributesSpy = vi.spyOn(api, 'attributes').mockResolvedValue({ data: [] });

        try {
            const { listKey, buildSpy } = renderSortedAttributes('owner');
            const built = buildSpy.mock.calls
                .map(([, options]) => options as unknown as {
                    queryKey: readonly unknown[];
                    queryFn?: () => Promise<unknown>;
                })
                .find((entry) => JSON.stringify(entry.queryKey) === JSON.stringify(listKey));

            expect(built?.queryFn).toBeTypeOf('function');
            await built?.queryFn?.();

            expect(attributesSpy).toHaveBeenCalledTimes(1);
            expect(Object.keys(attributesSpy.mock.calls[0][0]!).sort()).toEqual(['direction', 'page', 'sort']);
        } finally {
            attributesSpy.mockRestore();
        }
    });
});
