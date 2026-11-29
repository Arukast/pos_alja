import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { type ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';

vi.mock('../../components/ui/Modal', () => ({
    Modal: ({ children, title, footer }: { children: ReactNode; title: string; footer?: ReactNode }) => (
        <div>{title}{children}{footer}</div>
    ),
}));

vi.mock('../../auth/useAuth', () => ({
    useAuth: () => ({
        user: { role: 'manager', branch: { id: 'b1', name: 'Cabang Satu', code: null } },
    }),
}));

import { ProductTiersField } from './ProductTiersField';
import { ManagerProductsPage } from '../manager/AdminPages';

describe('products page', () => {
    it('test_manager_product_form_is_editable_and_has_no_branch_picker', () => {
        const tiers = [{ id: 't1', min_qty: 100, discount_percent: '15.00' }];
        const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
        client.setQueryData(['manager', 'products', '', '', '', 'name', 'asc', 1], {
            data: [{
                id: 'p1', name: 'Spanduk', selling_unit: 'pcs', is_active: true,
                price: '125000.00', cost: '80000.00', branch_id: 'b1', branch_name: 'Cabang Satu',
                category: { id: 'c1', name: 'Banner', is_active: true },
                materials: [], material_ids: [], requires_material: false, uses_attributes: false,
                attribute_types: [], attribute_type_ids: [], compatible_attributes: [], attribute_ids: [],
                tiers,
            }],
            links: { first: null, last: null, prev: null, next: null },
            meta: { current_page: 1, last_page: 1, per_page: 10, total: 1 },
        });

        const html = renderToStaticMarkup(
            <QueryClientProvider client={client}>
                <ManagerProductsPage />
            </QueryClientProvider>
        );

        expect(html).toContain('>Tambah produk</button>');
        expect(html).toContain('>Ubah</button>');
        expect(html).not.toContain('>Lihat</button>');
        expect(html).toContain('>Simpan</button>');
        expect(html).toContain('>Tambah tier</button>');
        expect(html).not.toContain('Cabang Satu');
        expect(html).not.toContain('Cabang</label>');

        const nameInput = html.match(/<input[^>]*type="text"[^>]*>/)?.[0];
        expect(nameInput).toBeDefined();
        expect(nameInput).not.toContain('disabled');

        expect(html).toContain('aria-sort="ascending"');
        expect(html).toContain('Rp 125.000');
        expect(html).toContain('Rp 80.000');
        expect(html).toMatch(/<button[^>]*aria-label="Urutkan Nama"[^>]*>/);
        expect(html).toContain('Tier Jumlah');
    });

    it('test_read_only_tier_field_disables_tier_editing', () => {
        const tiers = [{ id: 't1', min_qty: 100, discount_percent: '15.00' }];
        const modalTiers = renderToStaticMarkup(
            <ProductTiersField value={tiers} onChange={vi.fn()} errors={{}} disabled />
        );

        expect(modalTiers).toContain('Jumlah minimum');
        expect(modalTiers).toContain('value="100"');
        expect(modalTiers).toContain('value="15.00"');
        expect(modalTiers).not.toContain('>Tambah tier</button>');
        expect(modalTiers).not.toContain('>Hapus tier</button>');
    });
});
