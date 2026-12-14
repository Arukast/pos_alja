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

const authState = vi.hoisted(() => ({ role: 'manager' }));

vi.mock('../../auth/useAuth', () => ({
    useAuth: () => ({
        user: {
            role: authState.role,
            branch: authState.role === 'owner'
                ? null
                : { id: 'b1', name: 'Cabang Satu', code: null },
        },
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
import type { Attribute, AttributeType, Branch, Material } from '../../api/types';
import { ProductAttributeOverridesField } from './ProductAttributeOverridesField';
import { ProductMaterialYieldField } from './ProductMaterialYieldField';
import { ProductTiersField, productPayload } from './ProductTiersField';
import { ManagerProductsPage } from '../manager/AdminPages';
import { OwnerProductsPage } from '../owner/AdminPages';

const branchOne: Branch = {
    id: 'b1',
    name: 'Cabang Satu',
    code: null,
    address: null,
    phone: null,
    is_active: true,
    reseller_discount_percent: '0.00',
    min_dp_percent: '70.00',
    priority_high_fee_type: 'percent',
    priority_high_fee_value: '0.00',
    priority_urgent_fee_type: 'percent',
    priority_urgent_fee_value: '0.00',
    settings: null,
};
const branchTwo: Branch = { ...branchOne, id: 'b2', name: 'Cabang Dua' };
const finishingType: AttributeType = {
    id: 'at1',
    name: 'Finishing',
    slug: 'finishing',
    sort_order: 1,
    is_active: true,
};
const cutType: AttributeType = {
    id: 'at2',
    name: 'Cut',
    slug: 'cut',
    sort_order: 2,
    is_active: true,
};
const glossyAttribute: Attribute = {
    id: 'a1',
    name: 'Glossy',
    type: 'finishing',
    type_name: 'Finishing',
    price: '3000.00',
    cost: '1500.00',
    is_active: true,
    branch_id: 'b1',
    branch: { id: 'b1', name: 'Cabang Satu' },
    material_id: 'm1',
    pricing_unit: 'per_m2',
    material_usage_per_unit: '0.0200',
};
const cutAttribute: Attribute = {
    ...glossyAttribute,
    id: 'a2',
    name: 'Potong Custom',
    type: 'cut',
    type_name: 'Cut',
    material_id: null,
    pricing_unit: 'per_sheet',
    material_usage_per_unit: null,
};
const otherBranchAttribute: Attribute = {
    ...glossyAttribute,
    id: 'a3',
    name: 'Glossy Dua',
    branch_id: 'b2',
    branch: { id: 'b2', name: 'Cabang Dua' },
};
const laminatingMaterial: Material = {
    id: 'm1',
    name: 'Laminating Cair',
    type: null,
    dimensions: null,
    unit: 'liter',
    cost: '45000.00',
    price: '90000.00',
    is_active: true,
    category: null,
    current_stock: null,
    min_stock: null,
    is_low_stock: null,
    stocks: [],
};
const paperMaterial: Material = {
    ...laminatingMaterial,
    id: 'm2',
    name: 'Art Paper 150g A4',
    unit: 'lembar',
    cost: '600.00',
    price: '1800.00',
};

function renderWithOptions(role: 'owner' | 'manager') {
    authState.role = role;
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    client.setQueryData(['categories'], { data: [] });
    client.setQueryData(['materials', 'all-options'], [laminatingMaterial, paperMaterial]);
    client.setQueryData(['attribute-types', 'product-options'], {
        data: [finishingType, cutType],
    });
    client.setQueryData(['attributes', 'product-options'], {
        data: [glossyAttribute, cutAttribute, otherBranchAttribute],
    });
    client.setQueryData(['branches', 'selector'], { data: [branchOne, branchTwo] });

    renderToStaticMarkup(
        <QueryClientProvider client={client}>
            {role === 'owner' ? <OwnerProductsPage /> : <ManagerProductsPage />}
        </QueryClientProvider>
    );

    return crudProps.fields as Array<Record<string, unknown>>;
}

describe('products page', () => {
    beforeEach(() => {
        authState.role = 'manager';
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

    it('test_owner_branch_field_can_be_edited_and_clears_attributes_on_change', () => {
        const fields = renderWithOptions('owner');
        const branchField = fields.find((field) => field.key === 'branch_id') as {
            hideOnEdit?: boolean;
            onChange?: (value: unknown, values: FormValues) => FormValues;
        };

        expect(branchField.hideOnEdit).toBeFalsy();

        const values: FormValues = {
            branch_id: 'b1',
            material_ids: ['m1', 'm2'],
            material_yields: [{ material_id: 'm1', yield_quantity: '2' }],
            attribute_ids: ['a1'],
            attribute_overrides: [{ attribute_id: 'a1', pricing_unit: 'per_pcs' }],
        };

        expect(branchField.onChange?.('b2', values)).toEqual({
            ...values,
            branch_id: 'b2',
            attribute_ids: [],
            attribute_overrides: [],
        });
    });

    it('test_attribute_options_filter_by_branch_and_checked_types_with_unit_labels', () => {
        const fields = renderWithOptions('owner');
        const attributeField = fields.find((field) => field.key === 'attribute_ids') as {
            options: (row: unknown, values: FormValues) => Array<{ value: string; label: string }>;
        };

        const filtered = attributeField.options(null, {
            branch_id: 'b1',
            attribute_type_ids: ['at1'],
            attribute_ids: [],
        });

        expect(filtered).toEqual([
            { value: 'a1', label: 'Glossy · Finishing · per m2' },
        ]);

        const allBranchAttributes = attributeField.options(null, {
            branch_id: 'b1',
            attribute_type_ids: [],
            attribute_ids: [],
        });
        expect(allBranchAttributes.map((option) => option.value)).toEqual(['a1', 'a2']);

        const otherBranch = attributeField.options(null, {
            branch_id: 'b2',
            attribute_type_ids: [],
            attribute_ids: [],
        });
        expect(otherBranch.map((option) => option.value)).toEqual(['a3']);
    });

    it('test_type_change_prunes_attribute_ids_and_overrides', () => {
        const fields = renderWithOptions('owner');
        const typeField = fields.find((field) => field.key === 'attribute_type_ids') as {
            onChange?: (value: unknown, values: FormValues) => FormValues;
        };

        const values: FormValues = {
            attribute_type_ids: ['at1'],
            attribute_ids: ['a1', 'a2'],
            attribute_overrides: [
                { attribute_id: 'a1', pricing_unit: 'per_pcs' },
                { attribute_id: 'a2', pricing_unit: 'per_sheet' },
            ],
        };

        expect(typeField.onChange?.(['at2'], values)).toEqual({
            ...values,
            attribute_type_ids: ['at2'],
            attribute_ids: ['a2'],
            attribute_overrides: [{ attribute_id: 'a2', pricing_unit: 'per_sheet' }],
        });
    });

    it('test_product_payload_sends_override_and_yield_arrays', () => {
        const payload = productPayload({
            name: 'Brosur A5',
            product_category_id: 'cat-1',
            selling_unit: 'pcs',
            material_ids: ['m2'],
            attribute_ids: ['a1'],
            material_yields: [{ material_id: 'm2', yield_quantity: '2' }],
            attribute_overrides: [
                {
                    attribute_id: 'a1',
                    pricing_unit: 'per_pcs',
                    material_usage_per_unit: '0.0005',
                },
            ],
            tiers: [],
        });

        expect(payload.material_yields).toEqual([
            { material_id: 'm2', yield_quantity: 2 },
        ]);
        expect(payload.attribute_overrides).toEqual([
            {
                attribute_id: 'a1',
                pricing_unit: 'per_pcs',
                material_usage_per_unit: 0.0005,
            },
        ]);
    });

    it('test_override_and_yield_fields_render_defaults_and_warn_for_per_m2_on_non_m2', () => {
        const overrides = renderToStaticMarkup(
            <ProductAttributeOverridesField
                attributeIds={['a1']}
                overrides={[]}
                attributes={[glossyAttribute]}
                materials={[laminatingMaterial]}
                sellingUnit="pcs"
                errors={{}}
                onChange={vi.fn()}
            />
        );
        expect(overrides).toContain('Satuan harga');
        expect(overrides).toContain('Ikuti default (per m2)');
        expect(overrides).toContain('Pemakaian bahan per satuan (liter)');
        expect(overrides).toContain('Atribut per m2');

        const yields = renderToStaticMarkup(
            <ProductMaterialYieldField
                materialIds={['m2']}
                yields={[{ material_id: 'm2', yield_quantity: '2' }]}
                materials={[paperMaterial]}
                errors={{}}
                onChange={vi.fn()}
            />
        );
        expect(yields).toContain('Hasil per bahan (lembar)');
        expect(yields).toContain('value="2"');
    });

    it('test_product_create_and_update_invalidate_categories', async () => {
        authState.role = 'manager';
        const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
        const invalidateSpy = vi.spyOn(client, 'invalidateQueries');

        renderToStaticMarkup(
            <QueryClientProvider client={client}>
                <ManagerProductsPage />
            </QueryClientProvider>
        );

        const values: FormValues = {
            name: 'Spanduk',
            product_category_id: 'c1',
            selling_unit: 'pcs',
            is_active: true,
            tiers: [],
        };

        await (crudProps.create as (values: FormValues) => Promise<unknown>)(values);
        expect(invalidateSpy).toHaveBeenCalledWith({ queryKey: ['categories'] });
        expect(invalidateSpy).toHaveBeenCalledWith({ queryKey: ['owner', 'categories'] });
        expect(invalidateSpy).toHaveBeenCalledWith({ queryKey: ['manager', 'categories'] });

        invalidateSpy.mockClear();
        await (crudProps.update as (id: string, values: FormValues) => Promise<unknown>)(
            'p1',
            values
        );
        expect(invalidateSpy).toHaveBeenCalledWith({ queryKey: ['categories'] });
        expect(invalidateSpy).toHaveBeenCalledWith({ queryKey: ['owner', 'categories'] });
        expect(invalidateSpy).toHaveBeenCalledWith({ queryKey: ['manager', 'categories'] });
    });
});
