import type { ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import type { LowStockItem, OwnerDashboard } from '../../api/types';

type QueryConfig = {
    queryKey: unknown[];
    queryFn?: () => Promise<unknown>;
};

const state = vi.hoisted(() => ({
    dashboard: undefined as OwnerDashboard | undefined,
    branches: [] as Array<{ id: string; name: string }>,
    queries: [] as QueryConfig[],
    api: {
        dashboard: vi.fn(),
        branches: vi.fn(),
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
        user: { id: 'u1', name: 'Pemilik', role: 'owner', branch: null },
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

            return {
                data: { data: state.branches },
                isLoading: false,
                isError: false,
                refetch: vi.fn(),
            };
        },
    };
});

import { OwnerDashboardPage } from './OwnerDashboardPage';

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

const dashboard = (overrides: Partial<OwnerDashboard> = {}): OwnerDashboard => ({
    role: 'owner',
    period: 'daily',
    finance: {
        revenue: '1000000.00',
        cash_collected: '500000.00',
        total_cost: '200000.00',
        net_profit: '300000.00',
        expenses: '100000.00',
        receivables: '250000.00',
    },
    order_count: 4,
    production: { queued: 1, processing: 2, completed: 3, failed: 0 },
    sparkline: { points: [100, 200], labels: ['08', '12'] },
    low_stock_count: 2,
    low_stock_items: [lowStockItem()],
    backup_alert: null,
    ...overrides,
});

function renderPage(): string {
    state.queries = [];

    return renderToStaticMarkup(<OwnerDashboardPage />);
}

beforeEach(() => {
    state.dashboard = dashboard();
    state.branches = [{ id: 'b1', name: 'Cabang Satu' }];
    state.api.dashboard.mockReset();
    state.api.branches.mockReset();
});

describe('OwnerDashboardPage low-stock alert', () => {
    it('renders the low-stock alert with the prefilled owner materials link', () => {
        const html = renderPage();

        expect(html).toContain('Peringatan Stok Menipis');
        expect(html).toContain('2');
        expect(html).toContain('Flexi China');
        expect(html).toContain('Cabang Satu');
        expect(html).toContain('2 m²');
        expect(html).toContain('5 m²');
        expect(html).toContain(
            'href="/owner/materials?low_stock=1&amp;is_active=1"'
        );
        expect(html).toContain('Lihat semua di Bahan &amp; Stok');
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
