import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { type ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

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

const typesTabOverride = vi.hoisted(() => ({ force: false }));

vi.mock('react', async (importOriginal) => {
    const actual = await importOriginal<typeof import('react')>();

    return {
        ...actual,
        useState: (initial: unknown) => {
            const pair = actual.useState(initial);

            // The types tab test forces the page tab whose initial state is 'attributes'.
            return [typesTabOverride.force && initial === 'attributes' ? 'types' : pair[0], pair[1]];
        },
    };
});

vi.mock('../../auth/useAuth', () => ({
    useAuth: () => ({ user: { role: 'owner' } }),
}));

vi.mock('../../api/queries', () => {
    const apiMock = {
        branches: vi.fn().mockResolvedValue({ data: [] }),
        attributeTypes: vi.fn().mockResolvedValue({
            data: [],
            links: { first: null, last: null, prev: null, next: null },
            meta: { current_page: 1, last_page: 1, per_page: 20, total: 0 },
        }),
        materials: vi.fn().mockResolvedValue({ data: [], meta: { last_page: 1 } }),
        attributes: vi.fn().mockResolvedValue({ data: [] }),
        admin: {
            createAttribute: vi.fn().mockResolvedValue({}),
            updateAttribute: vi.fn().mockResolvedValue({}),
            createAttributeType: vi.fn().mockResolvedValue({}),
            updateAttributeType: vi.fn().mockResolvedValue({}),
        },
    };

    return {
        api: apiMock,
        fetchAllAttributeTypes: async () =>
            (await apiMock.attributeTypes({ page: 1, per_page: 100 })).data,
    };
});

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
import type { AttributeType, AttributeCollectionResponse, Material } from '../../api/types';
import { attributePayload } from './attributePayload';
import {
    attributeCollectionPage,
    attributeColumns,
    attributeListQueryKey,
    attributeListQueryParams,
    attributeListResetKey,
    attributeTypeColumns,
    attributeTypeFields,
    attributeTypePayload,
    AttributesPage,
    fetchAttributeTypes,
    type AttributeListFilters,
} from './AttributesPage';

function renderAttributes(prefix: 'owner' | 'manager'): string {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    client.setQueryData(['materials', 'all-options'], [
        { id: 'm-1', name: 'Mata Ayam', unit: 'pcs' },
    ]);
    client.setQueryData(['attribute-types'], []);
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

function renderSortedAttributes(prefix: 'owner' | 'manager') {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    const listKey = [prefix, 'attributes', '', '', 1];
    client.setQueryData(listKey, {
        data: [],
        links: { first: null, last: null, prev: null, next: null },
        meta: { current_page: 1, last_page: 1, per_page: 15, total: 0 },
    });
    client.setQueryData(['attribute-types'], []);
    const buildSpy = vi.spyOn(client.getQueryCache(), 'build');

    const html = renderToStaticMarkup(
        <QueryClientProvider client={client}>
            <AttributesPage eyebrow="Administrasi" queryKeyPrefix={prefix} />
        </QueryClientProvider>
    );

    return { html, listKey, buildSpy };
}

describe('AttributesPage material link', () => {
    beforeEach(() => {
        confirmProps.length = 0;
        vi.mocked(api.admin.createAttribute).mockClear();
        vi.mocked(api.admin.updateAttribute).mockClear();
    });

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

    it('test_deactivating_saved_attribute_waits_for_confirmation', async () => {
        renderAttributes('owner');

        const guardSave = crudProps.guardSave as GuardSave;
        const update = crudProps.update as (id: string, values: FormValues) => Promise<unknown>;
        const values: FormValues = {
            name: 'Laminating',
            type: 'finishing',
            price: 1500,
            cost: 700,
            is_active: false,
            material_id: 'm-1',
        };
        let pending: Promise<unknown> | undefined;

        expect(guardSave).toBeTypeOf('function');

        guardSave(values, { id: 'a1', is_active: true }, () => {
            pending = update('a1', values);
        });

        expect(api.admin.updateAttribute).not.toHaveBeenCalled();

        const dialog = confirmProps.find((props) => props.title === 'Nonaktifkan atribut?');
        expect(dialog?.description).toBe(description);
        expect(dialog?.confirmLabel).toBe('Nonaktifkan');

        dialog?.onConfirm();
        await pending;

        expect(api.admin.updateAttribute).toHaveBeenCalledWith('a1', attributePayload(values));
    });

    it('test_activation_and_non_deactivating_attribute_saves_are_immediate', async () => {
        renderAttributes('owner');

        const guardSave = crudProps.guardSave as GuardSave;
        const update = crudProps.update as (id: string, values: FormValues) => Promise<unknown>;
        const values: FormValues = { name: 'Laminating', type: 'finishing', is_active: true };
        let pending: Promise<unknown> | undefined;

        guardSave(values, { id: 'a1', is_active: false }, () => {
            pending = update('a1', values);
        });
        await pending;

        expect(api.admin.updateAttribute).toHaveBeenCalledWith('a1', attributePayload(values));

        const withoutStatus: FormValues = { name: 'Laminating', type: 'finishing' };
        guardSave(withoutStatus, { id: 'a1', is_active: true }, () => {
            pending = update('a1', withoutStatus);
        });
        await pending;

        expect(api.admin.updateAttribute).toHaveBeenCalledWith('a1', attributePayload(withoutStatus));
    });
});

describe('AttributesPage pricing units and usage', () => {
    it('requires an owner branch, hides it on edit, and has no Global option', () => {
        renderAttributes('owner');

        const fields = crudProps.fields as Array<{
            key: string;
            label: string;
            required?: boolean;
            hideOnEdit?: boolean;
            emptyOptionLabel?: string;
            options?: Array<{ value: string; label: string }> | ((row: unknown) => Array<{ value: string; label: string }>);
        }>;
        const branchField = fields.find((field) => field.key === 'branch_id');

        expect(branchField?.required).toBe(true);
        expect(branchField?.hideOnEdit).toBe(true);
        expect(branchField?.emptyOptionLabel ?? '').not.toContain('Global');
        expect(branchField?.emptyOptionLabel ?? '').not.toContain('semua cabang');
    });

    it('adds pricing unit and material usage fields', () => {
        renderAttributes('owner');

        const fields = crudProps.fields as Array<{
            key: string;
            label: string;
            defaultValue?: unknown;
            options?: Array<{ value: string; label: string }>;
            hideWhen?: (values: FormValues) => boolean;
            labelFor?: (values: FormValues) => string;
        }>;
        const pricingField = fields.find((field) => field.key === 'pricing_unit');
        const usageField = fields.find((field) => field.key === 'material_usage_per_unit');

        expect(pricingField?.label).toBe('Satuan harga');
        expect(pricingField?.defaultValue).toBe('per_pcs');
        expect(pricingField?.options?.map((option) => option.value)).toEqual([
            'per_pcs',
            'per_m2',
            'per_sheet',
            'flat',
        ]);
        expect(usageField?.label).toBe('Pemakaian bahan per satuan');
        expect(usageField?.hideWhen?.({ material_id: '' })).toBe(true);
        expect(usageField?.hideWhen?.({ material_id: 'm-1' })).toBe(false);
        expect(usageField?.labelFor?.({ material_id: 'm-1' })).toBe(
            'Pemakaian bahan per satuan (pcs)'
        );
    });

    it('shows the pricing unit and usage columns', () => {
        const columns = attributeColumns([
            { id: 'm-1', name: 'Mata Ayam', unit: 'pcs' } as Material,
        ]);
        const attribute = {
            id: 'a1',
            name: 'Laminating Glossy',
            type: 'finishing',
            type_name: 'Finishing',
            price: '3000.00',
            cost: '1500.00',
            is_active: true,
            branch_id: 'b1',
            branch: { id: 'b1', name: 'Cabang Satu' },
            material_id: 'm-1',
            pricing_unit: 'per_m2',
            material_usage_per_unit: '0.0200',
        };

        const unitColumn = columns.find((column) => column.header === 'Satuan');
        const usageColumn = columns.find((column) => column.header === 'Pemakaian');

        expect(unitColumn).toBeDefined();
        expect(usageColumn).toBeDefined();
        expect(renderToStaticMarkup(<>{unitColumn!.cell(attribute)}</>)).toContain('per m2');
        expect(renderToStaticMarkup(<>{usageColumn!.cell(attribute)}</>)).toContain('0.0200 pcs');
    });

    it('test_branch_column_is_owner_only', () => {
        const ownerColumns = attributeColumns([]);
        const managerColumns = attributeColumns([], true, false);

        expect(ownerColumns.map((column) => column.header)).toContain('Cabang');
        expect(managerColumns.map((column) => column.header)).not.toContain('Cabang');

        const branchColumn = ownerColumns.find((column) => column.header === 'Cabang');
        const attribute = {
            id: 'a1',
            name: 'Laminating Glossy',
            type: 'finishing',
            type_name: 'Finishing',
            price: '3000.00',
            cost: '1500.00',
            is_active: true,
            branch_id: 'b1',
            branch: { id: 'b1', name: 'Cabang Satu' },
            material_id: null,
            pricing_unit: 'per_pcs',
            material_usage_per_unit: null,
        };
        expect(renderToStaticMarkup(<>{branchColumn!.cell(attribute)}</>)).toContain('Cabang Satu');

        const owner = renderSortedAttributes('owner').html;
        expect(owner).toContain('>Cabang</th>');

        const manager = renderSortedAttributes('manager').html;
        expect(manager).not.toContain('>Cabang</th>');
    });

    it('loads owner branches through the shared useBranches selector query', async () => {
        const branchesSpy = vi.spyOn(api, 'branches').mockResolvedValue({
            data: [],
            links: { first: null, last: null, prev: null, next: null },
            meta: { current_page: 1, last_page: 1, per_page: 100, total: 0 },
        });

        try {
            const { buildSpy } = renderSortedAttributes('owner');
            const built = buildSpy.mock.calls
                .map(([, options]) => options as unknown as {
                    queryKey: readonly unknown[];
                    queryFn?: () => Promise<unknown>;
                })
                .find(
                    (entry) =>
                        JSON.stringify(entry.queryKey) === JSON.stringify(['branches', 'selector'])
                );

            expect(built).toBeDefined();
            await built?.queryFn?.();

            expect(branchesSpy).toHaveBeenCalledWith({ per_page: 100 });
        } finally {
            branchesSpy.mockRestore();
        }
    });

    it('test_cost_note_hint_renders', () => {
        renderAttributes('owner');
        const columns = attributeColumns([]);
        const costColumn = columns.find((column) => column.header === 'Biaya');
        const namaColumn = columns.find((column) => column.header === 'Nama');
        const attribute = {
            id: 'a1',
            name: 'Laminating Glossy',
            type: 'finishing',
            type_name: 'Finishing',
            price: '3000.00',
            cost: '5000.00',
            is_active: true,
            branch_id: 'b1',
            branch: { id: 'b1', name: 'Cabang Satu' },
            material_id: null,
            pricing_unit: 'per_pcs',
            material_usage_per_unit: null,
        };

        expect(costColumn).toBeDefined();
        const excess = renderToStaticMarkup(<>{costColumn!.cell(attribute)}</>);
        expect(excess).toContain('Biaya dasar lebih besar dari harga dasar — cek kembali');
        expect(excess).toContain('text-warning');

        const noExcess = renderToStaticMarkup(
            <>{costColumn!.cell({ ...attribute, cost: '3000.00' })}</>
        );
        expect(noExcess).not.toContain('Biaya dasar lebih besar dari harga dasar');

        expect(namaColumn).toBeDefined();
        const mobileExcess = renderToStaticMarkup(<>{namaColumn!.cell(attribute)}</>);
        expect(mobileExcess).toContain('Biaya dasar lebih besar dari harga dasar — cek kembali');
        expect(mobileExcess).toContain('md:hidden');
        const mobileNoExcess = renderToStaticMarkup(
            <>{namaColumn!.cell({ ...attribute, cost: '3000.00' })}</>
        );
        expect(mobileNoExcess).not.toContain('Biaya dasar lebih besar dari harga dasar');

        const fields = crudProps.fields as Array<{
            key: string;
            type?: string;
            render?: (values: FormValues) => ReactNode;
        }>;
        const hint = fields.find((field) => field.key === 'base_cost_hint');
        expect(hint?.type).toBe('custom');
        expect(hint?.render).toBeTypeOf('function');

        const hintExcess = renderToStaticMarkup(
            <>{hint!.render!({ price: '3000', cost: '5000' })}</>
        );
        expect(hintExcess).toContain('Biaya dasar lebih besar dari harga dasar — cek kembali');
        expect(
            renderToStaticMarkup(<>{hint!.render!({ price: '3000', cost: '3000' })}</>)
        ).toBe('');
    });

    it('test_attribute_form_requires_usage_when_material_selected', () => {
        renderAttributes('owner');

        const fields = crudProps.fields as Array<{
            key: string;
            required?: boolean;
            min?: string | number;
            step?: string | number;
            onChange?: (value: FormValues[string], values: FormValues) => FormValues | void;
        }>;
        const usageField = fields.find((field) => field.key === 'material_usage_per_unit');
        const materialField = fields.find((field) => field.key === 'material_id');

        expect(usageField?.required).toBe(true);
        expect(usageField?.min).toBe('0.0001');
        expect(usageField?.step).toBe('0.0001');

        expect(
            materialField?.onChange?.('m-1', { material_id: '', material_usage_per_unit: '' })
        ).toEqual({ material_id: 'm-1', material_usage_per_unit: '1' });
        expect(
            materialField?.onChange?.('m-1', { material_id: '', material_usage_per_unit: '0.5' })
        ).toEqual({ material_id: 'm-1', material_usage_per_unit: '0.5' });
        expect(
            materialField?.onChange?.('', { material_id: 'm-1', material_usage_per_unit: '1' })
        ).toEqual({ material_id: '', material_usage_per_unit: '' });
    });

    it('sends pricing_unit and material usage in the owner create payload', async () => {
        renderAttributes('owner');

        const create = crudProps.create as (values: FormValues) => Promise<unknown>;
        await create({
            name: 'Laminating Glossy',
            type: 'finishing',
            branch_id: 'b1',
            material_id: 'm-1',
            pricing_unit: 'per_m2',
            material_usage_per_unit: '0.0200',
            price: 3000,
            cost: 1500,
            is_active: true,
        });

        expect(api.admin.createAttribute).toHaveBeenCalledWith(
            expect.objectContaining({
                branch_id: 'b1',
                pricing_unit: 'per_m2',
                material_usage_per_unit: 0.02,
            })
        );
    });
});

describe('AttributesPage invalidation', () => {
    it('test_attribute_create_and_update_invalidate_the_attributes_prefix', async () => {
        const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
        const invalidateSpy = vi.spyOn(client, 'invalidateQueries');

        client.setQueryData(['materials', 'all-options'], [
            { id: 'm-1', name: 'Mata Ayam', unit: 'pcs' },
        ]);
        client.setQueryData(['attribute-types'], []);
        client.setQueryData(['owner', 'attributes'], { data: [] });

        renderToStaticMarkup(
            <QueryClientProvider client={client}>
                <AttributesPage eyebrow="Administrasi" queryKeyPrefix="owner" />
            </QueryClientProvider>
        );

        const values: FormValues = {
            name: 'Laminating Glossy',
            type: 'finishing',
            branch_id: 'b1',
            material_id: 'm-1',
            pricing_unit: 'per_m2',
            material_usage_per_unit: '0.0200',
            price: 3000,
            cost: 1500,
            is_active: true,
        };

        await (crudProps.create as (values: FormValues) => Promise<unknown>)(values);
        expect(invalidateSpy).toHaveBeenCalledWith({ queryKey: ['attributes'] });

        invalidateSpy.mockClear();
        await (crudProps.update as (id: string, values: FormValues) => Promise<unknown>)(
            'a1',
            values
        );
        expect(invalidateSpy).toHaveBeenCalledWith({ queryKey: ['attributes'] });
    });
});

describe('AttributesPage sorting', () => {
    it('pins column sort keys to the backend allow-lists', () => {
        expect(attributeColumns([]).map((column) => column.sortKey ?? null)).toEqual([
            'name',
            null,
            null,
            null,
            null,
            null,
            'price',
            'cost',
            'is_active',
        ]);
        expect(attributeTypeColumns.map((column) => column.sortKey ?? null)).toEqual([
            'name',
            'slug',
            null,
            'sort_order',
            'is_active',
        ]);
    });

    it('forwards page, sort and direction from the attribute types queryFn and preserves the envelope', async () => {
        const envelope = {
            data: [
                {
                    id: 'at1',
                    name: 'Finishing',
                    slug: 'finishing',
                    sort_order: 1,
                    is_active: true,
                },
            ],
            links: { first: null, last: null, prev: null, next: null },
            meta: { current_page: 2, last_page: 4, per_page: 20, total: 70 },
        };
        const attributeTypesSpy = vi.spyOn(api, 'attributeTypes').mockResolvedValue(envelope);

        try {
            const result = await fetchAttributeTypes({ page: 2, sort: 'slug', direction: 'desc' });

            expect(result).toEqual(envelope);
            expect(attributeTypesSpy).toHaveBeenCalledTimes(1);
            expect(attributeTypesSpy.mock.calls[0][0]).toEqual({
                page: 2,
                sort: 'slug',
                direction: 'desc',
            });
        } finally {
            attributeTypesSpy.mockRestore();
        }
    });

    it('offers sort buttons only on approved attribute columns for owner and manager', () => {
        for (const prefix of ['owner', 'manager'] as const) {
            const { html } = renderSortedAttributes(prefix);

            expect(html).toMatch(/<button[^>]*aria-label="Urutkan Nama"/);
            expect(html).toMatch(/<button[^>]*aria-label="Urutkan Harga"/);
            expect(html).toMatch(/<button[^>]*aria-label="Urutkan Biaya"/);
            expect(html).toMatch(/<button[^>]*aria-label="Urutkan Status"/);
            expect(html).not.toContain('Urutkan Tipe');
            expect(html).not.toContain('Urutkan Cabang');
            expect(html).not.toContain('Urutkan Bahan');
            expect(html).not.toContain('Urutkan Aksi');
            expect(html).toMatch(/>Tipe<\/th>/);
            expect(html).toMatch(/>Bahan<\/th>/);
            if (prefix === 'owner') {
                expect(html).toContain('>Cabang</th>');
            } else {
                expect(html).not.toContain('>Cabang</th>');
            }
            expect(html.match(/aria-sort=/g)).toHaveLength(4);
            expect(html.match(/aria-sort="none"/g)).toHaveLength(4);
        }
    });

    it('forwards table query params from the attributes list queryFn', async () => {
        const attributesSpy = vi.spyOn(api, 'attributes').mockResolvedValue({ data: [] });

        try {
            const { listKey, buildSpy } = renderSortedAttributes('owner');
            const built = buildSpy.mock.calls
                .map(([, options]) => options as unknown as {
                    queryKey: readonly unknown[];
                    queryFn?: () => Promise<unknown>;
                })
                .find((entry) => JSON.stringify(entry.queryKey) === JSON.stringify(listKey));

            expect(built?.queryFn).toBeTypeOf('function');
            await built?.queryFn?.();

            expect(attributesSpy).toHaveBeenCalledTimes(1);
            expect(Object.keys(attributesSpy.mock.calls[0][0]!).sort()).toEqual([
                'direction',
                'page',
                'per_page',
                'sort',
            ]);
        } finally {
            attributesSpy.mockRestore();
        }
    });
});

describe('AttributesPage filters, pagination, and allow_multiple', () => {
    it('renders search, type, status, and owner-only branch filters', () => {
        const ownerHtml = renderAttributes('owner');

        expect(ownerHtml).toContain('Cari atribut');
        expect(ownerHtml).toContain('Semua tipe');
        expect(ownerHtml).toContain('Semua status');
        expect(ownerHtml).toContain('Semua cabang');

        const managerHtml = renderAttributes('manager');
        expect(managerHtml).toContain('Cari atribut');
        expect(managerHtml).not.toContain('Semua cabang');
    });

    it('builds query params, keys, and reset keys for attribute filters', () => {
        const filters: AttributeListFilters = {
            search: 'glossy',
            type: 'finishing',
            status: '1',
            branchId: 'b1',
            isOwner: true,
        };
        const managerFilters: AttributeListFilters = { ...filters, isOwner: false };

        expect(attributeListQueryParams(filters, { page: 2, sort: 'name', direction: 'asc' })).toMatchObject({
            page: 2,
            per_page: 20,
            search: 'glossy',
            type: 'finishing',
            is_active: '1',
            branch_id: 'b1',
            sort: 'name',
            direction: 'asc',
        });
        expect(attributeListQueryParams(managerFilters, { page: 1 })).not.toHaveProperty('branch_id');
        expect(attributeListQueryKey('owner', filters)).not.toEqual(
            attributeListQueryKey('owner', { ...filters, branchId: 'b2' })
        );
        expect(attributeListResetKey(filters)).not.toBe(
            attributeListResetKey({ ...filters, status: '0' })
        );
    });

    it('maps unpaginated and paginated attribute list responses', () => {
        const attribute = {
            id: 'a1',
            name: 'Glossy',
            type: 'finishing',
            type_name: 'Finishing',
            price: '3000.00',
            cost: '1500.00',
            is_active: true,
            branch_id: 'b1',
            branch: { id: 'b1', name: 'Cabang Satu' },
            material_id: null,
            pricing_unit: 'per_pcs',
            material_usage_per_unit: null,
        };
        const paginated: AttributeCollectionResponse = {
            data: [attribute],
            links: { first: null, last: null, prev: null, next: 'next-url' },
            meta: { current_page: 2, last_page: 4, per_page: 20, total: 70 },
        };

        const unpaginatedPage = attributeCollectionPage({ data: [attribute] });
        expect(unpaginatedPage.data).toEqual([attribute]);
        expect(unpaginatedPage.meta.last_page).toBe(1);
        expect(unpaginatedPage.meta.total).toBe(1);

        const paginatedPage = attributeCollectionPage(paginated);
        expect(paginatedPage.data).toEqual([attribute]);
        expect(paginatedPage.meta).toEqual(paginated.meta);
        expect(paginatedPage.links).toEqual(paginated.links);
    });

    it('renders pagination for a paginated response and requests page with per_page', async () => {
        const attribute = {
            id: 'a1',
            name: 'Glossy',
            type: 'finishing',
            type_name: 'Finishing',
            price: '3000.00',
            cost: '1500.00',
            is_active: true,
            branch_id: 'b1',
            branch: { id: 'b1', name: 'Cabang Satu' },
            material_id: null,
            pricing_unit: 'per_pcs',
            material_usage_per_unit: null,
        };
        const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
        client.setQueryData(['materials', 'all-options'], []);
        client.setQueryData(['attribute-types'], []);
        client.setQueryData(['owner', 'attributes', '', '', 1], {
            data: [attribute],
            links: { first: null, last: null, prev: null, next: null },
            meta: { current_page: 1, last_page: 2, per_page: 20, total: 30 },
        });

        const html = renderToStaticMarkup(
            <QueryClientProvider client={client}>
                <AttributesPage eyebrow="Administrasi" queryKeyPrefix="owner" />
            </QueryClientProvider>
        );

        expect(html).toContain('Glossy');
        expect(html).toContain('Halaman berikutnya');
        expect(html).toContain('Menampilkan 1–20 dari 30');

        const attributesSpy = vi.spyOn(api, 'attributes').mockResolvedValue({
            data: [attribute],
            links: { first: null, last: null, prev: null, next: null },
            meta: { current_page: 2, last_page: 2, per_page: 20, total: 30 },
        });

        try {
            const queryFn = crudProps.queryFn as (params: {
                page: number;
                sort?: string;
                direction?: 'asc' | 'desc';
            }) => Promise<{ data: unknown[]; meta: { current_page: number; last_page: number } }>;

            const page = await queryFn({ page: 2, sort: 'name', direction: 'desc' });

            expect(attributesSpy).toHaveBeenCalledWith(
                expect.objectContaining({
                    page: 2,
                    per_page: 20,
                    sort: 'name',
                    direction: 'desc',
                })
            );
            expect(page.meta.current_page).toBe(2);
            expect(page.meta.last_page).toBe(2);
        } finally {
            attributesSpy.mockRestore();
        }
    });

    it('exposes allow_multiple type field, column, and create/update payloads', () => {
        const typeFixture: AttributeType = {
            id: 'at1',
            name: 'Finishing',
            slug: 'finishing',
            sort_order: 1,
            is_active: true,
            allow_multiple: true,
        };
        const allowMultipleField = attributeTypeFields.find(
            (field) => field.key === 'allow_multiple'
        );

        expect(allowMultipleField).toMatchObject({
            type: 'checkbox',
            defaultValue: false,
        });
        expect(allowMultipleField?.getValue?.({ ...typeFixture, allow_multiple: true })).toBe(true);

        const allowMultipleColumn = attributeTypeColumns.find(
            (column) => column.header === 'Boleh pilih banyak'
        );
        expect(allowMultipleColumn).toBeDefined();
        expect(renderToStaticMarkup(<>{allowMultipleColumn!.cell(typeFixture)}</>)).toContain('Ya');
        expect(
            renderToStaticMarkup(
                <>{allowMultipleColumn!.cell({ ...typeFixture, allow_multiple: false })}</>
            )
        ).toContain('Tidak');

        expect(
            attributeTypePayload({
                name: 'Finishing',
                sort_order: '2',
                is_active: true,
                allow_multiple: true,
            })
        ).toEqual({
            name: 'Finishing',
            sort_order: 2,
            is_active: true,
            allow_multiple: true,
        });
        expect(
            attributeTypePayload({
                name: 'Cut',
                sort_order: '',
                is_active: false,
                allow_multiple: false,
            })
        ).toEqual({
            name: 'Cut',
            sort_order: undefined,
            is_active: false,
            allow_multiple: false,
        });
    });
});

describe('AttributesPage types tab server pagination', () => {
    beforeEach(() => {
        typesTabOverride.force = false;
    });

    afterEach(() => {
        typesTabOverride.force = false;
    });

    it('renders real pagination controls from the envelope without paginated={false}', () => {
        const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
        client.setQueryData(['materials', 'all-options'], []);
        client.setQueryData(['attribute-types'], []);
        client.setQueryData(['attribute-types', '', '', 1], {
            data: [
                {
                    id: 'at1',
                    name: 'Finishing',
                    slug: 'finishing',
                    sort_order: 1,
                    is_active: true,
                    allow_multiple: true,
                },
            ],
            links: { first: null, last: null, prev: null, next: null },
            meta: { current_page: 1, last_page: 3, per_page: 20, total: 45 },
        });

        typesTabOverride.force = true;

        const html = renderToStaticMarkup(
            <QueryClientProvider client={client}>
                <AttributesPage eyebrow="Administrasi" queryKeyPrefix="owner" />
            </QueryClientProvider>
        );

        expect(html).toContain('Daftar tipe atribut');
        expect(html).toContain('Menampilkan 1–20 dari 45');
        expect(html).toContain('Halaman berikutnya');
        expect(crudProps.paginated).toBeUndefined();
        expect(crudProps.queryFn).toBe(fetchAttributeTypes);
    });

    it('feeds type filter and form options from the full all-pages list (>20 types)', () => {
        const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
        const manyTypes = Array.from({ length: 25 }, (_, index) => ({
            id: `at${index + 1}`,
            name: index === 24 ? 'Tipe Terakhir' : `Tipe ${index + 1}`,
            slug: `tipe-${index + 1}`,
            sort_order: index + 1,
            is_active: true,
        }));
        client.setQueryData(['materials', 'all-options'], []);
        client.setQueryData(['attribute-types'], manyTypes);
        client.setQueryData([ 'owner', 'attributes'], {
            data: [],
            links: { first: null, last: null, prev: null, next: null },
            meta: { current_page: 1, last_page: 1, per_page: 20, total: 0 },
        });

        const html = renderToStaticMarkup(
            <QueryClientProvider client={client}>
                <AttributesPage eyebrow="Administrasi" queryKeyPrefix="owner" />
            </QueryClientProvider>
        );

        expect(html).toContain('Tipe Terakhir');

        const fields = crudProps.fields as Array<{
            key: string;
            options?: (row: unknown) => Array<{ value: string; label: string }>;
        }>;
        const typeField = fields.find((field) => field.key === 'type');
        const options = typeField?.options?.(null) ?? [];

        expect(options).toHaveLength(25);
        expect(options[24]).toEqual({ value: 'tipe-25', label: 'Tipe Terakhir' });
    });
});
