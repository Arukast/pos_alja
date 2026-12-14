import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { type ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';

import type { Invoice } from '../../api/types';
import { AuthProvider } from '../../auth/AuthProvider';
import { CheckoutDialog } from './CheckoutDialog';

type MutationConfig = { mutationFn: () => Promise<unknown> };
type ButtonProps = { children?: ReactNode; onClick?: () => void; [key: string]: unknown };
type SelectProps = {
    label?: string;
    value?: unknown;
    onChange?: (event: { target: { value: string } }) => void;
    [key: string]: unknown;
};

const apiCalls: Array<{ method: 'downPayment' | 'settle'; data: Record<string, unknown> }> = [];

vi.mock('../../api/queries', () => ({
    api: {
        downPayment: (_id: string, data: Record<string, unknown>) => {
            apiCalls.push({ method: 'downPayment', data });
            return Promise.resolve({});
        },
        settle: (_id: string, data: Record<string, unknown>) => {
            apiCalls.push({ method: 'settle', data });
            return Promise.resolve({});
        },
    },
}));

const mutations: MutationConfig[] = [];

vi.mock('@tanstack/react-query', async (importOriginal) => {
    const actual = await importOriginal<typeof import('@tanstack/react-query')>();

    return {
        ...actual,
        useMutation: (config: MutationConfig) => {
            mutations.push(config);
            return { mutate: vi.fn(() => config.mutationFn()), isPending: false };
        },
    };
});

const buttonProps: ButtonProps[] = [];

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

const selectProps: SelectProps[] = [];

vi.mock('../../components/ui/Select', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../../components/ui/Select')>();

    return {
        ...actual,
        Select: (props: SelectProps) => {
            selectProps.push(props);
            return (actual.Select as unknown as (props: SelectProps) => ReactNode)(props);
        },
    };
});

// AuthProvider owns the first two useState calls (user, loading); CheckoutDialog owns the next six.
const MODE = 2;
const AMOUNT = 3;
const CASH_RECEIVED = 4;
const METHOD = 5;

let stateCall = 0;
let stateOverrides: Record<number, unknown> = {};
const stateWrites: Array<[number, unknown]> = [];
let captureStateWrites = false;

// SSR cannot keep edited state between renders; capture setter writes and re-render with overrides.
vi.mock('react', async (importOriginal) => {
    const actual = await importOriginal<typeof import('react')>();

    return {
        ...actual,
        useState: (initial: unknown) => {
            const index = stateCall++;
            const resolved = typeof initial === 'function' ? (initial as () => unknown)() : initial;
            const value = index in stateOverrides ? stateOverrides[index] : resolved;

            return [
                value,
                (next: unknown) => {
                    const updated = typeof next === 'function'
                        ? (next as (current: unknown) => unknown)(value)
                        : next;

                    if (captureStateWrites) {
                        stateWrites.push([index, updated]);
                    }
                },
            ];
        },
    };
});

const invoice = (status: number): Invoice => ({
    id: 'inv-1',
    invoice_number: 'INV-001',
    branch: null,
    customer: null,
    designer: null,
    created_date: '2026-11-30',
    deadline: null,
    status,
    pickup_status: 0,
    pickup_date: null,
    follow_up: false,
    follow_up_note: null,
    cancelled_at: null,
    cancel_reason: null,
    source: 0,
    priority: 1,
    priority_fee_type: null,
    priority_fee_value: '0.00',
    priority_fee: '0.00',
    discount: '0.00',
    dp_amount: '0.00',
    accounts_receivable: '100000.00',
    grand_total: '100000.00',
});

function renderDialog(
    status: number,
    overrides: Record<number, unknown> = {},
    invoiceOverrides: Partial<Invoice> = {}
): string {
    stateOverrides = overrides;
    stateCall = 0;
    buttonProps.length = 0;
    selectProps.length = 0;
    mutations.length = 0;
    apiCalls.length = 0;

    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });

    return renderToStaticMarkup(
        <QueryClientProvider client={queryClient}>
            <AuthProvider>
                <CheckoutDialog
                    invoice={{ ...invoice(status), ...invoiceOverrides }}
                    onClose={vi.fn()}
                />
            </AuthProvider>
        </QueryClientProvider>
    );
}

function clickConfirm(): void {
    const confirm = buttonProps.find((props) => props.children === 'Konfirmasi');

    expect(confirm).toBeDefined();
    (confirm?.onClick as () => void)?.();
}

