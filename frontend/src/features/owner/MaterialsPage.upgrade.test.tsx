import type { ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import type { Branch, Category, Material, MaterialStock } from '../../api/types';
import type { RowAction } from '../../components/ui/RowActions';

type CrudPageProps = {
    fields: Array<{
        key: string;
        label: string;
        type?: string;
        options?: Array<{ value: string; label: string }>;
        emptyOptionLabel?: string;
        min?: string | number;
        max?: string | number;
        step?: string | number;
        defaultValue?: unknown;
        hideOnEdit?: boolean;
        getValue?: (row: Material) => unknown;
        render?: (values: Record<string, unknown>) => ReactNode;
    }>;
    columns: Array<{ header: string; cell: (row: Material) => ReactNode }>;
    rowActions?: (row: Material) => RowAction[];
    toolbar?: ReactNode;
    queryKey: readonly unknown[];
    pageResetKey?: unknown;
    queryFn: (params: {
        page: number;
        sort?: string;
        direction?: 'asc' | 'desc';
    }) => Promise<unknown>;
    create?: (values: Record<string, unknown>) => Promise<unknown>;
    update?: (id: string, values: Record<string, unknown>) => Promise<unknown>;
};

type MutationConfig = {
    mutationFn: (data: unknown) => Promise<unknown>;
    onSuccess: (response?: unknown) => void;
    onError?: (error: unknown) => void;
};

type QueryConfig = {
    queryKey: unknown[];
    queryFn?: () => Promise<unknown>;
    enabled?: boolean;
};

type ButtonProps = {
    children?: ReactNode;
    onClick?: () => void;
    disabled?: boolean;
    loading?: boolean;
    'aria-label'?: string;
    [key: string]: unknown;
};

const state = vi.hoisted(() => ({
    auth: {
        current: { role: 'owner', branch: null } as {
            role: string;
            branch: { id: string; name: string; code: string | null } | null;
        },
    },
    crud: null as CrudPageProps | null,
    queries: [] as QueryConfig[],
    mutations: [] as MutationConfig[],
    mutationMutates: [] as Array<ReturnType<typeof vi.fn>>,
    invalidateQueries: vi.fn(),
    buttons: [] as ButtonProps[],
    pendingMutations: [] as boolean[],
    modals: [] as Array<{ onClose: () => void }>,
    similar: { data: [] as Material[] },
    categories: [] as Category[],
    branches: [] as Branch[],
    api: {
        materials: vi.fn(),
        categories: vi.fn(),
        setMaterialBranchPrice: vi.fn(),
        copyMaterial: vi.fn(),
        admin: {
            createMaterial: vi.fn(),
            updateMaterial: vi.fn(),
            similarMaterials: vi.fn(),
            setMaterialActive: vi.fn(),
            setMaterialBranchAvailability: vi.fn(),
            setMaterialMinimumStock: vi.fn(),
            activateMaterial: vi.fn(),
        },
    },
}));

vi.mock('../../auth/useAuth', () => ({
    useAuth: () => ({ user: state.auth.current }),
}));

vi.mock('../../hooks/useBranches', () => ({
    useBranches: () => ({
        data: { data: state.branches },
        isLoading: false,
        isError: false,
    }),
}));

vi.mock('../../api/queries', () => ({
    api: state.api,
    fetchAllCategories: async () =>
        (await state.api.categories({ page: 1, per_page: 100 })).data,
}));

vi.mock('@tanstack/react-query', async (importOriginal) => {
    const actual = await importOriginal<typeof import('@tanstack/react-query')>();

    return {
        ...actual,
        useQueryClient: () => ({ invalidateQueries: state.invalidateQueries }),
        useQuery: (config: QueryConfig) => {
            state.queries.push(config);

            if (config.queryKey[0] === 'categories') {
                return {
                    data: state.categories,
                    isLoading: false,
                    isError: false,
                    isPending: false,
                };
            }

            if (config.queryKey[1] === 'similar') {
                return {
                    data: { data: state.similar.data },
                    isLoading: false,
                    isError: false,
                    isPending: false,
                };
            }

            return {
                data: undefined,
                isLoading: false,
                isError: false,
                isPending: false,
            };
        },
        useMutation: (config: MutationConfig) => {
            const mutate = vi.fn();
            const index = state.mutations.length;

            state.mutations.push(config);
            state.mutationMutates.push(mutate);

            return {
                isPending: state.pendingMutations[index] ?? false,
                mutate,
                variables: undefined,
            };
        },
    };
});

vi.mock('../../components/admin/CrudPage', () => ({
    CrudPage: (props: CrudPageProps) => {
        state.crud = props;

        return <div>{props.toolbar}</div>;
    },
}));

vi.mock('../../components/ui/Button', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../../components/ui/Button')>();

    return {
        ...actual,
        Button: (props: ButtonProps) => {
            state.buttons.push(props);

            return (
                <button
                    type="button"
                    aria-label={props['aria-label']}
                    disabled={Boolean(props.disabled || props.loading)}
                    onClick={props.onClick}
                >
                    {props.children}
                </button>
            );
        },
    };
});

