import { QueryClient, QueryClientProvider, onlineManager } from '@tanstack/react-query';
import { Copy, Eye, Trash2 } from 'lucide-react';
import { isValidElement, type ReactNode } from 'react';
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
    second: Partial<Parameters<typeof ResourceTable>[0]> | ReactNode = {}
): { html: string; queryClient: QueryClient } {
    const isProps =
        second === null || (typeof second === 'object' && !isValidElement(second));
    const props = isProps
        ? (second as Partial<Parameters<typeof ResourceTable>[0]> | null) ?? {}
        : {};
    const cardActions = isProps ? undefined : (second as ReactNode);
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

describe('ResourceTable merged sub-header sorts', () => {
    const mergedColumns: ResourceColumn<Row>[] = [
        { header: 'Jml', sortKey: 'quantity', subHeader: { label: 'Area', sortKey: 'area' }, cell: () => null },
        { header: 'Tenggat', subHeader: { label: 'Diterima', sortKey: 'ordered_at' }, cell: () => null },
    ];

    it('renders primary and secondary sortable buttons in one header cell with aria-sort for the active sort', () => {
        const { html } = renderTable({ sort: 'area', direction: 'asc' }, { columns: mergedColumns });

        expect(html).toContain('flex flex-col gap-1');
        expect(html).toContain('aria-label="Urutkan Jml"');
        expect(html).toContain('aria-label="Urutkan Area"');
        expect(html).toContain('aria-label="Urutkan Diterima"');
        expect(html).toMatch(/<th[^>]*aria-sort="ascending"[^>]*>(?:(?!<\/th>).)*Urutkan Area/);
        expect(html).not.toContain('>Area</th>');
        expect(html).not.toContain('>Diterima</th>');
    });

    it('reflects a sub-header-only sort on the merged header cell', () => {
        const { html } = renderTable({ sort: 'ordered_at', direction: 'desc' }, { columns: mergedColumns });

        expect(html).toMatch(/<th[^>]*aria-sort="descending"[^>]*>(?:(?!<\/th>).)*Urutkan Diterima/);
        expect(html).toContain('>Tenggat<');
    });
});

describe('ResourceTable density', () => {
    it('defaults to comfortable density classes on cells', () => {
        const { html } = renderTable();

        expect(html).toContain('h-[52px] px-4 py-3');
        expect(html).toMatch(/<th[^>]*class="[^"]*px-4 py-3/);
        expect(html).not.toContain('h-10 px-3 py-2');
    });

    it('forwards compact density to the rendered table cells', () => {
        const { html } = renderTable(undefined, { density: 'compact' });

        expect(html).toContain('h-10 px-3 py-2');
        expect(html).toMatch(/<th[^>]*class="[^"]*px-3 py-2/);
        expect(html).not.toContain('h-[52px]');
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

    it('uses semantic banner and expanded-row tokens without legacy shadows', () => {
        const { html } = renderTable(undefined, {
            actions: () => [{ key: 'detail', label: 'Detail', icon: Eye }],
            expandedRow: () => <p>Rincian baris</p>,
        });

        expect(html).toContain('bg-surface-container');
        expect(html).toContain('text-on-surface-variant');
        expect(html).toContain('<h1 class="text-headline-md text-on-surface">');
        expect(html).not.toContain('bg-brand-reference-cyan');
        expect(html).not.toContain('bg-info-container');
        expect(html).toContain('border-outline-variant');
        expect(html).toContain('bg-surface');
        expect(html).not.toContain('shadow-[');
        expect(html).not.toContain('bg-tint-');
        expect(html).not.toContain('dark:');
        expect(html).not.toContain('blur-2xl');
    });

    it('pins the Aksi column sticky right so primary actions stay reachable when the table scrolls', () => {
        const { html } = renderTable(undefined, {
            actions: () => [{ key: 'detail', label: 'Detail', icon: Eye }],
        });

        expect(html).toContain('sticky right-0 z-20');
        expect(html).toContain('sticky right-0 z-10');
        expect(html).toContain('>Aksi</th>');
        expect(html).toMatch(/<th[^>]*class="[^"]*sticky right-0 z-20[^"]*w-px[^"]*whitespace-nowrap[^"]*text-right[^"]*"[^>]*>Aksi<\/th>/);
        expect(html).toMatch(/<td[^>]*class="[^"]*sticky right-0 z-10[^"]*w-px[^"]*whitespace-nowrap[^"]*text-right[^"]*"/);
        expect(html).toContain('flex flex-nowrap items-center justify-end gap-2');
        expect(html).not.toContain('flex flex-wrap items-center gap-2');
    });

    it('pins Aksi left of a fixed-width sticky Rincian column when expanded rows exist', () => {
        const { html } = renderTable(undefined, {
            actions: () => [{ key: 'detail', label: 'Detail', icon: Eye }],
            expandedRow: () => <p>Rincian baris</p>,
        });

        expect(html).toContain('sticky right-16');
        expect(html).toContain('sticky right-0');
        expect(html).toContain('w-16');
        expect(html).toContain('aria-label="Tampilkan rincian"');
    });

    it('lets card header actions fill the available width on phones', () => {
        const { html } = renderTable(undefined, {
            cardActions: <button type="button">Aksi</button>,
            heading: 'Daftar Unit',
        });

        expect(html).toMatch(/<header[^>]*class="[^"]*flex-col[^"]*sm:flex-row/);
        expect(html).toContain('w-full min-w-0 sm:ml-auto sm:w-auto sm:flex-1');
    });

    it('aligns card actions to items-end', () => {
        const { html } = renderTable(undefined, {
            cardActions: <button type="button">Aksi</button>,
            heading: 'Daftar Unit',
        });

        expect(html).toMatch(
            /<div[^>]*class="[^"]*w-full[^"]*min-w-0[^"]*sm:ml-auto[^"]*sm:w-auto[^"]*sm:flex-1[^"]*flex-wrap[^"]*items-end[^"]*gap-2/
        );
        expect(html).not.toContain('items-center gap-2');
    });

    it('omits the internal banner when hideBanner is set while title still labels the table and card', () => {
        const { html } = renderTable(undefined, {
            hideBanner: true,
            cardActions: <button type="button">Aksi</button>,
            afterBanner: <p>Ringkasan pembelian</p>,
        });

        expect(html).not.toContain('<h1');
        expect(html).not.toContain('text-headline-md');
        expect(html).toContain('Ringkasan pembelian');
        expect(html).toMatch(/<table[^>]*aria-label="Unit"/);
        expect(html).toContain('>Daftar Unit</h2>');
    });

    it('renders descriptor actions in both the sticky cell and the mobile fallback with rowLabel on the trigger', () => {
        const { html } = renderTable(undefined, {
            actions: () => [
                { key: 'salin', label: 'Salin', icon: Copy },
                { key: 'hapus', label: 'Hapus', icon: Trash2, destructive: true },
            ],
            rowLabel: (row: Row) => `Unit ${row.id}`,
        });

        expect(html.match(/aria-label="Salin"/g)).toHaveLength(2);
        expect(html.match(/aria-label="Aksi lainnya untuk Unit row-1"/g)).toHaveLength(2);
        expect(html).toContain('sticky right-0 z-20');
        expect(html).toContain('sticky right-0 z-10');
        expect(html).not.toContain('>Hapus</button>');
    });
});

describe('ResourceTable paused queries', () => {
    function renderPausedTable(withData: boolean): string {
        const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });

        if (withData) {
            queryClient.setQueryData(['unit', 'list', '', '', 1], envelope);
        }

        onlineManager.setOnline(false);
        const html = renderToStaticMarkup(
            <QueryClientProvider client={queryClient}>
                <AuthProvider>
                    <ResourceTable
                        title="Unit"
                        queryKey={['unit', 'list']}
                        queryFn={async () => envelope}
                        columns={columns}
                    />
                </AuthProvider>
            </QueryClientProvider>
        );
        onlineManager.setOnline(true);

        return html;
    }

    it('renders the error state with retry for a paused query without data', () => {
        const html = renderPausedTable(false);

        expect(html).toContain('Data gagal dimuat');
        expect(html).toContain('Coba lagi');
        expect(html).not.toContain('Belum ada data.');
    });

    it('keeps rendering cached rows for a paused query with data', () => {
        const html = renderPausedTable(true);

        expect(html).toContain('<table');
        expect(html).not.toContain('Data gagal dimuat');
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
