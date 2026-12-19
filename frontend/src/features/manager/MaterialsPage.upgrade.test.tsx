import type { ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import type { Category, Material } from '../../api/types';

type CrudPageProps = {
    fields: Array<{
        key: string;
        label: string;
        type?: string;
        options?: Array<{ value: string; label: string }>;
        min?: string | number;
        max?: string | number;
        step?: string | number;
        hideOnEdit?: boolean;
        getValue?: (row: Material) => unknown;
        render?: (values: Record<string, unknown>) => ReactNode;
    }>;
    columns: Array<{ header: string; cell: (row: Material) => ReactNode }>;
    rowActions?: (row: Material) => ReactNode;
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
    onSuccess: (response?: unknown, variables?: unknown) => void;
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
        current: {
            role: 'manager',
            branch: { id: 'b1', name: 'Cabang Satu', code: null } as {
                id: string;
                name: string;
                code: string | null;
            } | null,
        },
    },
    crud: null as CrudPageProps | null,
    queries: [] as QueryConfig[],
    mutations: [] as MutationConfig[],
    mutationMutates: [] as Array<ReturnType<typeof vi.fn>>,
    invalidateQueries: vi.fn(),
    buttons: [] as ButtonProps[],
    categories: [] as Category[],
    unassignedData: undefined as Material[] | undefined,
    api: {
        materials: vi.fn(),
        categories: vi.fn(),
        stockLedgers: vi.fn(),
        setMaterialBranchPrice: vi.fn(),
        admin: {
            createMaterial: vi.fn(),
            updateMaterial: vi.fn(),
            activateMaterial: vi.fn(),
            similarMaterials: vi.fn(),
            setMaterialActive: vi.fn(),
            setMaterialBranchAvailability: vi.fn(),
            setMaterialMinimumStock: vi.fn(),
        },
    },
}));

