import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';

import type { Invoice } from '../../api/types';
import { DpOverrideDialog } from './DpOverrideDialog';

// DpOverrideDialog owns the first four useState calls: percent, reason, errors, notice.
const PERCENT = 0;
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

            return [index in stateOverrides ? stateOverrides[index] : resolved, vi.fn()];
        },
    };
});

const invoice: Invoice = {
    id: 'inv-1',
    invoice_number: 'INV-001',
    branch: null,
    customer: null,
    designer: null,
    created_date: '2026-11-30',
    deadline: null,
    status: 0,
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
    effective_min_dp_percent: '70.00',
    min_dp_override_percent: null,
    min_dp_override_reason: null,
};

function renderDialog(
    overrides: Record<number, unknown> = {},
    invoiceOverrides: Partial<Invoice> = {}
): string {
    stateOverrides = overrides;
    stateCall = 0;

    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });

    return renderToStaticMarkup(
        <QueryClientProvider client={queryClient}>
            <DpOverrideDialog invoice={{ ...invoice, ...invoiceOverrides }} onClose={vi.fn()} />
        </QueryClientProvider>
    );
}

function saveButton(html: string): string {
    return /<button[^>]*>Simpan<\/button>/.exec(html)?.[0] ?? '';
}

/** The class list contains `disabled:` variants, so match the attribute itself. */
function saveDisabled(html: string): boolean {
    return /\sdisabled=""/.test(saveButton(html));
}

describe('DpOverrideDialog', () => {
    it('prefills the current override, shows the pinned copy and blocks submit without a reason', () => {
        const html = renderDialog({}, { min_dp_override_percent: '25.00' });

        expect(html).toContain('Atur Minimal DP');
        expect(html).toContain('Berlaku sebelum pembayaran pertama.');
        expect(html).toContain('value="25.00"');
        expect(html).toContain('required=""');
        expect(saveDisabled(html)).toBe(true);
    });

    it('enables submit once the reason is 3-255 characters', () => {
        expect(saveDisabled(renderDialog({ [PERCENT]: '25', [REASON]: 'ab' }))).toBe(true);
        expect(saveDisabled(renderDialog({ [PERCENT]: '25', [REASON]: 'Kesepakatan khusus' }))).toBe(false);
        expect(saveDisabled(renderDialog({ [PERCENT]: '25', [REASON]: 'a'.repeat(256) }))).toBe(true);
    });

    it('keeps submit disabled for a percent outside 0-100', () => {
        expect(saveDisabled(renderDialog({ [PERCENT]: '150', [REASON]: 'Kesepakatan khusus' }))).toBe(true);
        expect(saveDisabled(renderDialog({ [PERCENT]: '-1', [REASON]: 'Kesepakatan khusus' }))).toBe(true);
    });

    it('allows clearing the override without a reason', () => {
        const html = renderDialog({ [PERCENT]: '' }, { min_dp_override_percent: '25.00' });

        expect(saveDisabled(html)).toBe(false);
    });

    it('drops the HTML required flag while the override is being cleared', () => {
        expect(renderDialog({}, { min_dp_override_percent: '25.00' })).toContain('required=""');
        expect(renderDialog({ [PERCENT]: '' }, { min_dp_override_percent: '25.00' })).not.toContain(
            'required=""'
        );
    });
});
