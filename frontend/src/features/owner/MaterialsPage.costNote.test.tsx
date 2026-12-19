import type { ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { api } from '../../api/queries';
import type { Branch, Material, MaterialStock } from '../../api/types';
import type { RowAction } from '../../components/ui/RowActions';

const NOTE = 'Biaya dasar lebih besar dari harga dasar — cek kembali';

type PriceInput = { branch_id: string; price: string; cost: string };
type CopyInput = { source_branch_id: string; branch_id: string };
type Mutation = {
    mutationFn: (data: PriceInput | CopyInput) => Promise<unknown>;
    onSuccess: () => void;
    onError: (error: unknown) => void;
};

const { captured, responses, mutations, invalidateQueries, auth } = vi.hoisted(() => ({
    captured: {
        fields: [] as Array<{
            key: string;
            label: string;
            type?: string;
            render?: (values: Record<string, unknown>) => ReactNode;
        }>,
        columns: [] as Array<{
            header: string;
            sortKey?: string;
            cell: (row: Material) => ReactNode;
        }>,
        rowActions: null as null | ((row: Material) => RowAction[]),
    },
    responses: new Map<string, unknown>(),
    mutations: [] as Mutation[],
    invalidateQueries: vi.fn(),
    auth: {
        current: { role: 'owner', branch: null } as {
            role: string;
            branch: { id: string; name: string; code: string | null } | null;
        },
    },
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
        useQuery: ({ queryKey }: { queryKey: unknown[] }) => ({
            data: responses.get(JSON.stringify(queryKey)),
            isPending: false,
            isError: false,
        }),
        useMutation: (config: Mutation) => {
            mutations.push(config);
            return { isPending: false, mutate: vi.fn() };
        },
    };
});

vi.mock('../../components/admin/CrudPage', async () => {
    const { RowActions } = await import('../../components/ui/RowActions');

    return {
    CrudPage: ({
        fields,
        columns,
        rowActions,
    }: {
        fields: Array<{
            key: string;
            label: string;
            type?: string;
            render?: (values: Record<string, unknown>) => ReactNode;
        }>;
        columns: Array<{ header: string; cell: (row: Material) => ReactNode }>;
        rowActions?: (row: Material) => RowAction[];
    }) => {
        captured.fields = fields;
        captured.columns = columns;
        captured.rowActions = rowActions ?? null;

        return (
            <div>
                {fields
                    .filter((field) => field.type === 'custom')
                    .map((field) => (
                        <div key={field.key}>{field.render?.({})}</div>
                    ))}
                {rowActions ? <RowActions actions={rowActions(material())} /> : null}
            </div>
        );
    },
    };
});

import { ManagerMaterialsPage } from '../manager/AdminPages';
import { CopyMaterialModal, MaterialBranchPriceModal, OwnerMaterialsPage } from './AdminPages';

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

const stock = (branchId: string): MaterialStock => ({
    branch_id: branchId,
    branch_name: branchId === 'b1' ? 'Cabang Satu' : 'Cabang Dua',
    current_stock: '10',
    min_stock: '2',
    price: '90000',
    cost: '60000',
    is_active: true,
    is_low_stock: false,
});

const material = (overrides: Partial<Material> = {}): Material => ({
    id: 'm1',
    name: 'Kain Katun',
    type: 'roll',
    dimensions: null,
    unit: 'roll',
    cost: '150000',
    price: '100000',
    is_active: true,
    category: null,
    current_stock: null,
    min_stock: null,
    is_low_stock: null,
    stocks: [],
    ...overrides,
});

beforeEach(() => {
    auth.current = { role: 'owner', branch: null };
    mutations.length = 0;
    invalidateQueries.mockClear();
    responses.clear();
    responses.set(JSON.stringify(['branches', 'selector']), { data: [branchOne, branchTwo] });
    responses.set(JSON.stringify(['categories']), []);
});

afterEach(() => {
    vi.restoreAllMocks();
});

describe('OwnerMaterialsPage cost note', () => {
    it('exposes an advisory base cost hint that appears only when cost exceeds price', () => {
        renderToStaticMarkup(<OwnerMaterialsPage />);

        const hint = captured.fields.find((field) => field.key === 'base_cost_hint');
        expect(hint?.render).toBeTypeOf('function');

        const renderHint = hint!.render!;
        expect(renderToStaticMarkup(renderHint({ cost: '150000', price: '100000' }))).toContain(NOTE);
        expect(renderToStaticMarkup(renderHint({ cost: '100000', price: '100000' }))).toBe('');
        expect(renderToStaticMarkup(renderHint({ cost: '0.00', price: '0.00' }))).toBe('');
    });

    it('shows the note in the mobile Bahan cell only when cost exceeds price', () => {
        renderToStaticMarkup(<OwnerMaterialsPage />);

        const bahan = captured.columns.find((column) => column.header === 'Bahan');
        expect(bahan?.cell).toBeTypeOf('function');

        const excess = renderToStaticMarkup(bahan!.cell(material()));
        expect(excess).toContain(NOTE);
        expect(excess).toContain(
            'mt-1 text-xs text-warning lg:hidden'
        );

        for (const price of ['150000', '200000']) {
            expect(
                renderToStaticMarkup(bahan!.cell(material({ price })))
            ).not.toContain(NOTE);
        }
    });

    it('shows the note in the Biaya column only when cost exceeds price', () => {
        renderToStaticMarkup(<OwnerMaterialsPage />);

        const biaya = captured.columns.find((column) => column.header === 'Biaya');
        expect(biaya?.cell).toBeTypeOf('function');

        const excess = renderToStaticMarkup(biaya!.cell(material()));
        expect(excess).toContain(NOTE);

        const noExcess = renderToStaticMarkup(
            biaya!.cell(material({ cost: '100000', price: '100000' }))
        );
        expect(noExcess).not.toContain(NOTE);
    });
});

describe('material branch price and copy forms', () => {
    it('manager can edit branch price and cost on a material', async () => {
        auth.current = { role: 'manager', branch: { id: 'b1', name: 'Cabang Satu', code: null } };
        const html = renderToStaticMarkup(<ManagerMaterialsPage />);

        expect(captured.fields.find((field) => field.key === 'branch_id')).toBeUndefined();
        expect(html).toContain('aria-label="Atur harga Kain Katun"');
        expect(
            captured.rowActions!(material()).find((action) => action.label === 'Atur harga')
                ?.ariaLabel
        ).toBe('Atur harga Kain Katun');

        const modalHtml = renderToStaticMarkup(
            <MaterialBranchPriceModal
                material={material()}
                fixedBranchId="b1"
                queryKeyPrefix="manager"
                onClose={vi.fn()}
                onNotice={vi.fn()}
            />
        );
        expect(modalHtml).toContain('Harga per roll');
        expect(modalHtml).toContain('Biaya per roll');
        expect(modalHtml).toContain('value="100000"');
        expect(modalHtml).toContain('value="150000"');
        expect(modalHtml).toContain('>Simpan</button>');
        expect(modalHtml).not.toContain('Cabang</label>');
        const inputs = modalHtml.match(/<input[^>]*>/g) ?? [];
        expect(inputs).toHaveLength(2);
        for (const input of inputs) {
            expect(input).not.toContain(' disabled=');
        }

        const config = mutations.at(-1)!;
        const setPrice = vi
            .spyOn(api, 'setMaterialBranchPrice')
            .mockResolvedValue({ material: material() });
        await config.mutationFn({ branch_id: 'b1', price: '15000', cost: '12000' });
        expect(setPrice).toHaveBeenCalledWith(
            'm1',
            expect.objectContaining({ branch_id: 'b1', price: '15000', cost: '12000' })
        );

        invalidateQueries.mockClear();
        config.onSuccess();
        expect(invalidateQueries).toHaveBeenCalledWith({ queryKey: ['materials'] });
        expect(invalidateQueries).toHaveBeenCalledWith({ queryKey: ['manager', 'materials'] });
        expect(invalidateQueries).toHaveBeenCalledWith({ queryKey: ['products'] });
    });

    it('owner branch price modal prefills the resolved stock override', () => {
        const html = renderToStaticMarkup(
            <MaterialBranchPriceModal
                material={material({ stocks: [stock('b1'), stock('b2')] })}
                branches={[branchOne, branchTwo]}
                queryKeyPrefix="owner"
                onClose={vi.fn()}
                onNotice={vi.fn()}
            />
        );

        expect(html).toContain('Cabang</label>');
        expect(html).toContain('value="b1" selected="">Cabang Satu</option>');
        expect(html).toContain('<option value="b2">Cabang Dua</option>');
        expect(html).toContain('value="90000"');
        expect(html).toContain('value="60000"');
    });

    it('owner copy material submits source and target branch', async () => {
        const html = renderToStaticMarkup(<OwnerMaterialsPage />);
        expect(
            captured.rowActions!(material()).find((action) => action.label === 'Salin')?.ariaLabel
        ).toBe('Salin Kain Katun');

        mutations.length = 0;
        const modalHtml = renderToStaticMarkup(
            <CopyMaterialModal
                material={material({ stocks: [stock(branchOne.id)] })}
                queryKeyPrefix="owner"
                onClose={vi.fn()}
                onNotice={vi.fn()}
            />
        );
        expect(modalHtml).toContain('Cabang sumber');
        expect(modalHtml).toContain('Cabang tujuan');
        expect(modalHtml).toContain('>Salin bahan</button>');
        expect(captured.columns.find((column) => column.header === 'Stok per cabang')).toBeDefined();
        expect(html).toContain('aria-label="Salin Kain Katun"');

        const selects = modalHtml.match(/<select[^>]*>[\s\S]*?<\/select>/g) ?? [];
        expect(selects).toHaveLength(2);
        expect(selects[0]).toContain(`value="${branchOne.id}"`);
        expect(selects[1]).not.toContain(`value="${branchOne.id}"`);
        expect(selects[1]).toContain(`value="${branchTwo.id}"`);

        const config = mutations.at(-1)!;
        const copy = vi.spyOn(api, 'copyMaterial').mockResolvedValue({ material: material() });
        await config.mutationFn({ source_branch_id: branchOne.id, branch_id: branchTwo.id });
        expect(copy).toHaveBeenCalledWith('m1', {
            source_branch_id: branchOne.id,
            branch_id: branchTwo.id,
        });

        invalidateQueries.mockClear();
        config.onSuccess();
        expect(invalidateQueries).toHaveBeenCalledWith({ queryKey: ['materials'] });
        expect(invalidateQueries).toHaveBeenCalledWith({ queryKey: ['owner', 'materials'] });
        expect(invalidateQueries).toHaveBeenCalledWith({ queryKey: ['products'] });
    });
});
