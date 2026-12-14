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
});
