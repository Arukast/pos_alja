/// <reference types="node" />
import { readFileSync } from 'node:fs';

import { describe, expect, it } from 'vitest';

const css = readFileSync(new URL('./app.css', import.meta.url), 'utf8');
const printBlock = css.slice(css.indexOf('@media print'));
const sidebarSource = readFileSync(new URL('../components/Sidebar.tsx', import.meta.url), 'utf8');
const appShellSource = readFileSync(new URL('../components/AppShell.tsx', import.meta.url), 'utf8');

describe('@media print global styles', () => {
    it('hides app chrome and no-print elements in print media', () => {
        expect(printBlock).toContain('.sidebar, .topbar, .drawer-scrim, .no-print');
        expect(printBlock).toContain('display: none !important;');
    });

    it('forces white print backgrounds while preserving the dark screen backdrop', () => {
        expect(css).toContain('.print-backdrop');
        expect(css).toContain('background-color: #1A1A2E;');
        expect(printBlock).toContain('html, body');
        expect(printBlock).toContain('background: #fff !important;');
        expect(printBlock).toContain('.print-backdrop');
    });

    it('preserves print-exact behavior and the brand stripe bar', () => {
        expect(css).toContain('.print-color-exact');
        expect(css).toContain('print-color-adjust: exact;');
        expect(css).toContain('.print-brand-stripe-bar');
    });

    it('resets receipt sheets for print media', () => {
        expect(printBlock).toContain('.receipt-thermal-80mm, .receipt-thermal-58mm, .receipt-58mm');
        expect(printBlock).toContain('width: auto !important;');
        expect(printBlock).toContain('max-width: none !important;');
        expect(printBlock).toContain('padding: 0 !important;');
        expect(printBlock).toContain('margin: 0 !important;');
        expect(printBlock).toContain('box-shadow: none !important;');
    });

    it('resets the SPK ticket sheet for print media', () => {
        expect(printBlock).toContain('.spk-job-ticket-a5');
        expect(printBlock).toContain('width: 100% !important;');
        expect(printBlock).toContain('min-height: 0 !important;');
    });

    it('avoids breaking inside print blocks', () => {
        expect(printBlock).toContain('.print-avoid-break');
        expect(printBlock).toContain('break-inside: avoid;');
        expect(printBlock).toContain('page-break-inside: avoid;');
    });

    it('contains no @page rule in the global stylesheet', () => {
        expect(css).not.toContain('@page');
    });
});

describe('shell print class hooks', () => {
    it('adds the sidebar hook token to the Sidebar aside', () => {
        const aside = sidebarSource.match(/<aside[\s\S]*?>/)?.[0] ?? '';

        expect(aside).toContain('sidebar');
    });

    it('adds the topbar hook token to the AppShell mobile header', () => {
        const header = appShellSource.match(/<header[\s\S]*?>/)?.[0] ?? '';

        expect(header).toContain('topbar');
        expect(header).toContain('md:hidden');
    });
});
