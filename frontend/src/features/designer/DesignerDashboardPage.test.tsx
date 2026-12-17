import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { renderToStaticMarkup } from 'react-dom/server';
import { MemoryRouter } from 'react-router';
import { describe, expect, it } from 'vitest';

import { AuthProvider } from '../../auth/AuthProvider';
import { DesignerDashboardPage } from './DesignerDashboardPage';

function renderDashboard(): string {
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });

    return renderToStaticMarkup(
        <QueryClientProvider client={queryClient}>
            <AuthProvider>
                <MemoryRouter initialEntries={['/designer/dashboard']}>
                    <DesignerDashboardPage />
                </MemoryRouter>
            </AuthProvider>
        </QueryClientProvider>
    );
}

describe('DesignerDashboardPage F2 badge', () => {
    it('keeps the Pesanan Baru button label and adds the F2 kbd badge', () => {
        const html = renderDashboard();

        expect(html).toContain('>Pesanan Baru</button>');
        expect(html).toContain('aria-keyshortcuts="F2"');
        expect(html).not.toContain('aria-label="Pintasan F2"');
        expect(html).toContain('<span class="sr-only">Pintasan F2</span>');
        expect(html).toContain('aria-hidden="true">F2</span>');
    });
});
