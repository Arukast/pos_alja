import { type ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import type { Branch, Material, MaterialStock } from '../../api/types';

type ButtonProps = {
    children?: ReactNode;
    disabled?: boolean;
    loading?: boolean;
    onClick?: () => unknown;
    'aria-label'?: string;
    [key: string]: unknown;
};

type InputProps = {
    type?: string;
    step?: string;
    value?: string;
    onChange?: (event: { target: { value: string } }) => void;
    [key: string]: unknown;
};

type Mutation = {
    mutationFn: () => Promise<unknown>;
    onSuccess: () => void;
    onError: (error: unknown) => void;
};

const {
    auth,
    branchesData,
    invalidateQueries,
    restockMaterial,
    buttonProps,
    inputProps,
    mutations,
    state,
} = vi.hoisted(() => ({
    auth: {
        current: { role: 'owner', branch: null } as {
            role: string;
            branch: { id: string; name: string; code: string | null } | null;
        },
    },
    branchesData: [] as Branch[],
    invalidateQueries: vi.fn(),
    restockMaterial: vi.fn(),
    buttonProps: [] as ButtonProps[],
    inputProps: [] as InputProps[],
    mutations: [] as Mutation[],
    state: {
        call: 0,
        overrides: {} as Record<number, unknown>,
        writes: [] as Array<[number, unknown]>,
        captureWrites: false,
    },
}));

vi.mock('../../auth/useAuth', () => ({
    useAuth: () => ({ user: auth.current }),
}));

vi.mock('../../api/queries', () => ({
    api: {
        admin: {
            restockMaterial,
        },
    },
}));

vi.mock('../../hooks/useBranches', () => ({
    useBranches: () => ({
        data: { data: branchesData },
        isLoading: false,
        isError: false,
    }),
}));

vi.mock('@tanstack/react-query', async (importOriginal) => {
    const actual = await importOriginal<typeof import('@tanstack/react-query')>();

    return {
        ...actual,
        useQueryClient: () => ({ invalidateQueries }),
        useMutation: (config: Mutation) => {
            mutations.push(config);

            return {
                mutate: () => config.mutationFn(),
                isPending: false,
            };
        },
    };
});

vi.mock('../../components/ui/Button', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../../components/ui/Button')>();

    return {
        ...actual,
        Button: (props: ButtonProps) => {
            buttonProps.push(props);

            return (actual.Button as unknown as (props: ButtonProps) => ReactNode)(props);
        },
    };
});

vi.mock('../../components/ui/Input', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../../components/ui/Input')>();

    return {
        ...actual,
        Input: (props: InputProps) => {
            inputProps.push(props);

            return (actual.Input as unknown as (props: InputProps) => ReactNode)(props);
        },
    };
});

// SSR cannot keep edited state between renders; capture setter writes and re-render with overrides.
vi.mock('react', async (importOriginal) => {
    const actual = await importOriginal<typeof import('react')>();

    return {
        ...actual,
        useState: (initial: unknown) => {
            const index = state.call++;
            const resolved = typeof initial === 'function' ? (initial as () => unknown)() : initial;
            const value = index in state.overrides ? state.overrides[index] : resolved;

            return [
                value,
                (next: unknown) => {
                    const updated = typeof next === 'function'
                        ? (next as (current: unknown) => unknown)(value)
                        : next;

                    if (state.captureWrites) {
                        state.writes.push([index, updated]);
                    }
                },
            ];
        },
    };
});

import { PackagePlus } from 'lucide-react';

import { RestockMaterialButton, restockMaterialRowAction } from './RestockMaterialButton';

const QUANTITY = 1;

const branch = (id: string, name: string, isActive = true): Branch => ({
    id,
    name,
    code: null,
    address: null,
    phone: null,
    is_active: isActive,
    reseller_discount_percent: '0.00',
    min_dp_percent: '70.00',
    priority_high_fee_type: 'percent',
    priority_high_fee_value: '0.00',
    priority_urgent_fee_type: 'percent',
    priority_urgent_fee_value: '0.00',
    settings: null,
});

const branchOne = branch('b1', 'Cabang Satu');
const branchTwo = branch('b2', 'Cabang Dua');
const branchInactive = branch('b3', 'Cabang Tiga', false);

