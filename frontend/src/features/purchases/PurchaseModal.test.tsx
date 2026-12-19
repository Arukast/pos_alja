import type { ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import type { Branch, Material, Supplier } from '../../api/types';
import { todayIso } from '../../lib/dates';
import { purchaseBaseQuantity } from '../../lib/purchase';

type QueryConfig = {
    queryKey: unknown[];
    queryFn?: () => Promise<unknown>;
    enabled?: boolean;
};

type MutationConfig = {
    mutationFn: () => Promise<unknown>;
    onSuccess: () => void;
    onError?: (error: unknown) => void;
};

type FieldProps = {
    label?: string;
    value?: unknown;
    onChange?: (event: { target: { value: string } }) => void;
};

type CapturedField = {
    label?: string;
    value?: unknown;
    onChange?: (event: { target: { value: string } }) => void;
};

const state = vi.hoisted(() => ({
    auth: { role: 'manager', branch: { id: 'b1', name: 'Cabang Satu' } } as {
        role: string;
        branch: { id: string; name: string } | null;
    },
    branches: [] as Branch[],
    suppliers: [] as Supplier[],
    materials: [] as Material[],
    queries: [] as QueryConfig[],
    mutations: [] as MutationConfig[],
    fields: [] as CapturedField[],
    invalidateQueries: vi.fn(),
    writes: [] as Array<[number, unknown]>,
    capture: false,
    call: 0,
    overrides: {} as Record<number, unknown>,
    api: {
        createPurchase: vi.fn(),
        materials: vi.fn(),
        suppliers: vi.fn(),
        branches: vi.fn(),
    },
}));

let activeOnClose: () => void = () => {};

vi.mock('react', async (importOriginal) => {
    const actual = await importOriginal<typeof import('react')>();

    return {
        ...actual,
        useState: (initial: unknown) => {
            const index = state.call++;
            const resolved =
                typeof initial === 'function' ? (initial as () => unknown)() : initial;
            const value = index in state.overrides ? state.overrides[index] : resolved;

            return [
                value,
                (next: unknown) => {
                    const updated =
                        typeof next === 'function'
                            ? (next as (current: unknown) => unknown)(value)
                            : next;

                    if (state.capture) {
                        state.writes.push([index, updated]);
                    }
                },
            ];
        },
    };
});

vi.mock('../../auth/useAuth', () => ({
    useAuth: () => ({ user: state.auth }),
}));

vi.mock('../../hooks/useBranches', () => ({
    useBranches: () => ({ data: { data: state.branches } }),
}));

vi.mock('../../api/queries', () => ({
    api: state.api,
}));

vi.mock('@tanstack/react-query', async (importOriginal) => {
    const actual = await importOriginal<typeof import('@tanstack/react-query')>();

    return {
        ...actual,
        useQueryClient: () => ({ invalidateQueries: state.invalidateQueries }),
        useQuery: (config: QueryConfig) => {
            state.queries.push(config);

            if (config.queryKey[0] === 'suppliers') {
                return {
                    data: { data: state.suppliers },
                    isLoading: false,
                    isError: false,
                    refetch: vi.fn(),
                };
            }

            if (config.queryKey[0] === 'materials') {
                return {
                    data: state.materials,
                    isLoading: false,
                    isError: false,
                    refetch: vi.fn(),
                };
            }

            return { data: undefined, isLoading: false, isError: false, refetch: vi.fn() };
        },
        useMutation: (config: MutationConfig) => {
            state.mutations.push(config);

            return {
                mutate: vi.fn(() => config.mutationFn()),
                isPending: false,
                isError: false,
                error: null,
                variables: undefined,
            };
        },
    };
});

vi.mock('../../components/ui/Input', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../../components/ui/Input')>();

    return {
        ...actual,
        Input: (props: FieldProps) => {
            state.fields.push({
                label: props.label,
                value: props.value,
                onChange: props.onChange,
            });

            return (actual.Input as unknown as (props: FieldProps) => ReactNode)(props);
        },
    };
});

