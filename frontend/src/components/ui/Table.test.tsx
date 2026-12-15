import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';

import { Table, TableHead, TableHeaderCell, TableRow } from './Table';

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
});
