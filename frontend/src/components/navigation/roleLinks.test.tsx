import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';

import { roleLinks } from './roleLinks';

const linksFor = (role: string): string => renderToStaticMarkup(
    <nav>{roleLinks[role]?.flatMap((group) => group.links).map((link) => (
        <a key={link.to} href={link.to}>{link.label}</a>
    ))}</nav>
);

describe('roleLinks', () => {
    it('does not advertise standalone tier pages', () => {
        for (const role of ['owner', 'manager']) {
            const html = linksFor(role);

            expect(html).not.toContain('Tier Jumlah');
            expect(html).not.toContain('/owner/quantity-tiers');
            expect(html).not.toContain('/manager/quantity-tiers');
            expect(html).toContain(`/${role}/products`);
        }
    });

    it('advertises the design queue to owners and managers', () => {
        for (const role of ['owner', 'manager']) {
            const html = linksFor(role);

            expect(html).toContain('href="/designer/designs"');
            expect(html).toContain('Antrean Desain');
        }
    });

    it('advertises the Makloon queue to owners and managers', () => {
        for (const role of ['owner', 'manager']) {
            const html = linksFor(role);

            expect(html).toContain(`href="/${role}/outsource"`);
            expect(html).toContain('Makloon / Vendor Luar');
        }
    });

    it('advertises Shift Kasir to cashiers and Rekap Shift Kasir to owners and managers', () => {
        const cashier = linksFor('cashier');

        expect(cashier).toContain('href="/cashier/shift"');
        expect(cashier).toContain('Shift Kasir');

        for (const role of ['owner', 'manager']) {
            const html = linksFor(role);

            expect(html).toContain(`href="/${role}/shifts"`);
            expect(html).toContain('Rekap Shift Kasir');
        }
    });

    it('gives owners and managers the same seven Inventaris links in order', () => {
        for (const role of ['owner', 'manager']) {
            const group = roleLinks[role]?.find((item) => item.label === 'Inventaris');

            expect(group).toBeDefined();
            expect(group!.links.map((link) => [link.to, link.label])).toEqual([
                [`/${role}/materials`, 'Bahan & Stok'],
                [`/${role}/purchases`, 'Pembelian'],
                [`/${role}/suppliers`, 'Pemasok'],
                [`/${role}/ledgers`, 'Buku Stok'],
                [`/${role}/stock-transfers`, 'Mutasi Stok'],
                [`/${role}/stock-opnames`, 'Stok Opname'],
                [`/${role}/inventory-valuation`, 'Valuasi Stok'],
            ]);
            expect(group!.links.every((link) => Boolean(link.icon))).toBe(true);
        }
    });

    it('removes materials and purchases from the owner Administrasi group', () => {
        const group = roleLinks.owner?.find((item) => item.label === 'Administrasi');
        const paths = group?.links.map((link) => link.to) ?? [];

        expect(group).toBeDefined();
        expect(paths).not.toContain('/owner/materials');
        expect(paths).not.toContain('/owner/purchases');
        expect(paths).toContain('/owner/users');
        expect(paths).toContain('/owner/orders');
    });

    it('advertises Jejak Audit to managers under Analitik and keeps the owner route unchanged', () => {
        const managerAnalitik = roleLinks.manager.find((group) => group.label === 'Analitik');
        const ownerAnalitik = roleLinks.owner.find((group) => group.label === 'Analitik');

        expect(managerAnalitik?.links).toEqual(
            expect.arrayContaining([
                expect.objectContaining({ to: '/manager/audit', label: 'Jejak Audit' }),
            ])
        );
        expect(managerAnalitik?.links.some((link) => link.to === '/owner/audit')).toBe(false);

        expect(ownerAnalitik?.links).toEqual(
            expect.arrayContaining([
                expect.objectContaining({ to: '/owner/audit', label: 'Jejak Audit' }),
            ])
        );
        expect(ownerAnalitik?.links.some((link) => link.to === '/manager/audit')).toBe(false);
    });

    it('labels owner and manager revenue links as Rincian Kas Diterima', () => {
        for (const role of ['owner', 'manager']) {
            const html = linksFor(role);

            expect(html).toContain(`href="/${role}/revenue"`);
            expect(html).toContain('Rincian Kas Diterima');
            expect(html).not.toContain('Rincian Pendapatan Bruto');
        }
    });

    it('advertises the owner leaderboard under Analitik and keeps the manager leaderboard under Ringkasan', () => {
        const ownerAnalitik = roleLinks.owner.find((group) => group.label === 'Analitik');
        const managerRingkasan = roleLinks.manager.find((group) => group.label === 'Ringkasan');
        const managerAnalitik = roleLinks.manager.find((group) => group.label === 'Analitik');

        expect(ownerAnalitik?.links).toEqual(
            expect.arrayContaining([
                expect.objectContaining({
                    to: '/owner/leaderboard',
                    label: 'Papan Peringkat Desainer',
                }),
            ])
        );
        expect(ownerAnalitik?.links.some((link) => link.to === '/manager/leaderboard')).toBe(false);

        expect(managerRingkasan?.links).toEqual(
            expect.arrayContaining([
                expect.objectContaining({
                    to: '/manager/leaderboard',
                    label: 'Papan Peringkat Desainer',
                }),
            ])
        );
        expect(managerAnalitik?.links.some((link) => link.to === '/manager/leaderboard')).toBe(false);
    });

    it('advertises Laporan Arus Kas under Analitik for owners and managers', () => {
        for (const role of ['owner', 'manager']) {
            const html = linksFor(role);
            const analitik = roleLinks[role]?.find((group) => group.label === 'Analitik');
            const otherRole = role === 'owner' ? 'manager' : 'owner';

            expect(html).toContain(`href="/${role}/cashflow"`);
            expect(html).toContain('Laporan Arus Kas');
            expect(analitik?.links).toEqual(
                expect.arrayContaining([
                    expect.objectContaining({
                        to: `/${role}/cashflow`,
                        label: 'Laporan Arus Kas',
                    }),
                ])
            );
            expect(analitik?.links.some((link) => link.to === `/${otherRole}/cashflow`)).toBe(false);
        }
    });

    it('advertises Riwayat Bahan Terbuang under Analitik for owners and managers', () => {
        for (const role of ['owner', 'manager']) {
            const html = linksFor(role);
            const analitik = roleLinks[role]?.find((group) => group.label === 'Analitik');
            const otherRole = role === 'owner' ? 'manager' : 'owner';

            expect(html).toContain(`href="/${role}/waste"`);
            expect(html).toContain('Riwayat Bahan Terbuang');
            expect(analitik?.links).toEqual(
                expect.arrayContaining([
                    expect.objectContaining({
                        to: `/${role}/waste`,
                        label: 'Riwayat Bahan Terbuang',
                    }),
                ])
            );
            expect(analitik?.links.some((link) => link.to === `/${otherRole}/waste`)).toBe(false);
        }
    });

    it('advertises Aging Piutang under Analitik for owners and managers', () => {
        for (const role of ['owner', 'manager']) {
            const html = linksFor(role);
            const analitik = roleLinks[role]?.find((group) => group.label === 'Analitik');
            const otherRole = role === 'owner' ? 'manager' : 'owner';

            expect(html).toContain(`href="/${role}/receivables"`);
            expect(html).toContain('Aging Piutang');
            expect(analitik?.links).toEqual(
                expect.arrayContaining([
                    expect.objectContaining({
                        to: `/${role}/receivables`,
                        label: 'Aging Piutang',
                    }),
                ])
            );
            expect(analitik?.links.some((link) => link.to === `/${otherRole}/receivables`)).toBe(false);
        }
    });
});
