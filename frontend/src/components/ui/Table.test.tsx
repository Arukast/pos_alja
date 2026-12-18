import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';

import { SortableHeader, Table, TableBody, TableCell, TableHead, TableHeaderCell, TableRow } from './Table';

function headerCellClasses(html: string): string[] {
    return [...html.matchAll(/<th\s[^>]*class="([^"]*)"/g)].map((match) => match[1]);
}

function buttonTag(html: string, ariaLabel: string): string {
    const escaped = ariaLabel.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    const match = html.match(new RegExp(`<button[^>]*aria-label="${escaped}"[^>]*>`));
    expect(match, `button with aria-label ${ariaLabel}`).not.toBeNull();
    return match![0];
}

function classTokens(tag: string): string[] {
    const match = tag.match(/class="([^"]*)"/);
    return match ? match[1].split(/\s+/).filter(Boolean) : [];
}

describe('Table', () => {
    it('keeps headers on one line and exposes a scrollable region', () => {
        const html = renderToStaticMarkup(
            <Table ariaLabel="Contoh">
                <TableHead>
                    <TableRow>
                        <TableHeaderCell>Tanggal Kirim</TableHeaderCell>
                    </TableRow>
                </TableHead>
            </Table>
        );

        expect(html).toContain('overflow-x-auto');
        expect(html).toContain('overscroll-x-contain');
        expect(html).toContain('[scrollbar-width:thin]');
        expect(html).toContain('tabindex="0"');
        expect(html).toContain('whitespace-nowrap');
    });

    it('renders comfortable density by default on header and body cells', () => {
        const html = renderToStaticMarkup(
            <Table ariaLabel="Contoh">
                <TableHead>
                    <TableRow>
                        <TableHeaderCell>Tanggal Kirim</TableHeaderCell>
                    </TableRow>
                </TableHead>
                <TableBody>
                    <TableRow>
                        <TableCell>Isi sel</TableCell>
                    </TableRow>
                </TableBody>
            </Table>
        );

        expect(html).toContain('h-[52px] px-4 py-3');
        expect(html).toContain('align-middle');
        expect(html).toMatch(/<th[^>]*class="[^"]*px-4 py-3[^"]*whitespace-nowrap/);
        expect(html).not.toContain('px-2 py-2');
        expect(html).not.toContain('sm:px-3');
    });

    it('renders compact density on header and body cells without comfortable height', () => {
        const html = renderToStaticMarkup(
            <Table ariaLabel="Contoh" density="compact">
                <TableHead>
                    <TableRow>
                        <TableHeaderCell>Tanggal Kirim</TableHeaderCell>
                    </TableRow>
                </TableHead>
                <TableBody>
                    <TableRow>
                        <TableCell>Isi sel</TableCell>
                    </TableRow>
                </TableBody>
            </Table>
        );

        expect(html).toContain('h-10 px-3 py-2');
        expect(html).toContain('align-middle');
        expect(html).toMatch(/<th[^>]*class="[^"]*px-3 py-2[^"]*whitespace-nowrap/);
        expect(html).not.toContain('h-[52px]');
        expect(html).not.toContain('px-4 py-3');
    });

    it('defaults standalone cells outside a Table to comfortable density', () => {
        const html = renderToStaticMarkup(<TableCell>Sel mandiri</TableCell>);

        expect(html).toContain('h-[52px] px-4 py-3');
        expect(html).toContain('align-middle');
    });

    it.each(['compact', 'comfortable'] as const)(
        'gives the sortable header cell the identical classes as a plain header cell at %s density',
        (density) => {
            const html = renderToStaticMarkup(
                <Table ariaLabel="Contoh" density={density}>
                    <TableHead>
                        <TableRow>
                            <TableHeaderCell>Plain</TableHeaderCell>
                            <SortableHeader
                                label="Nama"
                                sortKey="name"
                                current={{ sort: 'name', direction: 'asc' }}
                                onSort={() => undefined}
                            />
                        </TableRow>
                    </TableHead>
                </Table>
            );

            const classes = headerCellClasses(html);
            expect(classes).toHaveLength(2);
            expect(classes[1]).toBe(classes[0]);
            expect(html).toMatch(/<th[^>]*aria-sort="ascending"/);
            expect(classTokens(buttonTag(html, 'Urutkan Nama'))).toContain('[text-transform:inherit]');
        }
    );

    it('renders the sort control as a bare inheriting button with only an arrow difference', () => {
        const html = renderToStaticMarkup(
            <Table ariaLabel="Contoh" density="compact">
                <TableHead>
                    <TableRow>
                        <SortableHeader label="Nama" sortKey="name" current={null} onSort={() => undefined} />
                    </TableRow>
                </TableHead>
            </Table>
        );

        const button = buttonTag(html, 'Urutkan Nama');
        const tokens = classTokens(button);

        expect(button).toContain('type="button"');
        expect(tokens).toContain('inline-flex');
        expect(tokens).toContain('items-center');
        expect(tokens).toContain('gap-1');
        expect(tokens).toContain('rounded-sm');
        expect(tokens).toContain('p-0');
        expect(tokens).toContain('text-left');
        expect(tokens).toContain('[text-transform:inherit]');
        expect(tokens).toContain('focus-visible:ring-2');
        expect(tokens).toContain('focus-visible:ring-focus-ring');
        expect(tokens).toContain('focus-visible:ring-offset-surface');
        expect(tokens).toContain('focus-visible:outline-none');
        expect(tokens).not.toContain('min-h-10');
        expect(tokens.some((token) => /^px-/.test(token) && token !== 'px-0')).toBe(false);
        expect(tokens).not.toContain('text-label-md');
        expect(tokens.some((token) => token.startsWith('bg-') || token.startsWith('border'))).toBe(false);
        expect(html).toMatch(/<th[^>]*aria-sort="none"/);
        expect(html).toMatch(/<svg[^>]*class="[^"]*h-3\.5[^"]*w-3\.5[^"]*max-sm:hidden[^"]*"[^>]*aria-hidden="true"/);
    });

    it('keeps numeric invoice cells fully visible without truncation markup', () => {
        const html = renderToStaticMarkup(
            <Table ariaLabel="Contoh" density="compact">
                <TableBody>
                    <TableRow>
                        <TableCell className="text-right tabular-nums whitespace-nowrap">INV-2026-001</TableCell>
                        <TableCell className="text-right tabular-nums whitespace-nowrap">Rp 1.500.000</TableCell>
                    </TableRow>
                </TableBody>
            </Table>
        );

        expect(html).toContain('INV-2026-001');
        expect(html).toContain('Rp 1.500.000');
        expect(html).toContain('whitespace-nowrap');
        expect(html).toContain('tabular-nums');
        expect(html).not.toContain('text-ellipsis');
        expect(html).not.toContain('title="INV-2026-001"');
        expect(html).not.toContain('overflow-hidden');
    });
});
