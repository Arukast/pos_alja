import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';

import { AuthProvider } from '../auth/AuthProvider';
import { PageBanner, type RoleTone } from './PageBanner';

function renderBanner(tone: RoleTone): string {
    const queryClient = new QueryClient({
        defaultOptions: { queries: { retry: false } },
    });

    return renderToStaticMarkup(
        <QueryClientProvider client={queryClient}>
            <AuthProvider>
                <PageBanner tone={tone} title="Judul banner" description="Deskripsi banner" />
            </AuthProvider>
        </QueryClientProvider>
    );
}

describe('PageBanner description tone', () => {
    it.each([
        ['owner', 'text-on-primary-container'],
        ['manager', 'text-on-info-container'],
        ['cashier', 'text-on-info-container'],
        ['designer', 'text-on-secondary-container'],
        ['production', 'text-on-info-container'],
        ['neutral', 'text-on-surface-variant'],
    ] as Array<[RoleTone, string]>)(
        'uses the container text token for the %s description',
        (tone, descriptionClass) => {
            const html = renderBanner(tone);

            expect(html).toContain(
                `class="text-body-md ${descriptionClass} mt-1 max-w-3xl"`
            );
            expect(html).toContain('Deskripsi banner');
        }
    );
});