const stock = (branchId: string, branchName: string): MaterialStock => ({
    branch_id: branchId,
    branch_name: branchName,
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
    unit: 'm2',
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

function renderRestock(
    props: Partial<Material> = {},
    options: {
        role?: 'owner' | 'manager';
        branches?: Branch[];
        overrides?: Record<number, unknown>;
    } = {}
): string {
    auth.current = { role: options.role ?? 'owner', branch: null };
    branchesData.length = 0;
    branchesData.push(...(options.branches ?? []));
    state.call = 0;
    state.overrides = options.overrides ?? {};
    buttonProps.length = 0;
    inputProps.length = 0;
    mutations.length = 0;

    return renderToStaticMarkup(<RestockMaterialButton material={material(props)} />);
}

beforeEach(() => {
    invalidateQueries.mockClear();
    restockMaterial.mockReset();
    restockMaterial.mockResolvedValue({});
    state.writes.length = 0;
    state.captureWrites = false;
});

describe('RestockMaterialButton', () => {
    it('test_owner_sees_all_active_branches_even_without_stock', () => {
        const html = renderRestock(
            { stocks: [stock('b1', 'Cabang Satu')] },
            { branches: [branchOne, branchTwo, branchInactive] }
        );

        expect(html).toContain('<option value="b1">Cabang Satu</option>');
        expect(html).toContain('<option value="b2">Cabang Dua</option>');
        expect(html).not.toContain('Cabang Tiga');
    });

    it('test_owner_keeps_inactive_stock_branch_as_nonaktif_option', () => {
        const html = renderRestock(
            { stocks: [stock('b1', 'Cabang Satu'), stock('b3', 'Cabang Tiga')] },
            { branches: [branchOne, branchTwo, branchInactive] }
        );

        expect(html).toContain('<option value="b3">Cabang Tiga (nonaktif)</option>');
        expect(html).toContain('<option value="b2">Cabang Dua</option>');
    });

    it('test_owner_skips_soft_deleted_stock_branch', () => {
        const html = renderRestock(
            {
                stocks: [
                    stock('b1', 'Cabang Satu'),
                    stock('b9', 'Cabang Terhapus'),
                    { ...stock('b10', ''), branch_name: null },
                ],
            },
            { branches: [branchOne, branchTwo] }
        );

        expect(html).toContain('<option value="b1">Cabang Satu</option>');
        expect(html).not.toContain('Cabang Terhapus');
        expect(html).not.toContain('value="b9"');
        expect(html).not.toContain('value="b10"');
        expect(html).not.toContain('- (nonaktif)');
    });

    it('test_fractional_quantity_is_submittable', async () => {
        renderRestock({}, { role: 'manager' });

        const quantityInput = inputProps.find((props) => props.type === 'number');
        expect(quantityInput).toBeDefined();
        expect(quantityInput?.step).toBe('0.01');

        state.writes.length = 0;
        state.captureWrites = true;
        quantityInput?.onChange?.({ target: { value: '12.5' } });
        state.captureWrites = false;

        const quantityWrite = state.writes.find(([index]) => index === QUANTITY);
        expect(quantityWrite?.[1]).toBe('12.5');

        renderRestock(
            {},
            {
                role: 'manager',
                overrides: { [QUANTITY]: quantityWrite?.[1] },
            }
        );

        const submit = buttonProps.at(-1);
        expect(submit?.disabled).toBe(false);

        await submit?.onClick?.();

        expect(restockMaterial).toHaveBeenCalledWith(
            'm1',
            expect.objectContaining({ quantity: 12.5 })
        );
    });

    it('test_manager_gets_no_branch_selector', () => {
        const html = renderRestock(
            { stocks: [stock('b1', 'Cabang Satu')] },
            { role: 'manager', branches: [branchOne, branchTwo] }
        );

        expect(html).not.toContain('Cabang</label>');
        expect(html).not.toContain('<select');
    });

    it('test_success_invalidates_materials', () => {
        renderRestock({}, { role: 'manager' });

        mutations.at(-1)?.onSuccess();

        expect(invalidateQueries).toHaveBeenCalledWith({ queryKey: ['materials'] });
    });

    it('test_restock_descriptor_keeps_label_aria_and_selects_through', () => {
        const onSelect = vi.fn();
        const action = restockMaterialRowAction({ materialName: 'Kain Katun', onSelect });

        expect(action.label).toBe('Tambah Stok');
        expect(action.ariaLabel).toBe('Tambah stok Kain Katun');
        expect(action.icon).toBe(PackagePlus);
        expect(action.destructive).toBeUndefined();

        action.onSelect?.();
        expect(onSelect).toHaveBeenCalledTimes(1);
    });

    it('test_hideTrigger_controlled_open_omits_the_trigger_button', () => {
        auth.current = { role: 'manager', branch: null };
        branchesData.length = 0;
        state.call = 0;
        state.overrides = {};
        buttonProps.length = 0;
        inputProps.length = 0;
        mutations.length = 0;

        renderToStaticMarkup(
            <RestockMaterialButton material={material()} hideTrigger open onOpenChange={() => undefined} />
        );

        expect(buttonProps.some((props) => props['aria-label'] === 'Tambah stok Kain Katun')).toBe(false);
    });
});
