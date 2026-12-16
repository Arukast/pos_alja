import { renderToStaticMarkup } from 'react-dom/server';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import type { LeaderboardReport } from '../../api/types';
import { periodRange } from '../../lib/dates';
import { formatMoney } from '../../lib/money';

const state = vi.hoisted(() => ({
    role: 'owner' as 'owner' | 'manager',
    report: undefined as LeaderboardReport | undefined,
    loading: false,
    error: false,
    paused: false,
    refetch: vi.fn(),
    branchesEnabled: undefined as boolean | undefined,
    apiLeaderboard: vi.fn(),
    queryOptions: null as null | {
        queryKey: readonly unknown[];
        queryFn: () => Promise<unknown>;
    },
    react: {
        call: 0,
        overrides: {} as Record<number, unknown>,
    },
}));

vi.mock('react', async (importOriginal) => {
    const actual = await importOriginal<typeof import('react')>();

    return {
        ...actual,
        useState: (initial: unknown) => {
            const index = state.react.call++;
            const resolved =
                typeof initial === 'function' ? (initial as () => unknown)() : initial;
            const value = index in state.react.overrides ? state.react.overrides[index] : resolved;

            return [value, vi.fn()];
        },
    };
});

vi.mock('../../auth/useAuth', () => ({
    useAuth: () => ({
        user: {
            id: 'u1',
            name: 'Pengguna',
            role: state.role,
            branch: state.role === 'manager' ? { id: 'b1', name: 'Cabang Satu', code: null } : null,
        },
    }),
}));

vi.mock('../../hooks/useBranches', () => ({
    useBranches: (enabled?: boolean) => {
        state.branchesEnabled = enabled;

        return { data: { data: [] } };
    },
}));

vi.mock('../../api/queries', () => ({
    api: {
        report: {
            leaderboard: (...args: unknown[]) => state.apiLeaderboard(...args),
        },
    },
}));

vi.mock('@tanstack/react-query', () => ({
    useQuery: (options: {
        queryKey: readonly unknown[];
        queryFn: () => Promise<unknown>;
    }) => {
        state.queryOptions = options;

        return {
            data: state.report,
            isLoading: state.loading,
            isError: state.error,
            isPaused: state.paused,
            isFetching: false,
            refetch: state.refetch,
        };
    },
}));

import { LeaderboardPage } from './LeaderboardPage';

const leader = {
    id: 'd1',
    name: 'Dina Desain',
    branch_name: 'Cabang Satu',
    order_count: 4,
    revenue: '400000.00',
    average_order_value: '100000.00',
    waste_count: 2,
    waste_cost: '12500.00',
};

function renderPage(overrides: Record<number, unknown> = {}): string {
    state.react.call = 0;
    state.react.overrides = overrides;

    return renderToStaticMarkup(<LeaderboardPage />);
}

beforeEach(() => {
    state.role = 'owner';
    state.report = undefined;
    state.loading = false;
    state.error = false;
    state.paused = false;
    state.refetch.mockReset();
    state.branchesEnabled = undefined;
    state.apiLeaderboard.mockReset();
    state.apiLeaderboard.mockResolvedValue({ leaders: [leader] });
    state.queryOptions = null;
    state.react.call = 0;
    state.react.overrides = {};
});

