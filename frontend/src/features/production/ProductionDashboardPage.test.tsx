import { onlineManager, QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';

import type { ProductionDashboard } from '../../api/types';
import { AuthProvider } from '../../auth/AuthProvider';
import { ProductionDashboardPage } from './ProductionDashboardPage';

const dashboard: ProductionDashboard = {
    role: 'production',
    queued: 3,
    processing: 1,
    completed_today: 2,
    waste_today_by_unit: [],
    queue: [],
};

function renderDashboard({ withData = false, offline = false }: { withData?: boolean; offline?: boolean } = {}): string {
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    if (withData) {
        queryClient.setQueryData(['dashboard', 'production'], dashboard);
    }

    if (offline) {
        onlineManager.setOnline(false);
    }
    try {
        return renderToStaticMarkup(
            <QueryClientProvider client={queryClient}>
                <AuthProvider>
                    <ProductionDashboardPage />
                </AuthProvider>
            </QueryClientProvider>
        );
    } finally {
        if (offline) {
            onlineManager.setOnline(true);
        }
    }
}

describe('ProductionDashboardPage paused queries', () => {
    it('renders the error state for a paused query without cached data', () => {
        const html = renderDashboard({ offline: true });

        expect(html).toContain('Dasbor gagal dimuat');
        expect(html).toContain('Coba lagi');
        expect(html).not.toContain('Pekerjaan dalam Antrean');
    });

    it('keeps the dashboard for a paused query with cached data', () => {
        const html = renderDashboard({ withData: true, offline: true });

        expect(html).toContain('Pekerjaan dalam Antrean');
        expect(html).not.toContain('Dasbor gagal dimuat');
    });
});
