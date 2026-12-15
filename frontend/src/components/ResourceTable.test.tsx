import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import type { ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';

import type { Paginated } from '../api/types';
import { AuthProvider } from '../auth/AuthProvider';
import type { TableSort } from '../lib/sorting';
import { ResourceTable, type ResourceColumn } from './ResourceTable';

type Row = { id: string };

const columns: ResourceColumn<Row>[] = [
    { header: 'Prioritas', sortKey: 'priority', cell: () => null },
];

const envelope: Paginated<Row> = {
    data: [{ id: 'row-1' }],
    links: { first: null, last: null, prev: null, next: null },
    meta: { current_page: 1, last_page: 1, per_page: 20, total: 1 },
};

function renderTable(
    initialSort?: TableSort,
    cardActions?: ReactNode
): { html: string; queryClient: QueryClient } {
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    queryClient.setQueryData(
        ['unit', 'list', initialSort?.sort ?? '', initialSort?.direction ?? '', 1],
        envelope
    );

    const html = renderToStaticMarkup(
        <QueryClientProvider client={queryClient}>
            <AuthProvider>
                <ResourceTable
                    title="Unit"
                    queryKey={['unit', 'list']}
                    queryFn={async () => envelope}
                    columns={columns}
                    cardActions={cardActions}
                    initialSort={initialSort}
                />
            </AuthProvider>
        </QueryClientProvider>
    );

    return { html, queryClient };
}

describe('ResourceTable initialSort', () => {
    it('honours initialSort in the query key and header state', () => {
        const { html, queryClient } = renderTable({ sort: 'priority', direction: 'desc' });

        expect(queryClient.getQueryData(['unit', 'list', 'priority', 'desc', 1])).toEqual(envelope);
        expect(html).toMatch(/<th[^>]*aria-sort="descending"[^>]*><button[^>]*aria-label="Urutkan Prioritas"/);
    });

    it('leaves the default sort unset when initialSort is omitted', () => {
        const { html, queryClient } = renderTable();

        expect(queryClient.getQueryData(['unit', 'list', '', '', 1])).toEqual(envelope);
        expect(html).not.toContain('aria-sort="descending"');
    });
});

describe('ResourceTable cardActions layout', () => {
    it('stacks card actions below the heading on small screens and keeps them side by side from sm up', () => {
        const { html } = renderTable(undefined, <button type="button">Filter</button>);

        expect(html).toMatch(
            /<header[^>]*class="[^"]*flex-col[^"]*sm:flex-row[^"]*"/
        );
        expect(html).toMatch(
            /<div[^>]*class="[^"]*w-full[^"]*min-w-0[^"]*sm:ml-auto[^"]*sm:w-auto[^"]*"/
        );
    });
});