describe('LeaderboardPage', () => {
    it('renders owner monthly filters, leaderboard fields, and branch column for all branches', async () => {
        state.report = { leaders: [leader] };

        const html = renderPage();

        expect(html).toContain('Analitik Pemilik');
        expect(html).toContain('Papan Peringkat Desainer');
        expect(html).toContain('Bulanan');
        expect(html).toContain('aria-pressed="true"');
        expect(html).toContain('Cabang');
        expect(html).toContain('Desainer');
        expect(html).toContain('Pesanan');
        expect(html).toContain('Pendapatan');
        expect(html).toContain('Rata-rata pesanan');
        expect(html).toContain('Bahan Terbuang');
        expect(html).toContain('Biaya Bahan Terbuang');
        expect(html).toContain('Dina Desain');
        expect(html).toContain('Cabang Satu');
        expect(html).toContain(formatMoney(leader.revenue));
        expect(html).toContain(formatMoney(leader.average_order_value));
        expect(html).toContain(formatMoney(leader.waste_cost));
        expect(html).toContain('>4</td>');
        expect(html).toContain('>2</td>');

        const range = periodRange('monthly');

        expect(state.branchesEnabled).toBe(true);
        expect(state.queryOptions?.queryKey).toEqual([
            'report',
            'designer-leaderboard',
            'owner',
            {
                period: 'monthly',
                start: range.start,
                end: range.end,
                branch: 'all',
            },
        ]);

        await state.queryOptions?.queryFn();

        expect(state.apiLeaderboard).toHaveBeenCalledWith({
            period: 'monthly',
            branch_id: 'all',
            start_date: range.start,
            end_date: range.end,
        });
    });

    it('hides the branch column and branch filter for managers', async () => {
        state.role = 'manager';
        state.report = { leaders: [leader] };

        const html = renderPage();

        expect(html).toContain('Ringkasan');
        expect(html).toContain('Papan Peringkat Desainer');
        expect(html).not.toContain('Cabang Satu');
        expect(state.branchesEnabled).toBe(false);

        const range = periodRange('monthly');

        expect(state.queryOptions?.queryKey).toEqual([
            'report',
            'designer-leaderboard',
            'manager',
            {
                period: 'monthly',
                start: range.start,
                end: range.end,
                branch: '',
            },
        ]);

        await state.queryOptions?.queryFn();

        expect(state.apiLeaderboard).toHaveBeenCalledWith({
            period: 'monthly',
            start_date: range.start,
            end_date: range.end,
        });
        expect(state.apiLeaderboard.mock.calls[0]?.[0]).not.toHaveProperty('branch_id');
    });

    it('hides the branch column when the owner scopes the leaderboard to one branch', async () => {
        const range = periodRange('monthly');
        state.report = { leaders: [leader] };

        const html = renderPage({
            1: {
                period: 'monthly',
                start: range.start,
                end: range.end,
                branch: 'b1',
            },
        });

        expect(html).not.toContain('Cabang Satu');
        expect(state.queryOptions?.queryKey).toEqual([
            'report',
            'designer-leaderboard',
            'owner',
            {
                period: 'monthly',
                start: range.start,
                end: range.end,
                branch: 'b1',
            },
        ]);

        await state.queryOptions?.queryFn();

        expect(state.apiLeaderboard).toHaveBeenCalledWith({
            period: 'monthly',
            branch_id: 'b1',
            start_date: range.start,
            end_date: range.end,
        });
    });

    it('shows the Indonesian empty state when there is no designer activity', () => {
        state.report = { leaders: [] };

        const html = renderPage();

        expect(html).toContain('Belum ada aktivitas desainer pada periode ini.');
    });

    it('shows loading and error retry states', () => {
        state.loading = true;
        const loadingHtml = renderPage();

        expect(loadingHtml).toContain('Memuat');
        expect(loadingHtml).toContain('role="status"');

        state.loading = false;
        state.error = true;
        const errorHtml = renderPage();

        expect(errorHtml).toContain('Papan peringkat gagal dimuat');
        expect(errorHtml).toContain('Periksa koneksi lalu coba lagi.');
        expect(errorHtml).toContain('Coba lagi');
    });

    it('renders the error retry state for a paused query without data and keeps cached data', () => {
        state.paused = true;

        const pausedHtml = renderPage();

        expect(pausedHtml).toContain('Papan peringkat gagal dimuat');
        expect(pausedHtml).toContain('Coba lagi');
        expect(pausedHtml).not.toContain('Dina Desain');

        state.report = { leaders: [leader] };
        const cachedHtml = renderPage();

        expect(cachedHtml).toContain('Dina Desain');
        expect(cachedHtml).not.toContain('Papan peringkat gagal dimuat');
    });
});
