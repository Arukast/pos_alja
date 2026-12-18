import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';

import { FilterBar, FilterCheck, FilterGrid } from './FilterBar';

describe('FilterBar', () => {
    it('renders children in a bottom-aligned wrapping row', () => {
        const html = renderToStaticMarkup(
            <FilterBar>
                <span>Kolom satu</span>
            </FilterBar>
        );

        expect(html).toContain(
            'class="flex w-full min-w-0 flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-end"'
        );
        expect(html).toContain('Kolom satu');
    });

    it('renders actions in a bottom-aligned group pushed to the end of the row', () => {
        const html = renderToStaticMarkup(
            <FilterBar actions={<button type="button">Terapkan</button>}>
                <span>Kolom satu</span>
            </FilterBar>
        );

        expect(html).toContain('class="flex flex-wrap items-end gap-2 sm:ml-auto"');
        expect(html.indexOf('Kolom satu')).toBeLessThan(html.indexOf('Terapkan'));
    });

    it('merges a caller className onto the row', () => {
        const html = renderToStaticMarkup(
            <FilterBar className="custom-filter-row">
                <span>Kolom satu</span>
            </FilterBar>
        );

        expect(html).toContain(
            'class="flex w-full min-w-0 flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-end custom-filter-row"'
        );
    });
});

describe('FilterGrid', () => {
    it('keeps bottom alignment and merges caller column classes', () => {
        const html = renderToStaticMarkup(
            <FilterGrid className="sm:grid-cols-2 lg:grid-cols-4">
                <span>Kolom satu</span>
            </FilterGrid>
        );

        expect(html).toContain('class="grid w-full min-w-0 items-end gap-3 sm:grid-cols-2 lg:grid-cols-4"');
        expect(html).toContain('Kolom satu');
    });

    it('renders actions in a bottom-aligned group pushed to the end', () => {
        const html = renderToStaticMarkup(
            <FilterGrid actions={<button type="button">Terapkan</button>}>
                <span>Kolom satu</span>
            </FilterGrid>
        );

        expect(html).toContain('class="flex flex-wrap items-end gap-2 sm:ml-auto"');
        expect(html.indexOf('Kolom satu')).toBeLessThan(html.indexOf('Terapkan'));
    });
});

describe('FilterCheck', () => {
    it('wraps filter checkboxes in a 40px bottom-alignable box', () => {
        const html = renderToStaticMarkup(
            <FilterCheck>
                <span>Selesai</span>
            </FilterCheck>
        );

        expect(html).toContain('class="flex h-10 min-w-0 items-center coarse:min-h-11"');
        expect(html).not.toContain('sm:pb-1');
        expect(html).toContain('Selesai');
    });

    it('merges a caller className onto the wrapper', () => {
        const html = renderToStaticMarkup(
            <FilterCheck className="custom-filter-check">
                <span>Selesai</span>
            </FilterCheck>
        );

        expect(html).toContain('class="flex h-10 min-w-0 items-center coarse:min-h-11 custom-filter-check"');
    });
});
