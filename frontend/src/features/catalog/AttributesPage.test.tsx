import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';

vi.mock('../../auth/useAuth', () => ({
    useAuth: () => ({ user: { role: 'owner' } }),
}));

import { attributePayload } from './attributePayload';
import { AttributesPage } from './AttributesPage';

function renderAttributes(prefix: 'owner' | 'manager'): string {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    client.setQueryData(['materials', 'all-options'], [
        { id: 'm-1', name: 'Mata Ayam', unit: 'pcs' },
    ]);
    client.setQueryData(['attribute-types'], { data: [] });
    client.setQueryData([prefix, 'attributes'], {
        data: [],
        links: { first: null, last: null, prev: null, next: null },
        meta: { current_page: 1, last_page: 1, per_page: 15, total: 0 },
    });

    return renderToStaticMarkup(
        <QueryClientProvider client={client}>
            <AttributesPage eyebrow="Administrasi" queryKeyPrefix={prefix} />
        </QueryClientProvider>
    );
}

describe('AttributesPage material link', () => {
    it('renders the Bahan select with Tanpa bahan for owner and manager', () => {
        const owner = renderAttributes('owner');

        expect(owner).toContain('Bahan');
        expect(owner).toContain('Tanpa bahan');
        expect(owner).toMatch(/<option value="m-1"/);

        expect(renderAttributes('manager')).toContain('Tanpa bahan');
    });

    it('emits material_id in the shared create/update payload, explicit null when empty', () => {
        const values = {
            name: 'Laminating',
            type: 'finishing',
            price: 1500,
            cost: 700,
            is_active: true,
            material_id: 'm-1',
        };

        expect(attributePayload(values)).toMatchObject({ material_id: 'm-1' });
        expect(attributePayload({ ...values, material_id: '' })).toMatchObject({ material_id: null });
    });
});
