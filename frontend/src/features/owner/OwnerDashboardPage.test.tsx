import type { ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import type { BackupAlert, OwnerDashboard } from '../../api/types';
import { formatLocalDateTime } from '../../lib/dates';

const state = vi.hoisted(() => ({
    dashboard: null as OwnerDashboard | null,
    paused: false,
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

vi.mock('@tanstack/react-query', () => ({
    useQuery: (options: { queryKey: readonly unknown[] }) => {
        if (options.queryKey[0] === 'branches') {
            return {
                data: { data: [] },
                isLoading: false,
                isError: false,
                refetch: vi.fn(),
            };
        }

        return {
            data: state.dashboard,
            isLoading: false,
            isError: false,
            isPaused: state.paused,
            refetch: vi.fn(),
        };
    },
}));

vi.mock('../../auth/useAuth', () => ({
    useAuth: () => ({ user: { id: 'u1', role: 'owner' } }),
}));

vi.mock('../../api/queries', () => ({
    api: {
        branches: vi.fn(),
        dashboard: vi.fn(),
    },
}));

import { OwnerDashboardPage } from './OwnerDashboardPage';

function dashboardWith(alert: BackupAlert | null): OwnerDashboard {
    return {
        role: 'owner',
        period: 'daily',
        finance: {
            revenue: '100000.00',
            cash_collected: '100000.00',
            total_cost: '10000.00',
            net_profit: '90000.00',
            expenses: '0.00',
            receivables: '0.00',
        },
        order_count: 3,
        production: { queued: 1, processing: 1, completed: 1, failed: 0 },
        sparkline: { points: [1000, 2000, 3000], labels: ['A', 'B', 'C'] },
        low_stock_count: 0,
        low_stock_items: [],
        backup_alert: alert,
    };
}

function renderPage(): string {
    return renderToStaticMarkup(<OwnerDashboardPage />);
}

beforeEach(() => {
    state.dashboard = dashboardWith(null);
    state.paused = false;
});

describe('OwnerDashboardPage backup alert', () => {
    it('omits the backup banner when backup_alert is null', () => {
        const html = renderPage();

        expect(html).not.toContain('Perhatian Backup');
        expect(html).not.toContain('/owner/backups');
    });

    it('renders a red failed backup alert with status, trigger, time, error, and link', () => {
        const alert: BackupAlert = {
            backup_id: 'backup-1',
            status: 'failed',
            trigger: 'scheduled',
            created_at: '2026-12-15T01:30:00Z',
            stale: false,
            error: 'Koneksi R2 gagal.',
        };
        state.dashboard = dashboardWith(alert);

        const html = renderPage();

        expect(html).toContain('Perhatian Backup');
        expect(html).toContain('Backup terakhir gagal.');
        expect(html).toContain('Gagal');
        expect(html).toContain('Terjadwal');
        expect(html).toContain(formatLocalDateTime(alert.created_at));
        expect(html).toContain('Koneksi R2 gagal.');
        expect(html).toContain('href="/owner/backups"');
        expect(html).toContain('Buka Backup Data');
        expect(html).toContain('bg-error-container');
        expect(html).toContain('role="alert"');
    });

    it('renders an amber partial backup alert', () => {
        state.dashboard = dashboardWith({
            backup_id: 'backup-2',
            status: 'partial',
            trigger: 'manual',
            created_at: '2026-12-15T02:00:00Z',
            stale: false,
            error: 'R2 tidak dapat dijangkau.',
        });

        const html = renderPage();

        expect(html).toContain('Perhatian Backup');
        expect(html).toContain('Backup terakhir hanya berhasil sebagian.');
        expect(html).toContain('Sebagian');
        expect(html).toContain('Manual');
        expect(html).toContain('R2 tidak dapat dijangkau.');
        expect(html).toContain('bg-warning-container');
        expect(html).toContain('href="/owner/backups"');
    });

    it('renders an amber stale queued backup alert', () => {
        state.dashboard = dashboardWith({
            backup_id: 'backup-3',
            status: 'queued',
            trigger: 'scheduled',
            created_at: '2026-12-15T00:00:00Z',
            stale: true,
            error: null,
        });

        const html = renderPage();

        expect(html).toContain('Perhatian Backup');
        expect(html).toContain('Backup terakhir mungkin macet dan belum selesai.');
        expect(html).toContain('Menunggu');
        expect(html).toContain('bg-warning-container');
        expect(html).toContain('href="/owner/backups"');
    });
});

describe('OwnerDashboardPage makloon counter', () => {
    it('renders Makloon Aktif with outsourced_active value alongside production counts', () => {
        const base = dashboardWith(null);
        state.dashboard = {
            ...base,
            production: { ...base.production, outsourced_active: 7 },
        };

        const html = renderPage();

        expect(html).toContain('Makloon Aktif');
        expect(html).toMatch(/Makloon Aktif<\/p><p[^>]*>7<\/p>/);
    });

    it('defaults Makloon Aktif to zero when outsourced_active is absent', () => {
        state.dashboard = dashboardWith(null);

        const html = renderPage();

        expect(html).toContain('Makloon Aktif');
        expect(html).toMatch(/Makloon Aktif<\/p><p[^>]*>0<\/p>/);
    });

    it('renders the error retry state for a paused query without data and keeps cached data', () => {
        state.paused = true;
        state.dashboard = null;

        const pausedHtml = renderPage();

        expect(pausedHtml).toContain('Dasbor gagal dimuat');
        expect(pausedHtml).toContain('Coba lagi');
        expect(pausedHtml).not.toContain('Pendapatan Akrual');

        state.dashboard = dashboardWith(null);
        const cachedHtml = renderPage();

        expect(cachedHtml).toContain('Pendapatan Akrual');
        expect(cachedHtml).not.toContain('Dasbor gagal dimuat');
    });
});
