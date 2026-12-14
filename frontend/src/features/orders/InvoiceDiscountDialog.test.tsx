import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { type ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';

import { api } from '../../api/queries';
import type { Invoice } from '../../api/types';
import { InvoiceDiscountDialog } from './InvoiceDiscountDialog';

type MutationConfig = { mutationFn: () => Promise<unknown> };
type ButtonProps = { children?: ReactNode; onClick?: () => void; disabled?: boolean };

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

// The dialog owns the first four useState calls: amount, reason, errors, notice.
const AMOUNT = 0;
const REASON = 1;

let stateCall = 0;
let stateOverrides: Record<number, unknown> = {};

vi.mock('react', async (importOriginal) => {
    const actual = await importOriginal<typeof import('react')>();

    return {
        ...actual,
        useState: (initial: unknown) => {
            const index = stateCall++;
            const resolved = typeof initial === 'function' ? (initial as () => unknown)() : initial;
            const value = index in stateOverrides ? stateOverrides[index] : resolved;

            return [value, vi.fn()];
        },
    };
});

const invoice = (overrides: Partial<Invoice> = {}): Invoice => ({
    id: 'inv-1',
    invoice_number: 'INV-001',
    branch: null,
    customer: null,
    designer: null,
    created_date: '2026-11-30',
    deadline: null,
    status: 1,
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
    dp_amount: '70000.00',
    accounts_receivable: '30000.00',
    grand_total: '100000.00',
    total_cost: '60000.00',
    ...overrides,
});

function renderDialog(
    overrides: Record<number, unknown> = {},
    invoiceOverrides: Partial<Invoice> = {}
): string {
    stateOverrides = overrides;
    stateCall = 0;
    buttonProps.length = 0;
    mutations.length = 0;

    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });

    return renderToStaticMarkup(
        <QueryClientProvider client={queryClient}>
            <InvoiceDiscountDialog invoice={invoice(invoiceOverrides)} onClose={vi.fn()} />
        </QueryClientProvider>
    );
}

function clickSave(): void {
    const save = buttonProps.find((props) => props.children === 'Simpan');

    expect(save).toBeDefined();
    (save?.onClick as () => void)?.();
}

describe('InvoiceDiscountDialog', () => {
    it('renders the discount amount and reason fields', () => {
        const html = renderDialog();

        expect(html).toMatch(/<label[^>]*>Diskon<\/label>/);
        expect(html).toMatch(/<label[^>]*>Alasan<\/label>/);
        expect(html).toContain('>Simpan<');
    });

    it('keeps Simpan disabled until the reason is 3-255 characters', () => {
        const disabled = /<button[^>]*disabled=""[^>]*>Simpan<\/button>/;

        expect(renderDialog({ [AMOUNT]: '10000', [REASON]: 'ab' })).toMatch(disabled);
        expect(renderDialog({ [AMOUNT]: '10000', [REASON]: '   ' })).toMatch(disabled);
        expect(renderDialog({ [AMOUNT]: '10000', [REASON]: 'a'.repeat(256) })).toMatch(disabled);
        expect(renderDialog({ [AMOUNT]: '10000', [REASON]: 'abc' })).not.toMatch(disabled);
    });

    it('warns when the discounted total drops below the base cost', () => {
        expect(renderDialog({ [AMOUNT]: '50000' })).toContain(
            'Total setelah diskon lebih kecil dari biaya dasar'
        );
        expect(renderDialog()).not.toContain('Total setelah diskon lebih kecil dari biaya dasar');
    });

    it('measures the warning against the pre-discount subtotal', () => {
        // grand_total already carries the stored discount; PATCH replaces it.
        const stored = { grand_total: '90.00', discount: '10.00', total_cost: '85.00' };

        expect(renderDialog({ [AMOUNT]: '5' }, stored)).not.toContain(
            'Total setelah diskon lebih kecil dari biaya dasar'
        );
        expect(renderDialog({ [AMOUNT]: '10' }, stored)).not.toContain(
            'Total setelah diskon lebih kecil dari biaya dasar'
        );
        expect(renderDialog({ [AMOUNT]: '20' }, stored)).toContain(
            'Total setelah diskon lebih kecil dari biaya dasar'
        );
    });

    it('submits the amount with a trimmed reason', () => {
        const spy = vi
            .spyOn(api, 'applyInvoiceDiscount')
            .mockResolvedValue({ invoice: invoice() });

        renderDialog({ [AMOUNT]: '10000', [REASON]: '  kesepakatan khusus  ' });
        clickSave();

        expect(spy).toHaveBeenCalledWith('inv-1', {
            discount: 10000,
            reason: 'kesepakatan khusus',
        });

        spy.mockRestore();
    });
});
