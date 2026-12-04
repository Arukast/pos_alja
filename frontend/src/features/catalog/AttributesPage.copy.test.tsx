import type { ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { api } from '../../api/queries';
import type { Attribute, AttributeType, Material } from '../../api/types';

type CopyMutation = {
    mutationFn: (branchId: string) => Promise<unknown>;
    onSuccess: () => void;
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

const { responses, captured, invalidateQueries } = vi.hoisted(() => ({
    responses: new Map<string, unknown>(),
    captured: {
        rowActions: null as null | ((row: Attribute) => ReactNode),
        mutation: null as CopyMutation | null,
    },
    invalidateQueries: vi.fn(),
}));

vi.mock('../../auth/useAuth', () => ({
    useAuth: () => ({ user: { role: 'owner' } }),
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
    CrudPage: ({ rowActions }: { rowActions?: (row: Attribute) => ReactNode }) => {
        captured.rowActions = rowActions ?? null;
        return <div />;
    },
}));

import { AttributesPage, CopyAttributeModal } from './AttributesPage';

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
    material_usage_per_unit: '0.0200',
    material_id: 'm1',
};

beforeEach(() => {
    captured.mutation = null;
    captured.rowActions = null;
    invalidateQueries.mockClear();
    responses.set(JSON.stringify(['materials', 'all-options']), [material]);
    responses.set(JSON.stringify(['attribute-types']), { data: [attributeType] });
    responses.set(JSON.stringify(['branches', 'options']), { data: [branchOne, branchTwo] });
    responses.set(JSON.stringify(['branches', 'selector']), { data: [branchOne, branchTwo] });
});

afterEach(() => {
    vi.restoreAllMocks();
});

describe('owner attribute copy', () => {
    it('offers a Salin row action on owner attributes but not on manager attributes', () => {
        renderToStaticMarkup(<AttributesPage eyebrow="Administrasi" queryKeyPrefix="owner" />);
        expect(renderToStaticMarkup(captured.rowActions!(attribute))).toContain('Salin');

        renderToStaticMarkup(<AttributesPage eyebrow="Administrasi" queryKeyPrefix="manager" />);
        expect(captured.rowActions).toBeTypeOf('function');
        expect(renderToStaticMarkup(captured.rowActions!(attribute))).toBe('');
    });

    it('copy modal excludes the source branch and posts the chosen branch', async () => {
        const onClose = vi.fn();
        const onNotice = vi.fn();
        const html = renderToStaticMarkup(
            <CopyAttributeModal
                attribute={attribute}
                queryKeyPrefix="owner"
                onClose={onClose}
                onNotice={onNotice}
            />
        );

        expect(html).not.toContain('<option value="b1">');
        expect(html).toContain('<option value="b2">Cabang Dua</option>');
        expect(html).toContain('Salin');

        const config = captured.mutation;
        expect(config).not.toBeNull();

        const copySpy = vi.spyOn(api, 'copyAttribute').mockResolvedValue({ attribute });
        await config!.mutationFn('b2');
        expect(copySpy).toHaveBeenCalledWith('a1', { branch_id: 'b2' });

        config!.onSuccess();
        expect(invalidateQueries).toHaveBeenCalledWith({ queryKey: ['attributes'] });
        expect(invalidateQueries).toHaveBeenCalledWith({
            queryKey: ['attribute-types', 'product-options'],
        });
        expect(invalidateQueries).toHaveBeenCalledWith({ queryKey: ['quote-options'] });
        expect(onClose).toHaveBeenCalled();

        config!.onError(new Error('Gagal menyalin'));
        expect(onNotice).toHaveBeenCalledWith(expect.objectContaining({ tone: 'error' }));
    });
});
