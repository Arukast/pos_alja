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
    Modal: ({ children, title, footer }: { children: ReactNode; title: string; footer?: ReactNode }) => (
        <div>{title}{children}{footer}</div>
    ),
}));

vi.mock('../../auth/useAuth', () => ({
    useAuth: () => ({
        user: { role: 'manager', branch: { id: 'b1', name: 'Cabang Satu', code: null } },
    }),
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

    it('test_requires_design_toggle_labels_finished_products_and_submits_the_flag', async () => {
        const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
        const html = renderToStaticMarkup(
            <QueryClientProvider client={client}>
                <ManagerProductsPage />
            </QueryClientProvider>
        );

        const fields = crudProps.fields as Array<{
            key: string;
            label: string;
            defaultValue?: boolean;
            labelFor?: (values: FormValues) => string;
        }>;
        const requiresDesign = fields.find((field) => field.key === 'requires_design');

        expect(requiresDesign).toBeDefined();
        expect(requiresDesign?.label).toBe('Perlu desain');
        expect(requiresDesign?.defaultValue).toBe(true);
        expect(html).toContain('Produk jadi (tanpa desain)');
        expect(requiresDesign?.labelFor?.({ requires_design: true })).toBe('Perlu desain');
        expect(requiresDesign?.labelFor?.({ requires_design: false })).toBe('Produk jadi (tanpa desain)');

        const values: FormValues = {
            name: 'Spanduk',
            product_category_id: 'c1',
            selling_unit: 'pcs',
            requires_design: false,
            requires_material: true,
            uses_attributes: false,
            material_ids: [],
            attribute_type_ids: [],
            attribute_ids: [],
            tiers: [],
        };

        await (crudProps.create as (values: FormValues) => Promise<unknown>)(values);
        expect(api.admin.createProduct).toHaveBeenCalledWith(
            expect.objectContaining({ requires_design: false })
        );

        await (crudProps.update as (id: string, values: FormValues) => Promise<unknown>)('p1', {
            ...values,
            requires_design: true,
        });
        expect(api.admin.updateProduct).toHaveBeenCalledWith(
            'p1',
            expect.objectContaining({ requires_design: true })
        );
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

        expect(api.admin.updateProduct).toHaveBeenCalledWith('p1', {
            ...productPayload(values),
            branch_id: 'b1',
        });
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

        expect(api.admin.updateProduct).toHaveBeenCalledWith('p1', {
            ...productPayload(values),
            branch_id: 'b1',
        });

        const withoutStatus: FormValues = { ...values };
        delete withoutStatus.is_active;
        guardSave(withoutStatus, { id: 'p1', is_active: true }, () => {
            pending = update('p1', withoutStatus);
        });
        await pending;

        expect(api.admin.updateProduct).toHaveBeenCalledWith('p1', {
            ...productPayload(withoutStatus),
            branch_id: 'b1',
        });
    });
});