vi.mock('../../components/ui/Modal', () => ({
    Modal: (props: {
        onClose: () => void;
        title?: string;
        description?: string;
        children?: ReactNode;
        footer?: ReactNode;
    }) => {
        state.modals.push({ onClose: props.onClose });

        return (
            <div data-modal-title={props.title}>
                {props.description ? <p>{props.description}</p> : null}
                {props.children}
                {props.footer}
            </div>
        );
    },
}));

vi.mock('react-router', () => ({
    Link: ({ to, children, ...props }: { to: string; children?: ReactNode }) => (
        <a href={to} {...props}>
            {children}
        </a>
    ),
}));

import { SimilarMaterialHint } from '../catalog/SimilarMaterialHint';
import {
    MaterialBranchPriceModal,
    OwnerMaterialsPage,
    initialMaterialFilterState,
    materialFilterParams,
    materialPayload,
} from './AdminPages';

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
const branchTwo = { ...branchOne, id: 'b2', name: 'Cabang Dua' };

const stock = (branchId: string, overrides: Partial<MaterialStock> = {}): MaterialStock => ({
    branch_id: branchId,
    branch_name: branchId === 'b1' ? 'Cabang Satu' : 'Cabang Dua',
    current_stock: '10',
    min_stock: '2',
    price: null,
    cost: null,
    is_active: true,
    is_low_stock: false,
    ...overrides,
});

const material = (overrides: Partial<Material> = {}): Material => ({
    id: 'm1',
    name: 'Kain Katun',
    type: 'roll',
    dimensions: '120 cm',
    unit: 'm2',
    cost: '150000',
    price: '100000',
    is_active: true,
    category: { id: 'c1', name: 'Kertas', is_active: true },
    purchase_unit: 'roll',
    conversion_factor: '224.0000',
    current_stock: null,
    min_stock: null,
    is_low_stock: null,
    stocks: [],
    ...overrides,
});

const page = <T,>(data: T[]) => ({
    data,
    links: { first: null, last: null, prev: null, next: null },
    meta: { current_page: 1, last_page: 1, per_page: 20, total: data.length },
});

beforeEach(() => {
    state.auth.current = { role: 'owner', branch: null };
    state.crud = null;
    state.queries.length = 0;
    state.mutations.length = 0;
    state.mutationMutates.length = 0;
    state.buttons.length = 0;
    state.pendingMutations.length = 0;
    state.modals.length = 0;
    state.invalidateQueries.mockClear();
    state.similar.data = [];
    state.categories = [
        { id: 'c1', name: 'Kertas', description: null, is_active: true },
        { id: 'c2', name: 'Kain', description: null, is_active: true },
    ];
    state.branches = [branchOne, branchTwo];
    state.api.materials.mockReset();
    state.api.materials.mockResolvedValue(page([]));
    state.api.categories.mockReset();
    state.api.categories.mockResolvedValue(page(state.categories));
    state.api.setMaterialBranchPrice.mockReset();
    state.api.setMaterialBranchPrice.mockResolvedValue({ material: material() });
    state.api.copyMaterial.mockReset();
    state.api.copyMaterial.mockResolvedValue({ material: material() });
    state.api.admin.createMaterial.mockReset();
    state.api.admin.createMaterial.mockResolvedValue({ material: material() });
    state.api.admin.updateMaterial.mockReset();
    state.api.admin.updateMaterial.mockResolvedValue({ material: material() });
    state.api.admin.similarMaterials.mockReset();
    state.api.admin.similarMaterials.mockResolvedValue({ data: [] });
    state.api.admin.setMaterialActive.mockReset();
    state.api.admin.setMaterialBranchAvailability.mockReset();
    state.api.admin.setMaterialMinimumStock.mockReset();
    state.api.admin.activateMaterial.mockReset();
});

