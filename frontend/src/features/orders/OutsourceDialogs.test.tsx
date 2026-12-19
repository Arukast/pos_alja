import type { ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { api } from '../../api/queries';
import type { Order, Paginated, Supplier } from '../../api/types';
import {
    buildAssignOutsourcePayload,
    buildReceiveOutsourcePayload,
    OutsourceAssignDialog,
    OutsourceCancelDialog,
    OutsourceReceiveDialog,
    validateAssignOutsourceForm,
    validateReceiveOutsourceForm,
} from './OutsourceDialogs';

type MutationConfig = {
    mutationFn: (payload: unknown) => Promise<unknown>;
    onSuccess?: () => void;
    onError?: (error: unknown) => void;
};

type QueryConfig = {
    queryKey: readonly unknown[];
    queryFn: () => Promise<unknown>;
};

type CapturedButton = {
    children?: ReactNode;
    onClick?: () => void;
    disabled?: boolean;
    loading?: boolean;
};

const state = vi.hoisted(() => ({
    overrides: {} as Record<number, unknown>,
    call: 0,
    writes: [] as Array<[number, unknown]>,
    capture: false,
    buttons: [] as CapturedButton[],
    mutations: [] as MutationConfig[],
    queries: [] as QueryConfig[],
    invalidateQueries: vi.fn(),
    onClose: vi.fn(),
    suppliersPage: null as Paginated<Supplier> | null,
}));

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

vi.mock('@tanstack/react-query', async (importOriginal) => {
    const actual = await importOriginal<typeof import('@tanstack/react-query')>();

    return {
        ...actual,
        useQueryClient: () => ({ invalidateQueries: state.invalidateQueries }),
        useQuery: (config: QueryConfig) => {
            state.queries.push(config);

            return { data: state.suppliersPage, isLoading: false, isError: false };
        },
        useMutation: (config: MutationConfig) => {
            state.mutations.push(config);

            return {
                mutate: (payload: unknown) => {
                    void config.mutationFn(payload);
                },
                isPending: false,
            };
        },
    };
});

vi.mock('../../components/ui/Button', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../../components/ui/Button')>();

    return {
        ...actual,
        Button: (props: CapturedButton) => {
            state.buttons.push(props);

            return (
                <button type="button" disabled={Boolean(props.disabled || props.loading)} onClick={props.onClick}>
                    {props.children}
                </button>
            );
        },
    };
});

const supplier = (overrides: Partial<Supplier> = {}): Supplier => ({
    id: 'sup-1',
    name: 'CV Offset Jaya',
    code: 'OFF',
    phone: null,
    email: null,
    address: null,
    payment_terms_days: 0,
    notes: null,
    is_active: true,
    outstanding_payable: '0.00',
    purchase_count: 0,
    created_at: '2026-12-01T00:00:00Z',
    updated_at: '2026-12-01T00:00:00Z',
    ...overrides,
});

const order = (overrides: Partial<Order> = {}): Order => ({
    id: 'order-1',
    product_id: null,
    material_id: null,
    product: 'Buku Offset',
    material: null,
    customer_type: 'Reguler',
    file_name: null,
    notes: null,
    area: '0',
    width: null,
    length: null,
    quantity: '1',
    selected_attributes: [],
    ordered_at: '2026-11-30',
    designer_id: null,
    status: 0,
    pickup_status: 0,
    requires_design: false,
    design_mode: 'file_ready',
    design_status: 0,
    design_approved_at: null,
    priority: 1,
    is_manual_price: false,
    ...overrides,
});

// OutsourceAssignDialog state order: supplierId, vendorName, outsourceCost, notes, errors, notice.
const ASSIGN_SUPPLIER = 0;
const ASSIGN_VENDOR = 1;
const ASSIGN_COST = 2;
const ASSIGN_NOTES = 3;

// OutsourceReceiveDialog state order: actualCost, notes, errors, notice.
const RECEIVE_COST = 0;
const RECEIVE_NOTES = 1;

function resetState(overrides: Record<number, unknown> = {}): void {
    state.overrides = overrides;
    state.call = 0;
    state.writes = [];
    state.capture = false;
    state.buttons = [];
    state.mutations = [];
    state.queries = [];
    state.invalidateQueries.mockClear();
    state.onClose.mockClear();
}