vi.mock('../../components/ui/Select', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../../components/ui/Select')>();

    return {
        ...actual,
        Select: (props: FieldProps) => {
            state.fields.push({
                label: props.label,
                value: props.value,
                onChange: props.onChange,
            });

            return (actual.Select as unknown as (props: FieldProps) => ReactNode)(props);
        },
    };
});

import { PurchaseModal } from './PurchaseModal';

const branchOne: Branch = {
    id: 'b1',
    name: 'Cabang Satu',
    code: 'CBG-1',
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

const supplier = (overrides: Partial<Supplier> = {}): Supplier => ({
    id: 's1',
    name: 'CV Sinar Abadi',
    code: 'SUP-1',
    phone: null,
    email: null,
    address: null,
    payment_terms_days: 14,
    notes: null,
    is_active: true,
    outstanding_payable: '0.00',
    purchase_count: 0,
    created_at: '2026-12-15T00:00:00Z',
    updated_at: '2026-12-15T00:00:00Z',
    ...overrides,
});

const material = (overrides: Partial<Material> = {}): Material => ({
    id: 'm1',
    name: 'Flexi',
    type: null,
    dimensions: null,
    unit: 'm2',
    cost: '1000',
    price: '2000',
    is_active: true,
    category: null,
    purchase_unit: 'roll',
    conversion_factor: '224.0000',
    current_stock: null,
    min_stock: null,
    is_low_stock: null,
    stocks: [],
    ...overrides,
});

function renderModal(
    overrides: Record<number, unknown> = {},
    onClose: () => void = activeOnClose
): string {
    state.overrides = overrides;
    state.call = 0;
    state.fields = [];
    state.queries = [];
    state.mutations = [];
    activeOnClose = onClose;

    return renderToStaticMarkup(<PurchaseModal onClose={onClose} />);
}

function changeField(label: string, value: string): string {
    const field = state.fields.find((item) => item.label === label);

    expect(field).toBeDefined();
    expect(field!.onChange).toBeTypeOf('function');

    state.writes = [];
    state.capture = true;
    field!.onChange!({ target: { value } });
    state.capture = false;

    const overrides = { ...state.overrides };

    for (const [index, updated] of state.writes) {
        overrides[index] = updated;
    }

    return renderModal(overrides);
}

function fieldValue(label: string): unknown {
    return state.fields.find((item) => item.label === label)?.value;
}

beforeEach(() => {
    activeOnClose = () => {};
    state.auth = { role: 'manager', branch: { id: 'b1', name: 'Cabang Satu' } };
    state.branches = [branchOne];
    state.suppliers = [supplier()];
    state.materials = [material()];
    state.invalidateQueries.mockClear();
    state.api.createPurchase.mockReset();
    state.api.createPurchase.mockResolvedValue({ purchase: { id: 'p1' } });
    state.api.materials.mockReset();
    state.api.materials.mockResolvedValue({
        data: state.materials,
        links: { first: null, last: null, prev: null, next: null },
        meta: { current_page: 1, last_page: 1, per_page: 100, total: state.materials.length },
    });
    state.api.suppliers.mockReset();
    state.api.suppliers.mockResolvedValue({
        data: state.suppliers,
        links: { first: null, last: null, prev: null, next: null },
        meta: { current_page: 1, last_page: 1, per_page: 100, total: state.suppliers.length },
    });
});

describe('PurchaseModal conversion and defaults', () => {
    it('defaults the purchase unit and conversion factor from the selected material', () => {
        state.materials = [material(), material({ id: 'm2', name: 'Kertas', unit: 'lembar', purchase_unit: null, conversion_factor: '1.0000' })];

        let html = renderModal();
        html = changeField('Bahan', 'm1');

        expect(fieldValue('Satuan Beli')).toBe('roll');
        expect(fieldValue('Konversi')).toBe('224.0000');
        expect(html).toContain('224 m²');

        html = changeField('Bahan', 'm2');
        expect(fieldValue('Satuan Beli')).toBe('lembar');
        expect(fieldValue('Konversi')).toBe('1.0000');
    });

    it('updates the converted base quantity preview and subtotal', () => {
        expect(purchaseBaseQuantity('2', '224.0000')).toBe('448.00');
        expect(purchaseBaseQuantity('0.5', '1.5')).toBe('0.75');
        expect(() => purchaseBaseQuantity('abc', '1')).toThrow();

        renderModal();
        changeField('Bahan', 'm1');
        changeField('Jumlah Beli', '2');
        const html = changeField('Harga Satuan Beli', '5000');

        expect(html).toContain('448 m²');
        expect(html).toContain('Rp 10.000');
    });
});

describe('PurchaseModal Tempo and supplier fields', () => {
    it('submits purchase-unit payload with supplier, invoice, Tempo due date, and branch', async () => {
        state.auth = { role: 'owner', branch: null };
        const onClose = vi.fn();

        renderModal({}, onClose);
        changeField('Bahan', 'm1');
        changeField('Jumlah Beli', '2');
        changeField('Harga Satuan Beli', '5000');
        changeField('Pemasok', 's1');
        changeField('No. Invoice', 'INV-9');
        changeField('Metode Pembayaran', 'Tempo');
        changeField('Jatuh Tempo', '2026-12-20');
        changeField('Cabang', 'b1');

        const mutation = state.mutations[0];
        expect(mutation).toBeDefined();
        await mutation.mutationFn();

        expect(state.api.createPurchase).toHaveBeenCalledWith({
            branch_id: 'b1',
            purchased_at: todayIso(),
            supplier_id: 's1',
            supplier: null,
            invoice_number: 'INV-9',
            payment_method: 'Tempo',
            due_date: '2026-12-20',
            notes: null,
            idempotency_key: expect.any(String),
            items: [
                {
                    material_id: 'm1',
                    purchase_unit: 'roll',
                    purchase_quantity: '2',
                    purchase_unit_cost: '5000',
                    conversion_factor: '224.0000',
                },
            ],
        });
    });

    it('shows a free-text supplier field when no supplier is selected and submits it', async () => {
        let html = renderModal();
        expect(html).toContain('Nama pemasok (manual)');

        changeField('Bahan', 'm1');
        changeField('Harga Satuan Beli', '5000');
        changeField('Nama pemasok (manual)', 'Toko Lama');

        const mutation = state.mutations[0];
        await mutation.mutationFn();

        expect(state.api.createPurchase).toHaveBeenCalledWith(
            expect.objectContaining({
                supplier_id: null,
                supplier: 'Toko Lama',
                payment_method: 'Cash',
                due_date: null,
            })
        );

        html = renderModal();
        expect(html).toContain('Nama pemasok (manual)');
    });

    it('shows the due date field only for Tempo', () => {
        let html = renderModal();
        expect(html).not.toContain('>Jatuh Tempo</label>');

        html = changeField('Metode Pembayaran', 'Tempo');
        expect(html).toContain('>Jatuh Tempo</label>');
    });

    it('invalidates all affected queries, resets the idempotency key, and closes', () => {
        const onClose = vi.fn();
        renderModal({}, onClose);

        const mutation = state.mutations[0];
        state.writes = [];
        state.capture = true;
        mutation.onSuccess();
        state.capture = false;

        for (const key of [
            ['purchases'],
            ['materials'],
            ['owner', 'materials'],
            ['manager', 'materials'],
            ['owner', 'ledgers'],
            ['manager', 'ledgers'],
            ['dashboard'],
            ['suppliers'],
            ['inventory-valuation'],
            ['production'],
        ]) {
            expect(state.invalidateQueries).toHaveBeenCalledWith({ queryKey: key });
        }

        expect(state.writes.some(([index, value]) => index === 0 && typeof value === 'string')).toBe(
            true
        );
        expect(onClose).toHaveBeenCalled();
    });
});