afterEach(() => {
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

describe('OwnerMaterialsPage upgrades', () => {
    it('renders filters prefilled from the URL and emits owner query params', async () => {
        vi.stubGlobal('window', {
            location: { search: '?low_stock=1&is_active=1' },
        });
        const html = renderToStaticMarkup(<OwnerMaterialsPage />);
        const crud = state.crud!;

        expect(html).toContain('Cari');
        expect(html).toContain('>Kategori</label>');
        expect(html).toContain('>Status</label>');
        expect(html).toContain('>Cabang</label>');
        expect(html).toContain('>Semua kategori</option>');
        expect(html).toContain('>Semua cabang</option>');
        expect(html).toContain('>Semua</option>');
        expect(html).toContain('>Aktif</option>');
        expect(html).toContain('>Nonaktif</option>');
        expect(html).toContain('>Cabang Satu</option>');
        expect(html).toContain('>Cabang Dua</option>');
        expect(html).toContain('Hanya stok minimum');
        expect(html).toContain('href="/owner/inventory-valuation"');
        expect(html).toContain('Valuasi Stok');
        expect(html).toMatch(/<option value="1" selected="">Aktif<\/option>/);
        expect(html).toMatch(/<input[^>]*type="checkbox"[^>]*checked=""/);

        expect(crud.queryKey.slice(0, 2)).toEqual(['owner', 'materials']);
        expect(crud.pageResetKey).toBeTypeOf('string');
        expect(crud.pageResetKey).toBe(
            JSON.stringify({
                is_active: 1,
                low_stock: 1,
                branch_id: 'all',
            })
        );

        await crud.queryFn({ page: 1 });
        expect(state.api.materials).toHaveBeenCalledWith(
            expect.objectContaining({
                page: 1,
                is_active: 1,
                low_stock: 1,
                branch_id: 'all',
            })
        );
    });

    it('builds material filter params per role and parses URL defaults', () => {
        const filters = {
            search: '  kain ',
            categoryId: 'c1',
            status: '0',
            branch: 'b2',
            lowStock: true,
        };

        expect(materialFilterParams(filters, true)).toEqual({
            search: 'kain',
            category_id: 'c1',
            is_active: 0,
            low_stock: 1,
            branch_id: 'b2',
        });
        expect(materialFilterParams(filters, false)).toEqual({
            search: 'kain',
            category_id: 'c1',
            is_active: 0,
            low_stock: 1,
        });
        expect(materialFilterParams(filters, false)).not.toHaveProperty('branch_id');
        expect(initialMaterialFilterState('?low_stock=1&is_active=1')).toEqual({
            search: '',
            categoryId: '',
            status: '1',
            branch: 'all',
            lowStock: true,
        });
        expect(initialMaterialFilterState('')).toEqual({
            search: '',
            categoryId: '',
            status: '',
            branch: 'all',
            lowStock: false,
        });
    });

    it('adds conversion fields, preview text, and normalized create/update payloads', async () => {
        renderToStaticMarkup(<OwnerMaterialsPage />);
        const crud = state.crud!;
        const fields = crud.fields;

        expect(fields.find((field) => field.key === 'type')?.label).toBe('Tipe/Jenis');
        expect(fields.find((field) => field.key === 'dimensions')?.label).toBe(
            'Ukuran/Dimensi'
        );

        const purchaseUnit = fields.find((field) => field.key === 'purchase_unit');
        expect(purchaseUnit?.label).toBe('Satuan Beli');
        expect(purchaseUnit?.type).toBe('select');
        expect(purchaseUnit?.options).toEqual(
            expect.arrayContaining([
                { value: 'roll', label: 'roll' },
                { value: 'rim', label: 'rim' },
                { value: 'box', label: 'box' },
                { value: 'pack', label: 'pack' },
            ])
        );
        expect(purchaseUnit?.getValue?.(material())).toBe('roll');

        const conversion = fields.find((field) => field.key === 'conversion_factor');
        expect(conversion?.label).toBe('Konversi ke Satuan Pakai');
        expect(conversion).toMatchObject({ type: 'number', min: '0.0001', step: '0.0001' });
        expect(conversion?.getValue?.(material())).toBe('224.0000');

        const preview = fields.find((field) => field.key === 'conversion_preview');
        expect(preview?.type).toBe('custom');
        expect(
            renderToStaticMarkup(
                preview!.render!({ purchase_unit: 'roll', conversion_factor: '224', unit: 'm2' })
            )
        ).toContain('1 roll = 224 m²');
        expect(
            renderToStaticMarkup(
                preview!.render!({ purchase_unit: '', conversion_factor: '224', unit: 'm2' })
            )
        ).toBe('');

        const similarField = fields.find((field) => field.key === 'similar_hint');
        expect(similarField?.type).toBe('custom');
        expect(similarField?.hideOnEdit).toBe(true);

        await crud.create!({
            name: 'Kain',
            unit: 'm2',
            purchase_unit: '',
            conversion_factor: '',
            cost: '10',
            price: '20',
        });
        expect(state.api.admin.createMaterial).toHaveBeenCalledWith(
            expect.objectContaining({ purchase_unit: null, conversion_factor: null })
        );
        expect(state.invalidateQueries).toHaveBeenCalledWith({ queryKey: ['materials'] });
        expect(state.invalidateQueries).toHaveBeenCalledWith({ queryKey: ['owner', 'materials'] });

        state.invalidateQueries.mockClear();
        await crud.update!('m1', {
            name: 'Kain',
            unit: 'm2',
            purchase_unit: 'roll',
            conversion_factor: '224',
        });
        expect(state.api.admin.updateMaterial).toHaveBeenCalledWith(
            'm1',
            expect.objectContaining({ purchase_unit: 'roll', conversion_factor: '224' })
        );
        expect(state.invalidateQueries).toHaveBeenCalledWith({ queryKey: ['materials'] });
        expect(state.invalidateQueries).toHaveBeenCalledWith({ queryKey: ['owner', 'materials'] });
        expect(materialPayload({ purchase_unit: '', conversion_factor: '' })).toMatchObject({
            purchase_unit: null,
            conversion_factor: null,
        });
    });

    it('shows a non-blocking similar-name hint for names of at least two characters', async () => {
        state.similar.data = [
            material({ id: 'm9', name: 'Kain Katun' }),
            material({ id: 'm10', name: 'Kain Polyester' }),
            material({ id: 'm11', name: 'Kain Linen' }),
            material({ id: 'm12', name: 'Kain Rayon' }),
            material({ id: 'm13', name: 'Kain Sutra' }),
            material({ id: 'm14', name: 'Kain Wol' }),
        ];
        state.queries.length = 0;

        const html = renderToStaticMarkup(<SimilarMaterialHint name="  Ka  " />);

        expect(html).toContain(
            'Bahan serupa sudah ada: Kain Katun, Kain Polyester, Kain Linen, Kain Rayon, Kain Sutra'
        );
        expect(html).not.toContain('Kain Wol');
        expect(html).not.toContain('<button');

        const query = state.queries.find((item) => item.queryKey[1] === 'similar');
        expect(query?.queryKey).toContain('Ka');
        expect(query?.enabled).toBe(true);
        await query!.queryFn!();
        expect(state.api.admin.similarMaterials).toHaveBeenCalledWith('Ka');

        const shortHtml = renderToStaticMarkup(<SimilarMaterialHint name="K" />);
        expect(shortHtml).toBe('');
        expect(state.queries.at(-1)?.enabled).toBe(false);
    });

    it('shows a compact stock summary with an Override badge and no amounts in the cell', () => {
        renderToStaticMarkup(<OwnerMaterialsPage />);
        const stocks = state.crud!.columns.find((column) => column.header === 'Stok per cabang');
        expect(stocks).toBeDefined();

        const overrideHtml = renderToStaticMarkup(
            stocks!.cell(
                material({
                    stocks: [stock('b1', { price: '90000', cost: '60000' })],
                })
            )
        );
        expect(overrideHtml).toContain('Override');
        expect(overrideHtml).toContain('Kelola stok');
        expect(overrideHtml).not.toContain('Rp 90.000');
        expect(overrideHtml).not.toContain('Rp 60.000');
        expect(overrideHtml).not.toContain('Biaya:');

        const priceOnly = renderToStaticMarkup(
            stocks!.cell(material({ stocks: [stock('b1', { price: '90000' })] }))
        );
        expect(priceOnly).toContain('Override');
        expect(priceOnly).toContain('Kelola stok');
        expect(priceOnly).not.toContain('Biaya:');

        const plain = renderToStaticMarkup(
            stocks!.cell(material({ stocks: [stock('b1')] }))
        );
        expect(plain).not.toContain('Override');
        expect(plain).not.toContain('Rp 90.000');
    });

    it('offers reset only when the selected branch stock has an override and sends nulls', async () => {
        const onClose = vi.fn();
        const onNotice = vi.fn();
        const overriddenMaterial = material({
            stocks: [stock('b1', { price: '90000', cost: '60000' })],
        });

        const html = renderToStaticMarkup(
            <MaterialBranchPriceModal
                material={overriddenMaterial}
                branches={[branchOne, branchTwo]}
                queryKeyPrefix="owner"
                onClose={onClose}
                onNotice={onNotice}
            />
        );
        expect(html).toContain('Reset ke harga global');

        const resetButton = state.buttons.find(
            (button) => button.children === 'Reset ke harga global'
        );
        expect(resetButton).toBeDefined();
        expect(resetButton?.disabled).toBe(false);

        resetButton!.onClick?.();
        expect(state.mutationMutates[0]).toHaveBeenCalledWith({
            branch_id: 'b1',
            price: null,
            cost: null,
        });

        expect(state.mutations[0].mutationFn).toBeTypeOf('function');
        await state.mutations[0].mutationFn({
            branch_id: 'b1',
            price: null,
            cost: null,
        });
        expect(state.api.setMaterialBranchPrice).toHaveBeenCalledWith('m1', {
            branch_id: 'b1',
            price: null,
            cost: null,
        });

        state.invalidateQueries.mockClear();
        state.mutations[0].onSuccess();
        expect(state.invalidateQueries).toHaveBeenCalledWith({ queryKey: ['materials'] });
        expect(state.invalidateQueries).toHaveBeenCalledWith({ queryKey: ['owner', 'materials'] });
        expect(state.invalidateQueries).toHaveBeenCalledWith({ queryKey: ['products'] });
        expect(onNotice).toHaveBeenCalledWith({
            message: 'Harga bahan dikembalikan ke harga global.',
            tone: 'success',
        });
        expect(onClose).toHaveBeenCalled();

        state.buttons.length = 0;
        state.mutations.length = 0;
        state.mutationMutates.length = 0;
        renderToStaticMarkup(
            <MaterialBranchPriceModal
                material={material({ stocks: [stock('b1')] })}
                branches={[branchOne, branchTwo]}
                queryKeyPrefix="owner"
                onClose={vi.fn()}
                onNotice={vi.fn()}
            />
        );
        expect(
            state.buttons.some((button) => button.children === 'Reset ke harga global')
        ).toBe(false);

        state.buttons.length = 0;
        renderToStaticMarkup(
            <MaterialBranchPriceModal
                material={material({ stocks: [stock('b1', { price: '90000' })] })}
                fixedBranchId="b2"
                queryKeyPrefix="manager"
                onClose={vi.fn()}
                onNotice={vi.fn()}
            />
        );
        expect(
            state.buttons.some((button) => button.children === 'Reset ke harga global')
        ).toBe(false);
    });

    it('blocks modal close while save or reset is pending and closes when idle', () => {
        const renderPriceModal = (pending: boolean[]) => {
            const onClose = vi.fn();
            state.pendingMutations = pending;
            state.modals.length = 0;
            state.mutations.length = 0;
            state.mutationMutates.length = 0;
            state.buttons.length = 0;

            renderToStaticMarkup(
                <MaterialBranchPriceModal
                    material={material({
                        stocks: [stock('b1', { price: '90000', cost: '60000' })],
                    })}
                    branches={[branchOne, branchTwo]}
                    queryKeyPrefix="owner"
                    onClose={onClose}
                    onNotice={vi.fn()}
                />
            );

            return { onClose, modal: state.modals.at(-1)! };
        };

        const resetPending = renderPriceModal([true, false]);
        resetPending.modal.onClose();
        expect(resetPending.onClose).not.toHaveBeenCalled();

        const savePending = renderPriceModal([false, true]);
        savePending.modal.onClose();
        expect(savePending.onClose).not.toHaveBeenCalled();

        const idle = renderPriceModal([false, false]);
        idle.modal.onClose();
        expect(idle.onClose).toHaveBeenCalledTimes(1);
    });
});