function renderAssign(overrides: Record<number, unknown> = {}): string {
    resetState(overrides);

    return renderToStaticMarkup(
        <OutsourceAssignDialog order={order()} onClose={state.onClose} />
    );
}

function renderReceive(overrides: Record<number, unknown> = {}): string {
    resetState(overrides);

    return renderToStaticMarkup(
        <OutsourceReceiveDialog order={order()} onClose={state.onClose} />
    );
}

function renderCancel(): string {
    resetState();

    return renderToStaticMarkup(
        <OutsourceCancelDialog order={order()} onClose={state.onClose} />
    );
}

function overridesFromWrites(
    base: Record<number, unknown>,
    writes: Array<[number, unknown]>
): Record<number, unknown> {
    const next = { ...base };

    for (const [index, value] of writes) {
        next[index] = value;
    }

    return next;
}

function clickButton(label: string): void {
    const button = state.buttons.find((props) => props.children === label);

    expect(button).toBeDefined();
    button?.onClick?.();
}

beforeEach(() => {
    state.suppliersPage = {
        data: [supplier()],
        links: { first: null, last: null, prev: null, next: null },
        meta: { current_page: 1, last_page: 1, per_page: 100, total: 1 },
    };
});

afterEach(() => {
    vi.restoreAllMocks();
});

describe('OutsourceAssignDialog', () => {
    it('renders the supplier select, manual vendor field, cost, and notes', async () => {
        const suppliersSpy = vi.spyOn(api, 'suppliers').mockResolvedValue(state.suppliersPage!);
        const html = renderAssign();

        expect(html).toContain('Kirim ke Makloon');
        expect(html).toContain('Pemasok');
        expect(html).toContain('CV Offset Jaya');
        expect(html).toContain('Nama vendor');
        expect(html).toContain('Biaya makloon');
        expect(html).toContain('Catatan');

        await state.queries[0]?.queryFn();

        expect(suppliersSpy).toHaveBeenCalledWith({ is_active: 1, per_page: 100 });
    });

    it('requires a supplier or manual vendor and a non-negative cost', () => {
        expect(validateAssignOutsourceForm({
            supplierId: '',
            vendorName: '   ',
            outsourceCost: '1000',
            notes: '',
        })).toEqual({ vendor_name: 'Pilih pemasok atau isi nama vendor.' });

        expect(validateAssignOutsourceForm({
            supplierId: '',
            vendorName: 'CV A',
            outsourceCost: '',
            notes: '',
        })).toHaveProperty('outsource_cost');
        expect(validateAssignOutsourceForm({
            supplierId: '',
            vendorName: 'CV A',
            outsourceCost: '-1',
            notes: '',
        })).toHaveProperty('outsource_cost');
        expect(validateAssignOutsourceForm({
            supplierId: '',
            vendorName: 'CV A',
            outsourceCost: '0',
            notes: '',
        })).toEqual({});

        const spy = vi.spyOn(api, 'assignOutsource').mockResolvedValue({ order: order() });
        renderAssign({ [ASSIGN_COST]: '1000' });
        clickButton('Kirim ke Makloon');
        expect(spy).not.toHaveBeenCalled();
    });

    it('shows validation errors after a blocked submit', () => {
        renderAssign({ [ASSIGN_COST]: '1000' });
        state.writes = [];
        state.capture = true;
        clickButton('Kirim ke Makloon');
        state.capture = false;

        const applied = overridesFromWrites({ [ASSIGN_COST]: '1000' }, state.writes);
        expect(renderAssign(applied)).toContain('Pilih pemasok atau isi nama vendor.');
    });

    it('submits manual vendor payload with trimmed values', () => {
        const spy = vi.spyOn(api, 'assignOutsource').mockResolvedValue({ order: order() });

        renderAssign({
            [ASSIGN_VENDOR]: '  CV Offset Mandiri  ',
            [ASSIGN_COST]: '150000',
            [ASSIGN_NOTES]: '  Cepat  ',
        });
        clickButton('Kirim ke Makloon');

        expect(spy).toHaveBeenCalledWith('order-1', {
            outsource_cost: 150000,
            vendor_name: 'CV Offset Mandiri',
            notes: 'Cepat',
        });
        const [, payload] = spy.mock.calls[0]!;
        expect(payload).not.toHaveProperty('supplier_id');
    });

    it('submits supplier_id without manual vendor name when a supplier is selected', () => {
        const spy = vi.spyOn(api, 'assignOutsource').mockResolvedValue({ order: order() });

        renderAssign({
            [ASSIGN_SUPPLIER]: 'sup-1',
            [ASSIGN_VENDOR]: 'Diabaikan',
            [ASSIGN_COST]: '200000',
        });
        clickButton('Kirim ke Makloon');

        expect(spy).toHaveBeenCalledWith('order-1', {
            outsource_cost: 200000,
            supplier_id: 'sup-1',
        });
        const [, payload] = spy.mock.calls[0]!;
        expect(payload).not.toHaveProperty('vendor_name');

        state.mutations[0]?.onSuccess?.();
        for (const key of [['orders'], ['invoice'], ['outsource'], ['dashboard']]) {
            expect(state.invalidateQueries).toHaveBeenCalledWith({ queryKey: key });
        }
        expect(state.onClose).toHaveBeenCalled();
    });

    it('builds the typed payload', () => {
        expect(buildAssignOutsourcePayload({
            supplierId: '',
            vendorName: '  CV Manual  ',
            outsourceCost: ' 75000.50 ',
            notes: '',
        })).toEqual({
            outsource_cost: 75000.5,
            vendor_name: 'CV Manual',
        });
    });
});

