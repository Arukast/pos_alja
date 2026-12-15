import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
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
    props: Partial<Parameters<typeof ResourceTable>[0]> = {}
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
                    initialSort={initialSort}
                    {...props}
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

describe('ResourceTable responsive layout', () => {
    it('renders afterBanner content between the banner and the table card', () => {
        const { html } = renderTable(undefined, {
            afterBanner: <p>Ringkasan pembelian</p>,
        });

        const bannerEnd = html.indexOf('</header>');
        const summaryIndex = html.indexOf('Ringkasan pembelian');
        const cardStart = html.indexOf('<section');

        expect(bannerEnd).toBeGreaterThan(-1);
        expect(summaryIndex).toBeGreaterThan(bannerEnd);
        expect(cardStart).toBeGreaterThan(summaryIndex);
    });

    it('lets card header actions fill the available width on phones', () => {
        const { html } = renderTable(undefined, {
            cardActions: <button type="button">Aksi</button>,
            heading: 'Daftar Unit',
        });

        expect(html).toMatch(/<header[^>]*class="[^"]*flex-col[^"]*sm:flex-row/);
        expect(html).toContain('w-full min-w-0 sm:ml-auto sm:w-auto sm:flex-1');
    });
});
