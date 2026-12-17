import type { ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';

import type { LowStockItem } from '../api/types';

vi.mock('react-router', () => ({
    Link: ({
        to,
        children,
        className,
    }: {
        to: string;
        children?: ReactNode;
        className?: string;
    }) => (
        <a href={to} className={className}>
            {children}
        </a>
    ),
}));

import { LowStockAlertCard } from './LowStockAlertCard';

const item = (overrides: Partial<LowStockItem> = {}): LowStockItem => ({
    material_id: 'm1',
    material_name: 'Flexi China',
    unit: 'm2',
    branch_id: 'b1',
    branch_name: 'Cabang Satu',
    current_stock: '2.00',
    min_stock: '5.00',
    ...overrides,
});

describe('LowStockAlertCard', () => {
    it('renders nothing when the low-stock count is zero', () => {
        const html = renderToStaticMarkup(
            <LowStockAlertCard
                count={0}
                items={[item()]}
                materialsHref="/owner/materials?low_stock=1&is_active=1"
                isOwner
            />
        );

        expect(html).toBe('');
    });

    it('renders the warning alert with count, top items, and prefilled owner link', () => {
        const html = renderToStaticMarkup(
            <LowStockAlertCard
                count={3}
                items={[
                    item(),
                    item({
                        material_id: 'm2',
                        material_name: 'Kertas Cover',
                        unit: 'lembar',
                        branch_id: 'b2',
                        branch_name: 'Cabang Dua',
                        current_stock: '0.00',
                        min_stock: '10.00',
                    }),
                ]}
                materialsHref="/owner/materials?low_stock=1&is_active=1"
                isOwner
            />
        );

        expect(html).toContain('Peringatan Stok Menipis');
        expect(html).toContain('3');
        expect(html).toContain('Flexi China');
        expect(html).toContain('Kertas Cover');
        expect(html).toContain('Cabang Satu');
        expect(html).toContain('Cabang Dua');
        expect(html).toContain('2 m²');
        expect(html).toContain('5 m²');
        expect(html).toContain('0 lembar');
        expect(html).toContain('10 lembar');
        expect(html).toContain('href="/owner/materials?low_stock=1&amp;is_active=1"');
        expect(html).toContain('Lihat semua di Bahan &amp; Stok');
        expect(html).toContain('border-warning/30');
        expect(html).toContain('bg-warning-container');
        expect(html).toContain('bg-warning/15');
        expect(html).toContain('text-warning');
        expect(html).not.toContain('amber');
    });

    it('uses the manager link and hides branch names for managers', () => {
        const html = renderToStaticMarkup(
            <LowStockAlertCard
                count={1}
                items={[item()]}
                materialsHref="/manager/materials?low_stock=1&is_active=1"
                isOwner={false}
            />
        );

        expect(html).toContain('Peringatan Stok Menipis');
        expect(html).toContain('Flexi China');
        expect(html).toContain('2 m²');
        expect(html).toContain('5 m²');
        expect(html).not.toContain('Cabang Satu');
        expect(html).toContain('href="/manager/materials?low_stock=1&amp;is_active=1"');
        expect(html).toContain('Lihat semua di Bahan &amp; Stok');
    });
});