describe('CheckoutDialog payment guards', () => {
    it('shows the first-DP minimum hint on an unpaid invoice', () => {
        const html = renderDialog(0);

        expect(html).toContain('Minimal Rp 70.000 (70% dari total pesanan).');
        expect(html).toContain('aria-required="true"');
        expect(html).not.toContain('Diatur khusus');
    });

    it('uses the invoice effective minimum and flags an override', () => {
        const html = renderDialog(0, {}, {
            effective_min_dp_percent: '25.00',
            min_dp_override_percent: '25.00',
        });

        expect(html).toContain('Minimal Rp 25.000 (25% dari total pesanan).');
        expect(html).toContain('Diatur khusus');
    });

    it('shows the settlement minimum hint on a DP invoice', () => {
        const html = renderDialog(1);

        expect(html).toContain('Uang diterima');
        expect(html).toContain('Minimal Rp 100.000 (jumlah pelunasan).');
        expect(html).toContain('aria-required="true"');
        expect(html).not.toContain('Opsional.');
        expect(html).not.toContain('Wajib diisi.');
    });
});

describe('CheckoutDialog down payment cash input', () => {
    it('test_dp_mode_shows_cash_input_only_for_cash', () => {
        expect(renderDialog(1)).toContain('Uang diterima');

        expect(renderDialog(1, { [MODE]: 'down_payment' })).toContain('Uang diterima');

        stateWrites.length = 0;
        captureStateWrites = true;
        const onChange = selectProps.at(-1)?.onChange;
        expect(onChange).toBeTypeOf('function');
        (onChange as (event: { target: { value: string } }) => void)({
            target: { value: 'Transfer' },
        });
        captureStateWrites = false;

        expect(stateWrites).toContainEqual([CASH_RECEIVED, '']);

        const overrides: Record<number, unknown> = { [MODE]: 'down_payment' };
        for (const [index, value] of stateWrites) {
            overrides[index] = value;
        }

        expect(renderDialog(1, overrides)).not.toContain('Uang diterima');
    });

    it('test_dp_mutation_body_carries_cash_received_for_cash', () => {
        renderDialog(0, {
            [MODE]: 'down_payment',
            [AMOUNT]: '70000',
            [CASH_RECEIVED]: '80000',
        });

        clickConfirm();

        expect(apiCalls.find((call) => call.method === 'downPayment')?.data).toMatchObject({
            amount: 70000,
            payment_method: 'Cash',
            cash_received: 80000,
        });
    });

    it('test_dp_mutation_body_sends_null_cash_received_for_non_cash', () => {
        renderDialog(0, {
            [MODE]: 'down_payment',
            [AMOUNT]: '70000',
            [CASH_RECEIVED]: '80000',
            [METHOD]: 'Transfer',
        });

        clickConfirm();

        expect(apiCalls.find((call) => call.method === 'downPayment')?.data).toMatchObject({
            amount: 70000,
            payment_method: 'Transfer',
            cash_received: null,
        });
    });
});

describe('CheckoutDialog settlement cash payload', () => {
    it('sends the nominal as cash_received for a non-cash settlement', () => {
        renderDialog(1, { [METHOD]: 'Transfer' });

        clickConfirm();

        expect(apiCalls.find((call) => call.method === 'settle')?.data).toMatchObject({
            payment_method: 'Transfer',
            cash_received: 100000,
        });
    });
});

describe('CheckoutDialog priority fee', () => {
    it('shows the priority fee row in the breakdown when the fee is positive', () => {
        const html = renderDialog(1, {}, { priority: 2, priority_fee: '15000.00' });

        expect(html).toMatch(/<dt[^>]*>Biaya prioritas<\/dt>/);
        expect(html).toContain('Rp 15.000');
    });

    it('omits the priority fee row when the fee is zero', () => {
        expect(renderDialog(1)).not.toContain('Biaya prioritas');
    });
});

describe('CheckoutDialog manual discount removal', () => {
    it('has no discount input in settlement mode', () => {
        const html = renderDialog(1);

        expect(html).not.toMatch(/<label[^>]*>Diskon<\/label>/);
    });

    it('shows an existing invoice discount read-only', () => {
        const html = renderDialog(1, {}, { discount: '15000.00' });

        expect(html).toMatch(/<dt[^>]*>Diskon<\/dt>/);
        expect(html).toContain('Rp 15.000');
    });

    it('sends a settlement payload without a discount key', () => {
        renderDialog(1, { [METHOD]: 'Transfer' });

        clickConfirm();

        const data = apiCalls.find((call) => call.method === 'settle')?.data ?? {};

        expect(data).not.toHaveProperty('discount');
    });
});
