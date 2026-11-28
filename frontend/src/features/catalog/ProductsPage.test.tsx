import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { type ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { beforeEach, describe, expect, it, vi } from 'vitest';

type FormValues = Record<string, string | number | boolean | string[] | Array<Record<string, unknown>>>;
type GuardSave = (values: FormValues, row: Record<string, unknown> | null, save: () => void) => void;
type CapturedConfirmProps = {
    open: boolean;
    onClose: () => void;
    onConfirm: () => void;
    title: string;
    description?: string;
    confirmLabel: string;
};

const description = 'Data tetap tersimpan, tetapi tidak akan tersedia untuk pesanan baru sampai diaktifkan kembali.';
let crudProps: Record<string, unknown>;
const confirmProps: Array<CapturedConfirmProps> = [];

vi.mock('../../components/ui/Modal', () => ({
    Modal: ({ children }: { children: ReactNode }) => <div>{children}</div>,
}));

vi.mock('../../auth/useAuth', () => ({
    useAuth: () => ({ user: { role: 'manager' } }),
}));

vi.mock('../../api/queries', () => ({
    api: {
        categories: vi.fn().mockResolvedValue({ data: [] }),
        materials: vi.fn().mockResolvedValue({ data: [], meta: { last_page: 1 } }),
        attributeTypes: vi.fn().mockResolvedValue({ data: [] }),
        attributes: vi.fn().mockResolvedValue({ data: [] }),
        admin: {
            createProduct: vi.fn().mockResolvedValue({}),
            updateProduct: vi.fn().mockResolvedValue({}),
        },
    },
}));

vi.mock('../../components/admin/CrudPage', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../../components/admin/CrudPage')>();

    return {
        ...actual,
        CrudPage: (props: Record<string, unknown>) => {
            crudProps = props;

            return (actual.CrudPage as (props: Record<string, unknown>) => ReactNode)(props);
        },
    };
});

vi.mock('../../components/ui/ConfirmDialog', () => ({
    ConfirmDialog: (props: CapturedConfirmProps) => {
        confirmProps.push(props);

        return <div>{props.title}{props.description}</div>;
    },
}));

import { api } from '../../api/queries';
import { ProductTiersField, productPayload } from './ProductTiersField';
import { ManagerProductsPage } from '../manager/AdminPages';
import { OwnerProductsPage } from '../owner/AdminPages';

describe('products page', () => {
    beforeEach(() => {
        confirmProps.length = 0;
        vi.mocked(api.admin.createProduct).mockClear();
        vi.mocked(api.admin.updateProduct).mockClear();
    });

    it('test_manager_product_modal_is_read_only_and_shows_tiers', () => {
        const tiers = [{ id: 't1', min_qty: 100, discount_percent: '15.00' }];
        const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
        client.setQueryData(['manager', 'products', '', '', '', 'name', 'asc', 1], {
            data: [{
                id: 'p1', name: 'Spanduk', selling_unit: 'pcs', is_active: true,
                price: '125000.00', cost: '80000.00',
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

        expect(html).toContain('>Lihat</button>');
        expect(html).toContain('aria-sort="ascending"');
        expect(html).toContain('Rp 125.000');
        expect(html).toContain('Rp 80.000');
        expect(html).toMatch(/<button[^>]*aria-label="Urutkan Nama"[^>]*>/);
        expect(html).toContain('Tier Jumlah');
        expect(html).not.toContain('>Tambah produk</button>');
        expect(html).not.toContain('>Tambah tier</button>');
        expect(html).not.toContain('>Simpan</button>');
        expect(html).not.toContain('>Ubah</button>');
        expect(html).not.toContain('>Hapus</button>');
        expect(html).toContain('disabled');

        // Static markup cannot click Lihat; the read-only modal renders exactly this field.
        const modalTiers = renderToStaticMarkup(
            <ProductTiersField value={tiers} onChange={vi.fn()} errors={{}} disabled />
        );
        expect(modalTiers).toContain('Jumlah minimum');
        expect(modalTiers).toContain('value="100"');
        expect(modalTiers).toContain('value="15.00"');
        expect(modalTiers).not.toContain('>Tambah tier</button>');
        expect(modalTiers).not.toContain('>Hapus tier</button>');
    });

    it('test_deactivating_saved_product_waits_for_confirmation', async () => {
        const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
        renderToStaticMarkup(
            <QueryClientProvider client={client}>
                <OwnerProductsPage />
            </QueryClientProvider>
        );

        const guardSave = crudProps.guardSave as GuardSave;
        const update = crudProps.update as (id: string, values: FormValues) => Promise<unknown>;
        const values: FormValues = {
            name: 'Spanduk',
            product_category_id: 'c1',
            selling_unit: 'pcs',
            price: '0.00',
            cost: '0.00',
            is_active: false,
            requires_material: false,
            uses_attributes: false,
            material_ids: [],
            attribute_type_ids: [],
            attribute_ids: [],
            tiers: [],
        };
        let pending: Promise<unknown> | undefined;

        expect(guardSave).toBeTypeOf('function');

        guardSave(values, { id: 'p1', is_active: true }, () => {
            pending = update('p1', values);
        });

        expect(api.admin.updateProduct).not.toHaveBeenCalled();

        const dialog = confirmProps.find((props) => props.title === 'Nonaktifkan produk?');
        expect(dialog?.description).toBe(description);
        expect(dialog?.confirmLabel).toBe('Nonaktifkan');

        dialog?.onConfirm();
        await pending;

        expect(api.admin.updateProduct).toHaveBeenCalledWith('p1', productPayload(values));
    });

    it('test_activation_and_non_deactivating_product_saves_are_immediate', async () => {
        const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
        renderToStaticMarkup(
            <QueryClientProvider client={client}>
                <OwnerProductsPage />
            </QueryClientProvider>
        );

        const guardSave = crudProps.guardSave as GuardSave;
        const update = crudProps.update as (id: string, values: FormValues) => Promise<unknown>;
        const values: FormValues = {
            name: 'Spanduk',
            product_category_id: 'c1',
            selling_unit: 'pcs',
            is_active: true,
            tiers: [],
        };
        let pending: Promise<unknown> | undefined;

        guardSave(values, { id: 'p1', is_active: false }, () => {
            pending = update('p1', values);
        });
        await pending;

        expect(api.admin.updateProduct).toHaveBeenCalledWith('p1', productPayload(values));

        const withoutStatus: FormValues = { ...values };
        delete withoutStatus.is_active;
        guardSave(withoutStatus, { id: 'p1', is_active: true }, () => {
            pending = update('p1', withoutStatus);
        });
        await pending;

        expect(api.admin.updateProduct).toHaveBeenCalledWith('p1', productPayload(withoutStatus));
    });
});