vi.mock('../../auth/useAuth', () => ({
    useAuth: () => ({ user: state.auth.current }),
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
                    refetch: vi.fn(),
                };
            }

            if (config.queryKey[0] === 'materials' && config.queryKey[1] === 'unassigned') {
                return {
                    data: state.unassignedData,
                    isLoading: false,
                    isError: false,
                    isPending: false,
                    refetch: vi.fn(),
                };
            }

            if (config.queryKey[1] === 'similar') {
                return {
                    data: { data: [] },
                    isLoading: false,
                    isError: false,
                    isPending: false,
                    refetch: vi.fn(),
                };
            }

            return {
                data: undefined,
                isLoading: false,
                isError: false,
                isPending: false,
                refetch: vi.fn(),
            };
        },
        useMutation: (config: MutationConfig) => {
            const mutate = vi.fn();

            state.mutations.push(config);
            state.mutationMutates.push(mutate);

            return { isPending: false, mutate, variables: undefined };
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

vi.mock('react-router', () => ({
    Link: ({ to, children, ...props }: { to: string; children?: ReactNode }) => (
        <a href={to} {...props}>
            {children}
        </a>
    ),
}));

import { GlobalMaterialAdoptionModal } from '../catalog/GlobalMaterialAdoptionModal';
import { ManagerMaterialsPage } from './AdminPages';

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

const page = <T,>(data: T[], meta: Partial<{ current_page: number; last_page: number }> = {}) => ({
    data,
    links: { first: null, last: null, prev: null, next: null },
    meta: {
        current_page: meta.current_page ?? 1,
        last_page: meta.last_page ?? 1,
        per_page: 100,
        total: data.length,
    },
});

beforeEach(() => {
    state.auth.current = {
        role: 'manager',
        branch: { id: 'b1', name: 'Cabang Satu', code: null },
    };
    state.crud = null;
    state.queries.length = 0;
    state.mutations.length = 0;
    state.mutationMutates.length = 0;
    state.buttons.length = 0;
    state.invalidateQueries.mockClear();
    state.categories = [{ id: 'c1', name: 'Kertas', description: null, is_active: true }];
    state.unassignedData = undefined;
    state.api.materials.mockReset();
    state.api.materials.mockResolvedValue(page([]));
    state.api.categories.mockReset();
    state.api.categories.mockResolvedValue(page(state.categories));
    state.api.stockLedgers.mockReset();
    state.api.setMaterialBranchPrice.mockReset();
    state.api.admin.createMaterial.mockReset();
    state.api.admin.createMaterial.mockResolvedValue({ material: material() });
    state.api.admin.updateMaterial.mockReset();
    state.api.admin.activateMaterial.mockReset();
    state.api.admin.activateMaterial.mockResolvedValue({ material: material() });
    state.api.admin.similarMaterials.mockReset();
    state.api.admin.similarMaterials.mockResolvedValue({ data: [] });
    state.api.admin.setMaterialActive.mockReset();
    state.api.admin.setMaterialBranchAvailability.mockReset();
    state.api.admin.setMaterialMinimumStock.mockReset();
});

afterEach(() => {
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

describe('ManagerMaterialsPage upgrades', () => {
    it('renders manager filters without branch controls and prefills from the URL', async () => {
        vi.stubGlobal('window', {
            location: { search: '?low_stock=1&is_active=1' },
        });
        const html = renderToStaticMarkup(<ManagerMaterialsPage />);
        const crud = state.crud!;

        expect(html).toContain('Cari');
        expect(html).toContain('>Kategori</label>');
        expect(html).toContain('>Status</label>');
        expect(html).toContain('>Semua kategori</option>');
        expect(html).toContain('>Semua</option>');
        expect(html).toContain('>Aktif</option>');
        expect(html).toContain('>Nonaktif</option>');
        expect(html).toContain('Hanya stok minimum');
        expect(html).not.toContain('>Cabang</label>');
        expect(html).not.toContain('Semua cabang');
        expect(html).toContain('Aktifkan Bahan Global');
        expect(state.buttons.some((button) => button.children === 'Aktifkan Bahan Global')).toBe(
            true
        );
        expect(html).toContain('href="/manager/inventory-valuation"');
        expect(html).toContain('Valuasi Stok');
        expect(html).toMatch(/<option value="1" selected="">Aktif<\/option>/);
        expect(html).toMatch(/<input[^>]*type="checkbox"[^>]*checked=""/);

        expect(crud.queryKey.slice(0, 2)).toEqual(['manager', 'materials']);
        await crud.queryFn({ page: 1 });
        expect(state.api.materials).toHaveBeenCalledWith(
            expect.objectContaining({ page: 1, is_active: 1, low_stock: 1 })
        );
        const call = state.api.materials.mock.calls.at(-1)![0] as Record<string, unknown>;
        expect(call).not.toHaveProperty('branch_id');
    });

    it('adds conversion fields and preview with normalized create payload without manager update', async () => {
        renderToStaticMarkup(<ManagerMaterialsPage />);
        const crud = state.crud!;
        const fields = crud.fields;

        expect(fields.find((field) => field.key === 'type')?.label).toBe('Tipe/Jenis');
        expect(fields.find((field) => field.key === 'dimensions')?.label).toBe(
            'Ukuran/Dimensi'
        );
        expect(fields.find((field) => field.key === 'purchase_unit')?.type).toBe('select');
        expect(fields.find((field) => field.key === 'conversion_factor')).toMatchObject({
            type: 'number',
            min: '0.0001',
            step: '0.0001',
        });
        const preview = fields.find((field) => field.key === 'conversion_preview');
        expect(
            renderToStaticMarkup(
                preview!.render!({ purchase_unit: 'roll', conversion_factor: '224', unit: 'm2' })
            )
        ).toContain('1 roll = 224 m²');
        expect(fields.find((field) => field.key === 'similar_hint')?.hideOnEdit).toBe(true);

        expect(crud.update).toBeUndefined();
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
        expect(state.invalidateQueries).toHaveBeenCalledWith({ queryKey: ['manager', 'materials'] });
    });
});

describe('GlobalMaterialAdoptionModal', () => {
    it('loads all unassigned material pages and activates a material', async () => {
        const materialOne = material({ id: 'm1', name: 'Kain Global', unit: 'roll' });
        const materialTwo = material({
            id: 'm2',
            name: 'Plastik Global',
            unit: 'lembar',
            category: null,
        });
        state.unassignedData = [materialOne, materialTwo];
        state.api.materials.mockImplementation((params: Record<string, unknown>) =>
            Promise.resolve(
                Number(params.page) === 1
                    ? page([materialOne], { current_page: 1, last_page: 2 })
                    : page([materialTwo], { current_page: 2, last_page: 2 })
            )
        );
        state.queries.length = 0;
        state.mutations.length = 0;
        state.mutationMutates.length = 0;
        state.buttons.length = 0;
        const onClose = vi.fn();
        const onNotice = vi.fn();

        const html = renderToStaticMarkup(
            <GlobalMaterialAdoptionModal onClose={onClose} onNotice={onNotice} />
        );

        expect(html).toContain('Aktifkan Bahan Global');
        expect(html).toContain('Kain Global');
        expect(html).toContain('Plastik Global');
        expect(html).toContain('Kertas');
        expect(html).toContain('roll');
        expect(html).toContain('lembar');

        const query = state.queries.find(
            (item) => item.queryKey[0] === 'materials' && item.queryKey[1] === 'unassigned'
        );
        expect(query).toBeDefined();
        const rows = await query!.queryFn!();
        expect(state.api.materials).toHaveBeenNthCalledWith(1, {
            unassigned: 1,
            page: 1,
            per_page: 100,
        });
        expect(state.api.materials).toHaveBeenNthCalledWith(2, {
            unassigned: 1,
            page: 2,
            per_page: 100,
        });
        expect(rows).toEqual([materialOne, materialTwo]);

        const activateButton = state.buttons.find(
            (button) => button['aria-label'] === 'Aktifkan Kain Global'
        );
        expect(activateButton).toBeDefined();
        activateButton!.onClick?.();
        expect(state.mutationMutates[0]).toHaveBeenCalledWith(materialOne);

        const activate = state.mutations[0];
        await activate.mutationFn(materialOne);
        expect(state.api.admin.activateMaterial).toHaveBeenCalledWith('m1', {});

        state.invalidateQueries.mockClear();
        onNotice.mockClear();
        activate.onSuccess(undefined, materialOne);
        expect(state.invalidateQueries).toHaveBeenCalledWith({ queryKey: ['materials'] });
        expect(state.invalidateQueries).toHaveBeenCalledWith({
            queryKey: ['manager', 'materials'],
        });
        expect(state.invalidateQueries).toHaveBeenCalledWith({ queryKey: ['dashboard'] });
        expect(onNotice).toHaveBeenCalledWith({
            message: 'Bahan Kain Global diaktifkan di cabang ini.',
            tone: 'success',
        });
    });

    it('shows the empty state when all global materials are already available', () => {
        state.unassignedData = [];
        state.queries.length = 0;

        const html = renderToStaticMarkup(
            <GlobalMaterialAdoptionModal onClose={vi.fn()} onNotice={vi.fn()} />
        );

        expect(html).toContain('Semua bahan global sudah tersedia di cabang ini.');
    });
});
