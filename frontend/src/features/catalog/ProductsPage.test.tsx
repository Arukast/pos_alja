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
const stateWrites: unknown[] = [];

vi.mock('react', async (importOriginal) => {
    const actual = await importOriginal<typeof import('react')>();

    return {
        ...actual,
        useState: (initial: unknown) => {
            const [value, setValue] = actual.useState(initial);

            return [
                value,
                (next: unknown) => {
                    stateWrites.push(next);
                    setValue(next);
                },
            ];
        },
    };
});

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
        branches: vi.fn().mockResolvedValue({
            data: [],
            links: { first: null, last: null, prev: null, next: null },
            meta: { current_page: 1, last_page: 1, per_page: 100, total: 0 },
        }),
        categories: vi.fn().mockResolvedValue({
            data: [],
            links: { first: null, last: null, prev: null, next: null },
            meta: { current_page: 1, last_page: 1, per_page: 20, total: 0 },
        }),
        materials: vi.fn().mockResolvedValue({ data: [], meta: { last_page: 1 } }),
        attributeTypes: vi.fn().mockResolvedValue({
            data: [],
            links: { first: null, last: null, prev: null, next: null },
            meta: { current_page: 1, last_page: 1, per_page: 20, total: 0 },
        }),
        attributes: vi.fn().mockResolvedValue({ data: [] }),
        products: vi.fn().mockResolvedValue({
            data: [],
            links: { first: null, last: null, prev: null, next: null },
            meta: { current_page: 1, last_page: 1, per_page: 20, total: 0 },
        }),
        simulateProduct: vi.fn().mockResolvedValue({
            rows: [],
            has_negative_margin: false,
        }),
        admin: {
            createProduct: vi.fn().mockResolvedValue({}),
            updateProduct: vi.fn().mockResolvedValue({}),
        },
    },
    fetchAllCategories: vi.fn().mockResolvedValue([]),
    fetchAllAttributeTypes: vi.fn().mockResolvedValue([]),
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
import type { RowAction } from '../../components/ui/RowActions';
import type { Attribute, AttributeType, Branch, Material, Product } from '../../api/types';
import { ProductAttributeOverridesField } from './ProductAttributeOverridesField';
import { ProductMaterialYieldField } from './ProductMaterialYieldField';
import { simulatorDraftFromValues } from './ProductMarginSimulatorModal';
import { ProductTiersField, productPayload } from './ProductTiersField';
import {
    ProductsPage,
    productListQueryKey,
    productListQueryParams,
    productListResetKey,
    type ProductListFilters,
} from './ProductsPage';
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
const productRow: Product = {
    id: 'p1',
    name: 'Spanduk',
    selling_unit: 'pcs',
    is_active: true,
    price: '125000.00',
    cost: '80000.00',
    branch_id: 'b1',
    branch_name: 'Cabang Satu',
    category: { id: 'c1', name: 'Banner', is_active: true },
    materials: [],
    material_ids: [],
    requires_material: false,
    requires_design: true,
    uses_attributes: false,
    attribute_types: [],
    attribute_type_ids: [],
    compatible_attributes: [],
    attribute_ids: [],
    tiers: [],
};

type ReactElementLike = {
    props?: {
        children?: ReactNode;
        onClick?: () => void;
    };
};

function findButton(node: ReactNode, label: string): { onClick?: () => void } | null {
    if (node === null || node === undefined || typeof node === 'boolean') {
        return null;
    }

    if (Array.isArray(node)) {
        for (const child of node) {
            const found = findButton(child, label);

            if (found) {
                return found;
            }
        }

        return null;
    }

    if (typeof node !== 'object' || !('props' in node)) {
        return null;
    }

    const props = (node as ReactElementLike).props;

    if (props?.children === label && typeof props.onClick === 'function') {
        return { onClick: props.onClick };
    }

    if (props?.children !== undefined) {
        return findButton(props.children, label);
    }

    return null;
}

