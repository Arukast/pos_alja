import type { ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { api } from '../../api/queries';
import type { Attribute, AttributeType, Material, Product } from '../../api/types';
import type { RowAction } from '../../components/ui/RowActions';
import { CopyProductModal } from './ProductsPage';

type CopyMutation = {
    mutationFn: (payload: {
        branch_ids: string[];
        auto_copy_attributes?: boolean;
        on_duplicate?: 'fail' | 'skip';
    }) => Promise<unknown>;
    onSuccess: (result: unknown) => void;
    onError: (error: unknown) => void;
};

const branchOne = {
    id: 'b1',
    name: 'Cabang Satu',
    code: null,
    address: null,
    phone: null,
    is_active: true,
    reseller_discount_percent: '0.00',
    settings: null,
};
const branchTwo = { ...branchOne, id: 'b2', name: 'Cabang Dua' };

const { responses, captured, auth, invalidateQueries } = vi.hoisted(() => ({
    responses: new Map<string, unknown>(),
    captured: {
        fields: [] as Array<{
            key: string;
            label: string;
            type?: string;
            hint?: string;
            options?: Array<{ value: string; label: string }>
                | ((row: unknown, values: Record<string, unknown>) => Array<{ value: string; label: string }>);
            render?: (values: Record<string, unknown>) => ReactNode;
        }>,
        columns: [] as Array<{ header: string; cell: (row: Product) => ReactNode }>,
        rowActions: null as null | ((row: Product) => RowAction[]),
        create: null as null | ((values: Record<string, unknown>) => Promise<unknown>),
        readOnly: undefined as boolean | undefined,
        mutation: null as CopyMutation | null,
    },
    auth: {
        current: {
            role: 'manager',
            branch: { id: 'b1', name: 'Cabang Satu', code: null },
        } as { role: string; branch: { id: string; name: string; code: string | null } | null },
    },
    invalidateQueries: vi.fn(),
}));

vi.mock('../../auth/useAuth', () => ({
    useAuth: () => ({ user: auth.current }),
}));

vi.mock('@tanstack/react-query', async () => {
    const actual = await vi.importActual<typeof import('@tanstack/react-query')>(
        '@tanstack/react-query'
    );

    return {
        ...actual,
        useQueryClient: () => ({ invalidateQueries }),
        useQuery: ({ queryKey, enabled }: { queryKey: unknown[]; enabled?: boolean }) => ({
            data: enabled === false ? undefined : responses.get(JSON.stringify(queryKey)),
            isPending: false,
            isError: false,
        }),
        useMutation: (config: CopyMutation) => {
            captured.mutation = config;
            return { isPending: false, mutate: vi.fn() };
        },
    };
});

vi.mock('../../components/admin/CrudPage', () => ({
    CrudPage: ({
        fields,
        columns,
        rowActions,
        create,
        readOnly,
    }: {
        fields: Array<{
            key: string;
            label: string;
            type?: string;
            options?: Array<{ value: string; label: string }>
                | ((row: unknown, values: Record<string, unknown>) => Array<{ value: string; label: string }>);
            render?: (values: Record<string, unknown>) => ReactNode;
        }>;
        columns: Array<{ header: string; cell: (row: Product) => ReactNode }>;
        rowActions?: (row: Product) => RowAction[];
        create?: (values: Record<string, unknown>) => Promise<unknown>;
        readOnly?: boolean;
    }) => {
        captured.fields = fields;
        captured.columns = columns;
        captured.rowActions = rowActions ?? null;
        captured.create = create ?? null;
        captured.readOnly = readOnly;

        const resolveOptions = (field: (typeof fields)[number]) =>
            typeof field.options === 'function' ? field.options(null, {}) : field.options ?? [];

        return (
            <div>
                {fields
                    .filter((field) => field.type === 'multiselect')
                    .map((field) => {
                        const options = resolveOptions(field);

                        return (
                            <div key={field.key}>
                                <span>{field.label}</span>
                                {options.length === 0 ? (
                                    <span>Belum ada pilihan.</span>
                                ) : (
                                    options.map((option) => (
                                        <span key={option.value}>{option.label}</span>
                                    ))
                                )}
                            </div>
                        );
                    })}
            </div>
        );
    },
}));

import { ManagerProductsPage } from '../manager/AdminPages';
import { OwnerProductsPage } from '../owner/AdminPages';

const material: Material = {
    id: 'm1',
    name: 'Kain Katun',
    type: 'roll',
    dimensions: null,
    unit: 'meter',
    cost: '1000',
    price: '2000',
    is_active: true,
    category: null,
    current_stock: null,
    min_stock: null,
    is_low_stock: null,
    stocks: [],
};
const attributeType: AttributeType = {
    id: 'at1',
    name: 'Finishing',
    slug: 'finishing',
    sort_order: 1,
    is_active: true,
};
const attribute: Attribute = {
    id: 'a1',
    name: 'Glossy',
    type: 'finishing',
    type_name: 'Finishing',
    price: '500',
    cost: '250',
    is_active: true,
    branch_id: 'b1',
    branch: { id: 'b1', name: 'Cabang Satu' },
    pricing_unit: 'per_pcs',
    material_id: null,
};
const product: Product = {
    id: 'p1',
    name: 'Spanduk',
    selling_unit: 'pcs',
    price: '0.00',
    branch_id: 'b1',
    branch_name: 'Cabang Satu',
    is_active: true,
    category: null,
    materials: [{ id: material.id, name: material.name, yield_quantity: '1' }],
    material_ids: ['m1'],
    requires_material: true,
    requires_design: true,
    uses_attributes: true,
    attribute_types: [attributeType],
    attribute_type_ids: ['at1'],
    compatible_attributes: [attribute],
    attribute_ids: ['a1'],
    tiers: [],
};

beforeEach(() => {
    auth.current = { role: 'manager', branch: { id: 'b1', name: 'Cabang Satu', code: null } };
    captured.mutation = null;
    invalidateQueries.mockClear();
    responses.set(JSON.stringify(['materials', 'all-options']), [material]);
    responses.set(JSON.stringify(['attribute-types', 'product-options']), [attributeType]);
    responses.set(JSON.stringify(['attributes', 'product-options']), { data: [attribute] });
    responses.set(JSON.stringify(['branches', 'selector']), { data: [branchOne, branchTwo] });
    responses.set(JSON.stringify(['manager', 'products', '', '', '', 1]), { data: [product] });
});

afterEach(() => {
    vi.restoreAllMocks();
});

describe('read-only product modal compatibility options', () => {
    it('renders stored material and attribute option labels instead of the empty message', () => {
        const html = renderToStaticMarkup(<ManagerProductsPage />);

        expect(html).toContain('Kain Katun');
        expect(html).toContain('Finishing');
        expect(html).toContain('Glossy · Finishing · per pcs');
        expect(html).toContain('Tipe atribut wajib');
    });

    it('keeps stored attribute selections visible when the type filter would hide them', () => {
        renderToStaticMarkup(<ManagerProductsPage />);

        const attributeField = captured.fields.find((field) => field.key === 'attribute_ids');
        const optionsFor = attributeField?.options;

        expect(optionsFor).toBeTypeOf('function');

        const options = (optionsFor as (
            row: unknown,
            values: Record<string, unknown>
        ) => Array<{ value: string; label: string }>)(product, {
            branch_id: 'b1',
            attribute_type_ids: [],
            attribute_ids: ['a1'],
        });

        expect(options.map((option) => option.value)).toContain('a1');
        expect(options.map((option) => option.label)).toContain('Glossy · Finishing · per pcs');
    });

    it('shows the base cost hint only when base cost exceeds base price', () => {
        renderToStaticMarkup(<ManagerProductsPage />);

        const hint = captured.fields.find((field) => field.key === 'base_cost_hint');
        expect(hint?.render).toBeTypeOf('function');

        const renderHint = hint!.render!;
        const excess = renderToStaticMarkup(renderHint({ price: '100000', cost: '150000' }));
        expect(excess).toContain('Biaya dasar lebih besar dari harga dasar — cek kembali');

        const equal = renderToStaticMarkup(renderHint({ price: '100000', cost: '100000' }));
        expect(equal).toBe('');

        const zero = renderToStaticMarkup(renderHint({ price: '0.00', cost: '0.00' }));
        expect(zero).toBe('');
    });

    it('manager form is editable, omits the branch field, and sends the session branch', async () => {
        renderToStaticMarkup(<ManagerProductsPage />);

        expect(captured.readOnly).toBeFalsy();
        expect(captured.fields.find((field) => field.key === 'branch_id')).toBeUndefined();

        const createSpy = vi.spyOn(api.admin, 'createProduct').mockResolvedValue({ product });
        await captured.create!({ name: 'Spanduk', price: '1.00', cost: '1.00' });
        expect(createSpy).toHaveBeenCalledWith(expect.objectContaining({ branch_id: 'b1' }));
    });

    it('owner form has a branch select and column, and submits the chosen branch', async () => {
        auth.current = { role: 'owner', branch: null };
        renderToStaticMarkup(<OwnerProductsPage />);

        const branchField = captured.fields.find((field) => field.key === 'branch_id');
        expect(branchField?.label).toBe('Cabang');
        expect(branchField?.hint).toBe('Mengganti cabang mengosongkan pilihan atribut.');
        expect(branchField?.options).toEqual([
            { value: 'b1', label: 'Cabang Satu' },
            { value: 'b2', label: 'Cabang Dua' },
        ]);

        const cabang = captured.columns.find((column) => column.header === 'Cabang');
        expect(
            renderToStaticMarkup(cabang!.cell({ ...product, branch_name: 'Cabang Dua' }))
        ).toContain('Cabang Dua');

        const salin = captured.rowActions!(product).find((action) => action.label === 'Salin');
        expect(salin).toBeDefined();
        expect(salin!.ariaLabel).toBe('Salin Spanduk');

        const createSpy = vi.spyOn(api.admin, 'createProduct').mockResolvedValue({ product });
        await captured.create!({ name: 'Spanduk', branch_id: 'b2', price: '1.00', cost: '1.00' });
        expect(createSpy).toHaveBeenCalledWith(expect.objectContaining({ branch_id: 'b2' }));
    });

    it('copy modal posts selected branch ids and invalidates catalog queries', async () => {
        const onClose = vi.fn();
        const onNotice = vi.fn();
        const html = renderToStaticMarkup(
            <CopyProductModal
                product={product}
                queryKeyPrefix="owner"
                onClose={onClose}
                onNotice={onNotice}
            />
        );

        expect(html).not.toContain('Cabang Satu');
        expect(html).toContain('Cabang Dua');
        expect(html).toContain('Otomatis salin atribut yang belum ada');
        expect(html).toContain('Gagal jika sudah ada');
        expect(html).toContain('Lewati yang sudah ada');
        expect(html).toContain('Salin');

        const config = captured.mutation;
        expect(config).not.toBeNull();

        const copySpy = vi.spyOn(api, 'copyProductMulti').mockResolvedValue({
            products: [product],
            skipped: [],
        });
        await config!.mutationFn({
            branch_ids: ['b2'],
            auto_copy_attributes: true,
            on_duplicate: 'fail',
        });
        expect(copySpy).toHaveBeenCalledWith('p1', {
            branch_ids: ['b2'],
            auto_copy_attributes: true,
            on_duplicate: 'fail',
        });

        config!.onSuccess({ products: [product], skipped: [] });
        expect(invalidateQueries).toHaveBeenCalledWith({ queryKey: ['products'] });
        expect(invalidateQueries).toHaveBeenCalledWith({ queryKey: ['owner', 'products'] });
        expect(invalidateQueries).toHaveBeenCalledWith({ queryKey: ['attributes'] });
        expect(invalidateQueries).toHaveBeenCalledWith({ queryKey: ['owner', 'attributes'] });
        expect(invalidateQueries).toHaveBeenCalledWith({ queryKey: ['manager', 'attributes'] });
        expect(invalidateQueries).toHaveBeenCalledWith({
            queryKey: ['attribute-types', 'product-options'],
        });
        expect(invalidateQueries).toHaveBeenCalledWith({ queryKey: ['categories'] });
        expect(invalidateQueries).toHaveBeenCalledWith({ queryKey: ['owner', 'categories'] });
        expect(invalidateQueries).toHaveBeenCalledWith({ queryKey: ['manager', 'categories'] });
        expect(invalidateQueries).toHaveBeenCalledWith({ queryKey: ['quote-options'] });
        expect(onClose).toHaveBeenCalled();

        config!.onError(new Error('Gagal menyalin'));
        expect(onNotice).toHaveBeenCalledWith({
            message: 'Gagal menyalin',
            tone: 'error',
        });
    });
});