describe('OutsourceReceiveDialog', () => {
    it('renders optional actual cost and notes', () => {
        const html = renderReceive();

        expect(html).toContain('Terima dari Vendor');
        expect(html).toContain('Biaya aktual');
        expect(html).toContain('Catatan');
    });

    it('submits an empty payload when optional fields are blank', () => {
        const spy = vi.spyOn(api, 'receiveOutsource').mockResolvedValue({ order: order() });

        renderReceive();
        clickButton('Terima dari Vendor');

        expect(spy).toHaveBeenCalledWith('order-1', {});
    });

    it('submits actual_cost and notes when provided', () => {
        const spy = vi.spyOn(api, 'receiveOutsource').mockResolvedValue({ order: order() });

        renderReceive({ [RECEIVE_COST]: '175000', [RECEIVE_NOTES]: '  Sesuai  ' });
        clickButton('Terima dari Vendor');

        expect(spy).toHaveBeenCalledWith('order-1', {
            actual_cost: 175000,
            notes: 'Sesuai',
        });

        state.mutations[0]?.onSuccess?.();
        for (const key of [['orders'], ['invoice'], ['outsource'], ['dashboard']]) {
            expect(state.invalidateQueries).toHaveBeenCalledWith({ queryKey: key });
        }
        expect(state.onClose).toHaveBeenCalled();
    });

    it('rejects a negative actual cost', () => {
        const spy = vi.spyOn(api, 'receiveOutsource').mockResolvedValue({ order: order() });

        expect(validateReceiveOutsourceForm('-5')).toHaveProperty('actual_cost');
        expect(validateReceiveOutsourceForm('')).toEqual({});
        expect(validateReceiveOutsourceForm('0')).toEqual({});

        renderReceive({ [RECEIVE_COST]: '-5' });
        clickButton('Terima dari Vendor');
        expect(spy).not.toHaveBeenCalled();
    });

    it('builds the typed payload', () => {
        expect(buildReceiveOutsourcePayload('175000', '  Sesuai  ')).toEqual({
            actual_cost: 175000,
            notes: 'Sesuai',
        });
        expect(buildReceiveOutsourcePayload('   ', '   ')).toEqual({});
    });
});

describe('OutsourceCancelDialog', () => {
    it('confirms and calls the cancel outsource API', () => {
        const spy = vi.spyOn(api, 'cancelOutsource').mockResolvedValue({ order: order() });

        const html = renderCancel();
        expect(html).toContain('Batalkan Makloon');
        expect(html).toContain('Buku Offset');

        clickButton('Batalkan Makloon');
        expect(spy).toHaveBeenCalledWith('order-1');

        state.mutations[0]?.onSuccess?.();
        for (const key of [['orders'], ['invoice'], ['outsource'], ['dashboard']]) {
            expect(state.invalidateQueries).toHaveBeenCalledWith({ queryKey: key });
        }
        expect(state.onClose).toHaveBeenCalled();
    });
});