function renderWithOptions(role: 'owner' | 'manager') {
    authState.role = role;
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    client.setQueryData(['categories'], []);
    client.setQueryData(['materials', 'all-options'], [laminatingMaterial, paperMaterial]);
    client.setQueryData(['attribute-types', 'product-options'], [finishingType, cutType]);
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

function renderProductsPage(role: 'owner' | 'manager', branches: Branch[] = [branchOne, branchTwo]) {
    authState.role = role;
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    client.setQueryData(['categories'], []);
    client.setQueryData(['materials', 'all-options'], [laminatingMaterial, paperMaterial]);
    client.setQueryData(['attribute-types', 'product-options'], [finishingType, cutType]);
    client.setQueryData(['attributes', 'product-options'], {
        data: [glossyAttribute, cutAttribute, otherBranchAttribute],
    });
    client.setQueryData(['branches', 'selector'], { data: branches });

    return renderToStaticMarkup(
        <QueryClientProvider client={client}>
            {role === 'owner' ? <OwnerProductsPage /> : <ManagerProductsPage />}
        </QueryClientProvider>
    );
}

describe('products page', () => {
    beforeEach(() => {
        authState.role = 'manager';
        confirmProps.length = 0;
        stateWrites.length = 0;
        vi.mocked(api.admin.createProduct).mockClear();
        vi.mocked(api.admin.updateProduct).mockClear();
        vi.mocked(api.products).mockClear();
        vi.mocked(api.simulateProduct).mockClear();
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
        expect(html).toContain('aria-label="Ubah Spanduk"');
        expect(html).not.toContain('>Lihat</button>');
        expect(html).toContain('>Simpan</button>');
        expect(html).toContain('>Tambah tier</button>');
        expect(html).not.toContain('Cabang Satu');
        expect(html).not.toContain('Cabang</label>');

        const nameInput = html.match(/<input[^>]*type="text"[^>]*>/)?.[0];
        expect(nameInput).toBeDefined();
        expect(nameInput).not.toMatch(/\sdisabled(?=[\s=>])/);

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

    it('test_owner_branch_filter_renders_only_for_owner_with_all_and_inactive_options', () => {
        const inactiveBranch: Branch = {
            ...branchTwo,
            id: 'b3',
            name: 'Cabang Tiga',
            is_active: false,
        };
        const ownerHtml = renderProductsPage('owner', [branchOne, branchTwo, inactiveBranch]);

        expect(ownerHtml).toContain('Semua cabang');
        expect(ownerHtml).toContain('<option value="b1">Cabang Satu</option>');
        expect(ownerHtml).toContain('<option value="b3">Cabang Tiga (nonaktif)</option>');

        const managerHtml = renderProductsPage('manager');
        expect(managerHtml).not.toContain('Semua cabang');
    });

    it('test_owner_branch_filter_passes_branch_id_and_resets_query_when_changed', () => {
        const filters: ProductListFilters = {
            search: '',
            categoryId: '',
            status: '',
            branchId: 'b1',
            isOwner: true,
        };
        const changedBranch: ProductListFilters = { ...filters, branchId: 'b2' };
        const managerFilters: ProductListFilters = { ...filters, isOwner: false };

        expect(productListQueryParams(filters, { page: 2, sort: 'name', direction: 'desc' })).toMatchObject({
            page: 2,
            search: '',
            category_id: '',
            is_active: '',
            branch_id: 'b1',
            sort: 'name',
            direction: 'desc',
        });
        expect(productListQueryParams(managerFilters, { page: 1 })).not.toHaveProperty('branch_id');
        expect(productListQueryKey('owner', filters)).toEqual([
            'owner',
            'products',
            '',
            '',
            '',
            'b1',
        ]);
        expect(productListQueryKey('owner', changedBranch)).not.toEqual(
            productListQueryKey('owner', filters)
        );
        expect(productListQueryKey('manager', managerFilters)).toEqual([
            'manager',
            'products',
            '',
            '',
            '',
        ]);
        expect(productListResetKey(filters)).not.toBe(productListResetKey(changedBranch));
    });

    it('test_products_forward_sorting_and_search_by_sku', async () => {
        const html = renderProductsPage('manager');

        expect(html).toContain('Nama produk, SKU, atau kategori');
        const columns = crudProps.columns as Array<{ header: string; sortKey?: string }>;
        expect(columns.find((column) => column.header === 'Harga')?.sortKey).toBe('price');
        expect(columns.find((column) => column.header === 'Biaya')?.sortKey).toBe('cost');

        const queryFn = crudProps.queryFn as (params: {
            page: number;
            sort?: string;
            direction?: 'asc' | 'desc';
        }) => Promise<unknown>;
        await queryFn({ page: 2, sort: 'price', direction: 'desc' });

        expect(api.products).toHaveBeenCalledWith(
            expect.objectContaining({
                page: 2,
                sort: 'price',
                direction: 'desc',
            })
        );
    });

    it('test_selling_unit_options_include_meter_lari', () => {
        const fields = renderWithOptions('manager');
        const sellingUnit = fields.find((field) => field.key === 'selling_unit') as {
            options: Array<{ value: string; label: string }>;
        };

        expect(sellingUnit.options).toEqual(
            expect.arrayContaining([
                { value: 'meter_lari', label: 'meter lari' },
                { value: 'm2', label: 'm²' },
            ])
        );
    });

    it('test_required_attribute_type_options_and_pruning', () => {
        const fields = renderWithOptions('owner');
        const typeField = fields.find((field) => field.key === 'attribute_type_ids') as {
            onChange?: (value: unknown, values: FormValues) => FormValues;
        };
        const requiredField = fields.find(
            (field) => field.key === 'required_attribute_type_ids'
        ) as {
            label: string;
            options: (row: unknown, values: FormValues) => Array<{ value: string; label: string }>;
            onChange?: (value: unknown, values: FormValues) => FormValues;
        };

        expect(requiredField.label).toBe('Tipe atribut wajib');
        expect(
            requiredField.options(null, {
                attribute_type_ids: ['at2'],
            })
        ).toEqual([{ value: 'at2', label: 'Cut' }]);
        expect(
            requiredField.options(null, {
                attribute_type_ids: ['at1', 'at2'],
            })
        ).toEqual([
            { value: 'at1', label: 'Finishing' },
            { value: 'at2', label: 'Cut' },
        ]);

        const values: FormValues = {
            attribute_type_ids: ['at1'],
            required_attribute_type_ids: ['at1'],
            attribute_ids: [],
            attribute_overrides: [],
        };
        expect(typeField.onChange?.(['at2'], values)).toEqual({
            ...values,
            attribute_type_ids: ['at2'],
            required_attribute_type_ids: [],
        });
        expect(
            requiredField.onChange?.(['at1', 'at2'], {
                attribute_type_ids: ['at1'],
                required_attribute_type_ids: ['at1'],
            })
        ).toEqual({
            attribute_type_ids: ['at1'],
            required_attribute_type_ids: ['at1'],
        });
    });

    it('test_product_form_renders_v2_fields_and_submits_v2_payload', async () => {
        const html = renderProductsPage('manager');
        const fieldLabels = (crudProps.fields as Array<{ label: string }>).map(
            (field) => field.label
        );

        expect(fieldLabels).toEqual(
            expect.arrayContaining([
                'SKU',
                'Estimasi waktu pengerjaan (jam)',
                'Lebar roll tetap (m)',
                'Minimum tagihan (Rp)',
                'Biaya setup (Rp)',
                'Dukung 2 sisi',
                'Dukung jumlah halaman',
                'Bahan BOM',
                'Varian',
                'Tipe atribut wajib',
            ])
        );
        expect(html).toContain('SKU');
        expect(html).toContain('Estimasi waktu pengerjaan (jam)');
        expect(html).toContain('Lebar roll tetap (m)');
        expect(html).toContain('Minimum tagihan (Rp)');
        expect(html).toContain('Biaya setup (Rp)');
        expect(html).toContain('Dukung 2 sisi');
        expect(html).toContain('Dukung jumlah halaman');
        expect(html).toContain('Bahan BOM');
        expect(html).toContain('Varian');

        const values: FormValues = {
            name: 'Kaos',
            product_category_id: 'c1',
            selling_unit: 'meter_lari',
            price: '50000.00',
            cost: '20000.00',
            is_active: true,
            requires_material: true,
            requires_design: true,
            uses_attributes: true,
            sku: '  KAOS-01  ',
            estimated_lead_hours: '48',
            fixed_roll_width: '0.6',
            min_charge_unit: '0.5',
            min_charge_mode: 'per_piece',
            min_charge_amount: '10000.00',
            setup_fee: '5000.00',
            setup_cost: '2000.00',
            supports_double_sided: true,
            double_sided_price_multiplier: '1.8',
            supports_pages: true,
            default_pages: '12',
            pages_per_sheet: '2',
            material_ids: ['m2'],
            material_yields: [{ material_id: 'm2', yield_quantity: '1' }],
            attribute_type_ids: ['at1', 'at2'],
            required_attribute_type_ids: ['at1'],
            attribute_ids: ['a1'],
            attribute_overrides: [],
            bom_items: [
                {
                    material_id: 'm1',
                    usage_per_unit: '2.5',
                    usage_basis: 'per_sheet',
                    include_price: true,
                },
            ],
            variants: [
                {
                    id: 'v1',
                    name: 'XL',
                    sku: ' KAOS-XL ',
                    price_delta: '15000.00',
                    cost_delta: '5000.00',
                    material_id: 'm1',
                    sort_order: '2',
                    is_active: true,
                },
            ],
            tiers: [
                {
                    id: 't1',
                    min_qty: 10,
                    discount_percent: '10.00',
                    tier_basis: 'charge_units',
                    pricing_mode: 'percent_discount',
                    unit_price: '',
                },
            ],
        };

        await (crudProps.create as (values: FormValues) => Promise<unknown>)(values);
        expect(api.admin.createProduct).toHaveBeenCalledWith(
            expect.objectContaining({
                branch_id: 'b1',
                sku: 'KAOS-01',
                estimated_lead_hours: 48,
                fixed_roll_width: 0.6,
                min_charge_unit: 0.5,
                min_charge_mode: 'per_piece',
                min_charge_amount: '10000.00',
                setup_fee: '5000.00',
                setup_cost: '2000.00',
                supports_double_sided: true,
                double_sided_price_multiplier: '1.8',
                supports_pages: true,
                default_pages: 12,
                pages_per_sheet: 2,
                required_attribute_type_ids: ['at1'],
                bom_items: [
                    {
                        material_id: 'm1',
                        usage_per_unit: 2.5,
                        usage_basis: 'per_sheet',
                        include_price: true,
                    },
                ],
                variants: [
                    {
                        id: 'v1',
                        name: 'XL',
                        sku: 'KAOS-XL',
                        price_delta: '15000',
                        cost_delta: '5000',
                        material_id: 'm1',
                        sort_order: 2,
                        is_active: true,
                    },
                ],
                tiers: [
                    {
                        id: 't1',
                        min_qty: 10,
                        discount_percent: '10.00',
                        tier_basis: 'charge_units',
                        pricing_mode: 'percent_discount',
                        unit_price: null,
                    },
                ],
            })
        );

        vi.mocked(api.admin.updateProduct).mockClear();
        await (crudProps.update as (id: string, values: FormValues) => Promise<unknown>)(
            'p1',
            values
        );
        expect(api.admin.updateProduct).toHaveBeenCalledWith(
            'p1',
            expect.objectContaining({
                required_attribute_type_ids: ['at1'],
                bom_items: [
                    {
                        material_id: 'm1',
                        usage_per_unit: 2.5,
                        usage_basis: 'per_sheet',
                        include_price: true,
                    },
                ],
                variants: [
                    expect.objectContaining({ id: 'v1', name: 'XL' }),
                ],
            })
        );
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

    it('test_row_action_opens_simulator_for_owner_and_manager_even_when_inactive', () => {
        for (const role of ['owner', 'manager'] as const) {
            renderProductsPage(role);
            const rowActions = crudProps.rowActions as (row: Product) => RowAction[];
            expect(rowActions).toBeTypeOf('function');

            const inactive = { ...productRow, is_active: false };
            const actions = rowActions(inactive);
            const simulator = actions.find((action) => action.label === 'Simulasi Margin');
            expect(simulator).toBeDefined();
            expect(simulator!.ariaLabel).toBe('Simulasi Margin Spanduk');
            expect(simulator!.icon).toBeDefined();

            stateWrites.length = 0;
            simulator!.onSelect!();

            expect(stateWrites).toContainEqual({
                productId: 'p1',
                productName: 'Spanduk',
                draft: null,
                sellingUnit: 'pcs',
                fixedRollWidth: null,
            });
        }
    });

    it('test_row_action_passes_dimensional_context_to_simulator', () => {
        renderProductsPage('manager');
        const rowActions = crudProps.rowActions as (row: Product) => RowAction[];
        const meterProduct = {
            ...productRow,
            selling_unit: 'meter_lari',
            fixed_roll_width: '0.60',
        };
        const simulator = rowActions(meterProduct).find((action) => action.label === 'Simulasi Margin');
        expect(simulator).toBeDefined();

        stateWrites.length = 0;
        simulator!.onSelect!();

        expect(stateWrites).toContainEqual({
            productId: 'p1',
            productName: 'Spanduk',
            draft: null,
            sellingUnit: 'meter_lari',
            fixedRollWidth: '0.60',
        });
    });

    it('test_edit_modal_simulates_from_live_unsaved_values', () => {
        renderProductsPage('manager');
        const formFooter = crudProps.formFooter as (context: {
            values: FormValues;
            editing: Product | null;
            errors: Record<string, string>;
            disabled: boolean;
        }) => ReactNode;
        expect(formFooter).toBeTypeOf('function');

        const values: FormValues = {
            name: 'Spanduk',
            price: '99999.00',
            cost: '50000.00',
            setup_fee: '15000.00',
            setup_cost: '5000.00',
            min_charge_amount: '25000.00',
            min_charge_unit: '0.5',
            min_charge_mode: 'per_piece',
            double_sided_price_multiplier: '1.8',
            pages_per_sheet: '2',
            material_ids: ['m1'],
            tiers: [
                {
                    min_qty: '10',
                    tier_basis: 'quantity',
                    pricing_mode: 'percent_discount',
                    discount_percent: '10.00',
                    unit_price: '',
                },
            ],
        };

        const node = formFooter({ values, editing: productRow, errors: {}, disabled: false });
        const button = findButton(node, 'Simulasi Margin');
        expect(button).not.toBeNull();

        stateWrites.length = 0;
        button!.onClick!();

        expect(simulatorDraftFromValues(values)).toEqual({
            price: '99999.00',
            cost: '50000.00',
            setup_fee: '15000.00',
            setup_cost: '5000.00',
            min_charge_amount: '25000.00',
            min_charge_unit: '0.5',
            min_charge_mode: 'per_piece',
            double_sided_price_multiplier: '1.8',
            pages_per_sheet: '2',
            tiers: [
                {
                    min_qty: '10',
                    tier_basis: 'quantity',
                    pricing_mode: 'percent_discount',
                    discount_percent: '10.00',
                    unit_price: '',
                },
            ],
        });
        expect(stateWrites).toContainEqual({
            productId: 'p1',
            productName: 'Spanduk',
            draft: simulatorDraftFromValues(values),
            sellingUnit: 'pcs',
            fixedRollWidth: null,
        });
    });

    it('test_edit_modal_simulator_uses_live_selling_unit_and_roll_width', () => {
        renderProductsPage('manager');
        const formFooter = crudProps.formFooter as (context: {
            values: FormValues;
            editing: Product | null;
            errors: Record<string, string>;
            disabled: boolean;
        }) => ReactNode;
        const values: FormValues = {
            name: 'Spanduk',
            selling_unit: 'm2',
            fixed_roll_width: '0.75',
            price: '12000.00',
            tiers: [],
        };
        const node = formFooter({
            values,
            editing: { ...productRow, selling_unit: 'pcs', fixed_roll_width: null },
            errors: {},
            disabled: false,
        });
        const button = findButton(node, 'Simulasi Margin');
        expect(button).not.toBeNull();

        stateWrites.length = 0;
        button!.onClick!();

        expect(stateWrites).toContainEqual({
            productId: 'p1',
            productName: 'Spanduk',
            draft: simulatorDraftFromValues(values),
            sellingUnit: 'm2',
            fixedRollWidth: '0.75',
        });
    });

    it('test_create_modal_shows_simulator_hint_and_never_calls_api', () => {
        renderProductsPage('manager');
        const formFooter = crudProps.formFooter as (context: {
            values: FormValues;
            editing: Product | null;
            errors: Record<string, string>;
            disabled: boolean;
        }) => ReactNode;

        const node = formFooter({
            values: { name: 'Produk Baru', price: '1000.00', tiers: [] },
            editing: null,
            errors: {},
            disabled: false,
        });

        expect(node).not.toBeNull();
        const html = renderToStaticMarkup(<>{node}</>);
        expect(html).toContain('Simpan produk terlebih dahulu untuk simulasi margin');
        expect(findButton(node, 'Simulasi Margin')).toBeNull();
        expect(stateWrites).toEqual([]);
        expect(api.simulateProduct).not.toHaveBeenCalled();
    });

    it('test_owner_product_rows_offer_copy_action_and_manager_rows_do_not', () => {
        renderProductsPage('owner');
        const ownerActions = crudProps.rowActions as (row: Product) => RowAction[];
        const salin = ownerActions(productRow).find((action) => action.label === 'Salin');
        expect(salin).toBeDefined();
        expect(salin!.ariaLabel).toBe('Salin Spanduk');

        renderProductsPage('manager');
        const managerActions = crudProps.rowActions as (row: Product) => RowAction[];
        expect(managerActions(productRow).find((action) => action.label === 'Salin')).toBeUndefined();
    });

    it('test_product_form_groups_fields_into_indonesian_tabs', () => {
        const html = renderProductsPage('manager');
        const fields = crudProps.fields as Array<{ key: string; group?: string }>;

        expect(crudProps.fieldGroups).toEqual([
            { id: 'general', label: 'Umum & Harga' },
            { id: 'materials', label: 'Bahan & BOM' },
            { id: 'attributes', label: 'Atribut & Varian' },
            { id: 'tiers', label: 'Tier Jumlah' },
        ]);
        expect(fields.every((field) => typeof field.group === 'string')).toBe(true);
        expect(fields.find((field) => field.key === 'name')?.group).toBe('general');
        expect(fields.find((field) => field.key === 'material_ids')?.group).toBe('materials');
        expect(fields.find((field) => field.key === 'bom_items')?.group).toBe('materials');
        expect(fields.find((field) => field.key === 'attribute_ids')?.group).toBe('attributes');
        expect(fields.find((field) => field.key === 'variants')?.group).toBe('attributes');
        expect(fields.find((field) => field.key === 'tiers')?.group).toBe('tiers');

        for (const label of ['Umum & Harga', 'Bahan & BOM', 'Atribut & Varian', 'Tier Jumlah']) {
            expect(html).toContain(label.replace('&', '&amp;'));
        }

        const tablist = html.match(/<div[^>]*role="tablist"[^>]*>/)?.[0] ?? '';
        expect(tablist).toContain('sticky');
        expect(tablist).toContain('aria-label="Bagian formulir"');
        expect(html).toContain('role="tabpanel"');
        expect(html).toContain('hidden=""');
    });

    it('test_product_row_actions_render_as_icons', () => {
        const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
        client.setQueryData(['manager', 'products', '', '', '', 'name', 'asc', 1], {
            data: [productRow],
            links: { first: null, last: null, prev: null, next: null },
            meta: { current_page: 1, last_page: 1, per_page: 10, total: 1 },
        });

        const html = renderToStaticMarkup(
            <QueryClientProvider client={client}>
                <ManagerProductsPage />
            </QueryClientProvider>
        );

        // Row actions render as icon buttons (RowActions), not stacked text buttons.
        expect(html).not.toContain('>Simulasi Margin</button>');
        expect(html).not.toContain('>Ubah</button>');
        const simulatorTag =
            html.match(/<button[^>]*aria-label="Simulasi Margin Spanduk"[^>]*>/)?.[0] ?? '';
        expect(simulatorTag).toContain('h-10');
        expect(simulatorTag).toContain('w-10');
        const editTag = html.match(/<button[^>]*aria-label="Ubah Spanduk"[^>]*>/)?.[0] ?? '';
        expect(editTag).toContain('h-10');
        expect(editTag).toContain('w-10');

        renderProductsPage('owner');
        const ownerActions = crudProps.rowActions as (row: Product) => RowAction[];
        const copy = ownerActions(productRow).find((action) => action.label === 'Salin');
        expect(copy).toBeDefined();
        expect(copy!.ariaLabel).toBe('Salin Spanduk');
    });

    it.each(['designer', 'cashier', 'production'])(
        'test_simulator_actions_are_hidden_for_%s_role',
        (role) => {
            authState.role = role;
            const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
            renderToStaticMarkup(
                <QueryClientProvider client={client}>
                    <ProductsPage eyebrow="Administrasi" queryKeyPrefix="manager" />
                </QueryClientProvider>
            );

            const rowActions = crudProps.rowActions as (row: Product) => RowAction[];
            expect(rowActions(productRow).find((action) => action.label === 'Simulasi Margin')).toBeUndefined();

            const formFooter = crudProps.formFooter as (context: {
                values: FormValues;
                editing: Product | null;
                errors: Record<string, string>;
                disabled: boolean;
            }) => ReactNode;
            expect(
                formFooter({
                    values: { price: '1000.00', tiers: [] },
                    editing: productRow,
                    errors: {},
                    disabled: false,
                })
            ).toBeNull();
            expect(api.simulateProduct).not.toHaveBeenCalled();
        }
    );
});
