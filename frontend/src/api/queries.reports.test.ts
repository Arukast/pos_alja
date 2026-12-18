import { beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock('../lib/api', () => ({
    API_BASE: '/api/v1',
    apiFetch: vi.fn(),
    apiDownload: vi.fn(),
}));

import { apiDownload, apiFetch } from '../lib/api';
import { api } from './queries';

describe('api.report section pagination params', () => {
    const mockedApiFetch = vi.mocked(apiFetch);
    const mockedApiDownload = vi.mocked(apiDownload);

    beforeEach(() => {
        mockedApiFetch.mockReset();
        mockedApiFetch.mockResolvedValue({});
        mockedApiDownload.mockReset();
        mockedApiDownload.mockResolvedValue('laporan.xlsx');
    });

    it('serializes distinct gross-revenue section pages without disturbing siblings', async () => {
        await api.report.grossRevenue({
            period: 'daily',
            branch_id: 'all',
            start_date: '2026-12-01',
            end_date: '2026-12-31',
            payments_page: 2,
            refunds_page: 3,
        });

        expect(mockedApiFetch).toHaveBeenCalledWith(
            '/reports/gross-revenue?period=daily&branch_id=all&start_date=2026-12-01&end_date=2026-12-31&payments_page=2&refunds_page=3'
        );
    });

    it('serializes base-cost, net-profit, expenses, and cashflow section pages', async () => {
        const base = {
            period: 'daily',
            start_date: '2026-12-01',
            end_date: '2026-12-31',
        };

        await api.report.baseCost({ ...base, invoices_page: 2, wasted_materials_page: 4 });
        expect(mockedApiFetch).toHaveBeenLastCalledWith(
            '/reports/base-cost?period=daily&start_date=2026-12-01&end_date=2026-12-31&invoices_page=2&wasted_materials_page=4'
        );

        await api.report.netProfit({
            ...base,
            invoices_page: 2,
            wasted_materials_page: 3,
            expenses_page: 5,
        });
        expect(mockedApiFetch).toHaveBeenLastCalledWith(
            '/reports/net-profit?period=daily&start_date=2026-12-01&end_date=2026-12-31&invoices_page=2&wasted_materials_page=3&expenses_page=5'
        );

        await api.report.expenses({
            ...base,
            category: 'Rent',
            payment_method: 'Cash',
            expenses_page: 2,
            expenses_per_page: 50,
        });
        expect(mockedApiFetch).toHaveBeenLastCalledWith(
            '/reports/expenses?period=daily&start_date=2026-12-01&end_date=2026-12-31&category=Rent&payment_method=Cash&expenses_page=2&expenses_per_page=50'
        );

        await api.report.cashflow({ ...base, entries_page: 7, entries_per_page: 10 });
        expect(mockedApiFetch).toHaveBeenLastCalledWith(
            '/reports/cashflow?period=daily&start_date=2026-12-01&end_date=2026-12-31&entries_page=7&entries_per_page=10'
        );
    });

    it('serializes standard leaderboard page/per_page', async () => {
        await api.report.leaderboard({
            period: 'monthly',
            start_date: '2026-12-01',
            end_date: '2026-12-31',
            page: 3,
            per_page: 25,
        });

        expect(mockedApiFetch).toHaveBeenCalledWith(
            '/reports/designer-leaderboard?period=monthly&start_date=2026-12-01&end_date=2026-12-31&page=3&per_page=25'
        );
    });

    it('keeps export URLs free of section pagination params', async () => {
        await api.report.exportReport('gross-revenue', {
            period: 'daily',
            branch_id: 'all',
            start_date: '2026-12-01',
            end_date: '2026-12-31',
            format: 'xlsx',
        });

        const [url, filename] = mockedApiDownload.mock.calls[0] ?? [];

        expect(url).toBe(
            '/reports/gross-revenue/export?period=daily&branch_id=all&start_date=2026-12-01&end_date=2026-12-31&format=xlsx'
        );
        expect(String(url)).not.toContain('_page=');
        expect(filename).toContain('laporan-gross-revenue');
    });
});
