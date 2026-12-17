import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';

import { Table, TableBody, TableCell, TableHead, TableHeaderCell, TableRow } from './Table';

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
