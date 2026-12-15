import type { ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import type { LowStockItem, ManagerDashboard } from '../../api/types';

type QueryConfig = {
    queryKey: unknown[];
    queryFn?: () => Promise<unknown>;
};

const state = vi.hoisted(() => ({
    dashboard: undefined as ManagerDashboard | undefined,
    queries: [] as QueryConfig[],
    api: {
        dashboard: vi.fn(),
    },
}));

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
    useSearchParams: () => [new URLSearchParams(), vi.fn()],
}));

vi.mock('../../auth/useAuth', () => ({
    useAuth: () => ({
        user: { id: 'u2', name: 'Manajer', role: 'manager', branch: { id: 'b1', name: 'Cabang Satu' } },
    }),
}));

vi.mock('../../api/queries', () => ({
    api: state.api,
}));

vi.mock('@tanstack/react-query', async (importOriginal) => {
    const actual = await importOriginal<typeof import('@tanstack/react-query')>();

    return {
        ...actual,
        useQuery: (config: QueryConfig) => {
            state.queries.push(config);

            if (config.queryKey[0] === 'dashboard') {
                return {
                    data: state.dashboard,
                    isLoading: false,
                    isError: false,
                    refetch: vi.fn(),
                };
            }

            return { data: undefined, isLoading: false, isError: false, refetch: vi.fn() };
        },
    };
});

import { ManagerDashboardPage } from './ManagerDashboardPage';

const lowStockItem = (overrides: Partial<LowStockItem> = {}): LowStockItem => ({
    material_id: 'm1',
    material_name: 'Flexi China',
    unit: 'm2',
    branch_id: 'b1',
    branch_name: 'Cabang Satu',
    current_stock: '2.00',
    min_stock: '5.00',
    ...overrides,
});

const dashboard = (overrides: Partial<ManagerDashboard> = {}): ManagerDashboard => ({
    role: 'manager',
    period: 'daily',
    finance: {
        revenue: '500000.00',
        cash_collected: '250000.00',
        expenses: '50000.00',
        receivables: '100000.00',
    },
    order_count: 2,
    production: { queued: 1, processing: 1, completed: 0, failed: 0 },
    counts: { materials: 5, staff: 3, product_quantity_discounts: 0 },
    stock_ledgers: [],
    expenses: [],
    leaderboard: [],
    low_stock_count: 1,
    low_stock_items: [lowStockItem()],
    ...overrides,
});

function renderPage(): string {
    state.queries = [];

    return renderToStaticMarkup(<ManagerDashboardPage />);
}

beforeEach(() => {
    state.dashboard = dashboard();
    state.api.dashboard.mockReset();
});

describe('ManagerDashboardPage low-stock alert', () => {
    it('renders the low-stock alert with the prefilled manager materials link', () => {
        const html = renderPage();

        expect(html).toContain('Peringatan Stok Menipis');
        expect(html).toContain('Flexi China');
        expect(html).toContain('2 m²');
        expect(html).toContain('5 m²');
        expect(html).toContain(
            'href="/manager/materials?low_stock=1&amp;is_active=1"'
        );
        expect(html).toContain('Lihat semua di Bahan &amp; Stok');
        expect(html).not.toContain('Cabang Satu');
    });

    it('does not render the alert when low_stock_count is zero', () => {
        state.dashboard = dashboard({
            low_stock_count: 0,
            low_stock_items: [],
        });

        const html = renderPage();

        expect(html).not.toContain('Peringatan Stok Menipis');
        expect(html).not.toContain('low_stock=1');
    });
});

describe('ManagerDashboardPage makloon counter', () => {
    it('renders Makloon Aktif with outsourced_active value alongside production counts', () => {
        const base = dashboard();
        state.dashboard = {
            ...base,
            production: { ...base.production, outsourced_active: 4 },
        };

        const html = renderPage();

        expect(html).toContain('Makloon Aktif');
        expect(html).toMatch(/Makloon Aktif<\/p><p[^>]*>4<\/p>/);
    });

    it('defaults Makloon Aktif to zero when outsourced_active is absent', () => {
        state.dashboard = dashboard();

        const html = renderPage();

        expect(html).toContain('Makloon Aktif');
        expect(html).toMatch(/Makloon Aktif<\/p><p[^>]*>0<\/p>/);
    });
});
