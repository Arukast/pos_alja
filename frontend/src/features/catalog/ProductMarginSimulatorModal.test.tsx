import type { ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import type {
    ProductSimulationCell,
    ProductSimulationResponse,
} from '../../api/types';
import type { FormValues } from '../../components/admin/CrudPage';

type ButtonProps = {
    children?: ReactNode;
    disabled?: boolean;
    onClick?: () => void;
    [key: string]: unknown;
};

type QueryOptions = {
    queryKey: unknown[];
    queryFn: () => Promise<ProductSimulationResponse>;
};

type QueryState = {
    isLoading: boolean;
    isError: boolean;
    error?: unknown;
    data?: ProductSimulationResponse;
    refetch: () => Promise<unknown>;
};

type InputProps = {
    label?: string;
    value?: string;
    onChange?: (event: { target: { value: string } }) => void;
    [key: string]: unknown;
};

const queryMock = vi.hoisted(() => ({
    options: null as QueryOptions | null,
    state: null as QueryState | null,
}));

const stateHarness = vi.hoisted(() => ({
    index: 0,
    overrides: {} as Record<number, unknown>,
    writes: [] as Array<[number, unknown]>,
}));

const buttonProps: ButtonProps[] = [];
const inputProps: InputProps[] = [];

vi.mock('react', async (importOriginal) => {
    const actual = await importOriginal<typeof import('react')>();

    return {
        ...actual,
        useState: ((initial: unknown) => {
            const index = stateHarness.index++;
            const resolved = typeof initial === 'function'
                ? (initial as () => unknown)()
                : initial;
            const value = index in stateHarness.overrides
                ? stateHarness.overrides[index]
                : resolved;

            return [
                value,
                (next: unknown) => {
                    const updated = typeof next === 'function'
                        ? (next as (current: unknown) => unknown)(value)
                        : next;
                    stateHarness.writes.push([index, updated]);
                },
            ];
        }) as typeof actual.useState,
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

vi.mock('@tanstack/react-query', async (importOriginal) => {
    const actual = await importOriginal<typeof import('@tanstack/react-query')>();

    return {
        ...actual,
        useQuery: (options: QueryOptions) => {
            queryMock.options = options;
            const state = queryMock.state;

            if (!state) {
                throw new Error('Query state was not configured for the test.');
            }

            return state;
        },
    };
});

vi.mock('../../api/queries', () => ({
    api: {
        simulateProduct: vi.fn(),
    },
}));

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

import { api } from '../../api/queries';
import {
    ProductMarginSimulatorModal,
    simulatorDraftFromValues,
} from './ProductMarginSimulatorModal';

const positiveReguler: ProductSimulationCell = {
    subtotal: '125000.00',
    cost: '80000.00',
    profit: '45000.00',
    margin_percent: '36.00',
    unit_price: '12500.00',
    negative_margin: false,
};

const positiveReseller: ProductSimulationCell = {
    subtotal: '112500.00',
    cost: '80000.00',
    profit: '32500.00',
    margin_percent: '28.89',
    unit_price: '11250.00',
    negative_margin: false,
};

const negativeReguler: ProductSimulationCell = {
    subtotal: '90000.00',
    cost: '100000.00',
    profit: '-10000.00',
    margin_percent: '-11.11',
    unit_price: '9000.00',
    negative_margin: true,
};

const negativeReseller: ProductSimulationCell = {
    subtotal: '80000.00',
    cost: '100000.00',
    profit: '-20000.00',
    margin_percent: '-25.00',
    unit_price: '8000.00',
    negative_margin: true,
};

function response(
    rows: ProductSimulationResponse['rows'],
    hasNegativeMargin = false
): ProductSimulationResponse {
    return { rows, has_negative_margin: hasNegativeMargin };
}

function setQueryState(partial: Partial<QueryState>) {
    queryMock.state = {
        isLoading: false,
        isError: false,
        data: undefined,
        refetch: vi.fn().mockResolvedValue(undefined),
        ...partial,
    };
}

function renderModal({
    draft,
    sellingUnit,
    fixedRollWidth,
    onClose = vi.fn(),
}: {
    draft?: Record<string, unknown> | null;
    sellingUnit?: string;
    fixedRollWidth?: string | number | null;
    onClose?: () => void;
} = {}) {
    stateHarness.index = 0;
    inputProps.length = 0;

    return renderToStaticMarkup(
        <ProductMarginSimulatorModal
            productId="p1"
            productName="Spanduk"
            draft={draft}
            sellingUnit={sellingUnit}
            fixedRollWidth={fixedRollWidth}
            onClose={onClose}
        />
    );
}

beforeEach(() => {
    buttonProps.length = 0;
    inputProps.length = 0;
    stateHarness.index = 0;
    stateHarness.overrides = {};
    stateHarness.writes = [];
    queryMock.options = null;
    vi.mocked(api.simulateProduct).mockReset();
    vi.mocked(api.simulateProduct).mockResolvedValue(response([]));
    setQueryState({
        data: response([
            {
                quantity: 1,
                reguler: positiveReguler,
                reseller: positiveReseller,
            },
            {
                quantity: 10,
                reguler: positiveReguler,
                reseller: positiveReseller,
            },
        ]),
    });
});

describe('ProductMarginSimulatorModal', () => {
    it('test_calls_simulate_api_and_renders_matrix_values', async () => {
        const onClose = vi.fn();
        const html = renderModal({ onClose });

        expect(queryMock.options).not.toBeNull();

        await queryMock.options!.queryFn();

        expect(api.simulateProduct).toHaveBeenCalledWith('p1', {});
        expect(html).toContain('Simulasi Margin');
        expect(html).toContain('Spanduk');
        expect(html).toContain('Jumlah');
        expect(html).toContain('Reguler');
        expect(html).toContain('Reseller');
        expect(html).toContain('Subtotal');
        expect(html).toContain('Biaya');
        expect(html).toContain('Laba');
        expect(html).toContain('Margin');
        expect(html).toContain('Harga satuan');
        expect(html).toContain('Rp 125.000');
        expect(html).toContain('Rp 80.000');
        expect(html).toContain('Rp 45.000');
        expect(html).toContain('36%');
        expect(html).toContain('Rp 12.500');
        expect(html).toContain('Rp 112.500');
        expect(html).toContain('28,89%');
        expect(html).toContain('>10</td>');

        const closeButton = buttonProps.find((props) => props.children === 'Tutup');
        expect(closeButton).toBeDefined();
        closeButton?.onClick?.();
        expect(onClose).toHaveBeenCalledTimes(1);
    });

    it('test_passes_unsaved_draft_to_simulate_api', async () => {
        const draft = {
            price: '75000.00',
            tiers: [{ min_qty: 10, tier_basis: 'quantity', pricing_mode: 'percent_discount' }],
        };

        renderModal({ draft });

        await queryMock.options!.queryFn();

        expect(api.simulateProduct).toHaveBeenCalledWith('p1', { draft });
    });

    it('test_m2_sends_default_width_and_length_on_open_and_updates_request', async () => {
        const html = renderModal({ sellingUnit: 'm2' });

        expect(html).toContain('Lebar (m)');
        expect(html).toContain('Panjang (m)');
        const widthInput = inputProps.find((props) => props.label === 'Lebar (m)');
        const lengthInput = inputProps.find((props) => props.label === 'Panjang (m)');
        expect(widthInput?.value).toBe('1');
        expect(lengthInput?.value).toBe('1');
        expect(queryMock.options?.queryKey).toEqual([
            'product-margin-simulator',
            'p1',
            null,
            { width: 1, length: 1 },
        ]);

        await queryMock.options!.queryFn();

        expect(api.simulateProduct).toHaveBeenCalledWith('p1', { width: 1, length: 1 });

        vi.mocked(api.simulateProduct).mockClear();
        widthInput?.onChange?.({ target: { value: '2.5' } });
        lengthInput?.onChange?.({ target: { value: '3' } });
        expect(stateHarness.writes).toEqual([
            [0, '2.5'],
            [1, '3'],
        ]);

        stateHarness.overrides = { 0: '2.5', 1: '3' };
        renderModal({ sellingUnit: 'm2' });

        expect(queryMock.options?.queryKey).toEqual([
            'product-margin-simulator',
            'p1',
            null,
            { width: 2.5, length: 3 },
        ]);

        await queryMock.options!.queryFn();

        expect(api.simulateProduct).toHaveBeenCalledWith('p1', { width: 2.5, length: 3 });
    });

    it('test_meter_lari_sends_length_only_and_shows_roll_width_hint', async () => {
        const html = renderModal({ sellingUnit: 'meter_lari', fixedRollWidth: '0.60' });

        expect(html).toContain('Panjang (m)');
        expect(html).not.toContain('Lebar (m)');
        expect(html).toContain('Lebar roll: 0.6 m');
        expect(inputProps.find((props) => props.label === 'Panjang (m)')?.value).toBe('1');
        expect(queryMock.options?.queryKey).toEqual([
            'product-margin-simulator',
            'p1',
            null,
            { length: 1 },
        ]);

        await queryMock.options!.queryFn();

        expect(api.simulateProduct).toHaveBeenCalledWith('p1', { length: 1 });
        expect(vi.mocked(api.simulateProduct).mock.calls[0][1]).not.toHaveProperty('width');

        stateHarness.overrides = { 1: '2.5' };
        renderModal({ sellingUnit: 'meter_lari', fixedRollWidth: '0.60' });

        await queryMock.options!.queryFn();

        expect(api.simulateProduct).toHaveBeenLastCalledWith('p1', { length: 2.5 });
        expect(vi.mocked(api.simulateProduct).mock.lastCall?.[1]).not.toHaveProperty('width');

        const withoutRollWidth = renderModal({ sellingUnit: 'meter_lari', fixedRollWidth: null });
        expect(withoutRollWidth).not.toContain('Lebar roll');
    });

    it('test_non_dimensional_product_sends_no_dimensions_and_renders_no_dimension_inputs', async () => {
        const html = renderModal({ sellingUnit: 'pcs' });

        expect(html).not.toContain('Lebar (m)');
        expect(html).not.toContain('Panjang (m)');
        expect(html).not.toContain('Lebar roll');
        expect(queryMock.options?.queryKey).toEqual([
            'product-margin-simulator',
            'p1',
            null,
            {},
        ]);

        await queryMock.options!.queryFn();

        expect(api.simulateProduct).toHaveBeenCalledWith('p1', {});
    });

    it('test_m2_with_draft_sends_draft_and_dimensions', async () => {
        const draft = { price: '75000.00' };

        renderModal({ draft, sellingUnit: 'm2' });

        await queryMock.options!.queryFn();

        expect(api.simulateProduct).toHaveBeenCalledWith('p1', {
            draft,
            width: 1,
            length: 1,
        });
    });

    it('test_empty_dimensions_do_not_crash_and_send_zero_for_server_validation', async () => {
        stateHarness.overrides = { 0: '', 1: '' };

        const html = renderModal({ sellingUnit: 'm2' });

        expect(html).toContain('Lebar (m)');

        await queryMock.options!.queryFn();

        expect(api.simulateProduct).toHaveBeenCalledWith('p1', { width: 0, length: 0 });
    });

    it('test_highlights_negative_reguler_and_reseller_cells_and_shows_warning', () => {
        setQueryState({
            data: response(
                [
                    {
                        quantity: 1,
                        reguler: negativeReguler,
                        reseller: positiveReseller,
                    },
                    {
                        quantity: 10,
                        reguler: positiveReguler,
                        reseller: negativeReseller,
                    },
                ],
                true
            ),
        });

        const html = renderModal();

        expect(html).toContain('role="alert"');
        expect(html).toContain('Terdapat margin negatif');
        expect(html).toContain('-Rp 10.000');
        expect(html).toContain('-Rp 20.000');
        expect(html).toContain('role="status"');
        expect(html).toContain('aria-label="Margin negatif Reguler untuk jumlah 1"');
        expect(html).toContain('aria-label="Margin negatif Reseller untuk jumlah 10"');
        expect(html).toContain('bg-red-50');
        expect(html).toContain('dark:bg-red-500/10');
        expect(html).toContain('text-red-700');
        expect(html).toContain('dark:text-red-300');
        expect(html).toContain('Margin negatif');
        expect(html.match(/role="status"/g)).toHaveLength(2);
    });

    it('test_renders_loading_state', () => {
        setQueryState({ isLoading: true, data: undefined });

        const html = renderModal();

        expect(html).toContain('Memuat simulasi margin');
        expect(html).not.toContain('Jumlah');
    });

    it('test_renders_error_state_and_retry_refetches', () => {
        const refetch = vi.fn().mockResolvedValue(undefined);
        setQueryState({
            isError: true,
            error: new Error('Harga belum valid.'),
            data: undefined,
            refetch,
        });

        const html = renderModal();

        expect(html).toContain('Simulasi margin gagal dimuat');
        expect(html).toContain('Harga belum valid.');
        expect(html).toContain('Coba lagi');

        const retryButton = buttonProps.find((props) => props.children === 'Coba lagi');
        expect(retryButton).toBeDefined();
        retryButton?.onClick?.();
        expect(refetch).toHaveBeenCalledTimes(1);
    });

    it('test_renders_empty_state_when_no_rows_are_returned', () => {
        setQueryState({ data: response([]) });

        const html = renderModal();

        expect(html).toContain('Belum ada data simulasi');
        expect(html).not.toContain('Terdapat margin negatif');
    });

    it('test_simulator_draft_from_values_keeps_only_present_simulator_keys', () => {
        const values: FormValues = {
            name: 'Spanduk',
            price: '100000.00',
            cost: '60000.00',
            setup_fee: '5000.00',
            setup_cost: '2000.00',
            min_charge_amount: '25000.00',
            min_charge_unit: '0.5',
            min_charge_mode: 'per_piece',
            double_sided_price_multiplier: '1.8',
            pages_per_sheet: '2',
            material_ids: ['m1'],
            tiers: [
                {
                    id: 't1',
                    min_qty: '10',
                    tier_basis: 'quantity',
                    pricing_mode: 'percent_discount',
                    discount_percent: '10.00',
                    unit_price: '',
                    note: 'ignored',
                },
                {
                    id: 't2',
                    min_qty: 100,
                    tier_basis: 'charge_units',
                    pricing_mode: 'fixed_unit_price',
                    unit_price: '4000.00',
                },
            ],
        };

        expect(simulatorDraftFromValues(values)).toEqual({
            price: '100000.00',
            cost: '60000.00',
            setup_fee: '5000.00',
            setup_cost: '2000.00',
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
                {
                    min_qty: 100,
                    tier_basis: 'charge_units',
                    pricing_mode: 'fixed_unit_price',
                    unit_price: '4000.00',
                },
            ],
        });

        expect(simulatorDraftFromValues({ name: 'Baru', cost: '1000.00' })).toEqual({
            cost: '1000.00',
        });
        expect(simulatorDraftFromValues({ tiers: [{ min_qty: 5 }] })).toEqual({
            tiers: [{ min_qty: 5 }],
        });
    });
});
