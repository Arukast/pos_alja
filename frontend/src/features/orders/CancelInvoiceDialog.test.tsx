import type { ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { afterEach, describe, expect, it, vi } from 'vitest';

import { api } from '../../api/queries';
import type { Invoice } from '../../api/types';
import {
    buildCancelPayload,
    CancelInvoiceDialog,
    validateCancelForm,
} from './CancelInvoiceDialog';

type MutationConfig = {
    mutationFn: (payload: unknown) => Promise<unknown>;
    onSuccess?: () => void;
    onError?: (error: unknown) => void;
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
    invalidateQueries: vi.fn(),
    onClose: vi.fn(),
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

// CancelInvoiceDialog state order: reason, fault, refundMethod, refundAmount, refundNotes, errors, notice.
const REASON = 0;
const FAULT = 1;
const REFUND_METHOD = 2;
const REFUND_AMOUNT = 3;
const REFUND_NOTES = 4;

const invoice = (overrides: Partial<Invoice> = {}): Invoice => ({
    id: 'inv-1',
    invoice_number: 'INV-001',
    branch: null,
    customer: { id: 'cust-1', name: 'Toko Sinar', phone: null },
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
    dp_amount: '50000.00',
    accounts_receivable: '50000.00',
    grand_total: '100000.00',
    orders: [],
    ...overrides,
});

function renderDialog(
    overrides: Record<number, unknown> = {},
    invoiceOverrides: Partial<Invoice> = {}
): string {
    state.overrides = overrides;
    state.call = 0;
    state.buttons = [];
    state.mutations = [];
    state.writes = [];
    state.capture = false;
    state.invalidateQueries.mockClear();
    state.onClose.mockClear();

    return renderToStaticMarkup(
        <CancelInvoiceDialog invoice={invoice(invoiceOverrides)} onClose={state.onClose} />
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

function clickSubmit(): void {
    const button = state.buttons.find((props) => props.children === 'Batalkan Invoice');

    expect(button).toBeDefined();
    button?.onClick?.();
}

afterEach(() => {
    vi.restoreAllMocks();
});

describe('CancelInvoiceDialog', () => {
    it('renders the fault radios for a paid invoice with customer fault selected by default', () => {
        const html = renderDialog();

        expect(html).toContain('Kesalahan Pelanggan (DP Hangus / Tidak Dikembalikan)');
        expect(html).toContain('Kesalahan Percetakan (Pengembalian Dana / Refund)');
        expect(html).toContain('Alasan pembatalan');
        expect(html).not.toContain('Metode Pengembalian');
        expect(html).not.toContain('Jumlah Pengembalian');
    });

    it('hides the fault radios and refund fields for an unpaid invoice', () => {
        const html = renderDialog({}, { status: 0, dp_amount: '0.00', accounts_receivable: '100000.00' });

        expect(html).not.toContain('Kesalahan Pelanggan');
        expect(html).not.toContain('Kesalahan Percetakan');
        expect(html).not.toContain('Metode Pengembalian');
        expect(html).not.toContain('Jumlah Pengembalian');
    });

    it('shows refund fields for shop fault with the amount defaulted to dp_amount', () => {
        const html = renderDialog({ [FAULT]: 'shop_fault' });

        expect(html).toContain('Metode Pengembalian');
        expect(html).toContain('Jumlah Pengembalian');
        expect(html).toContain('>Catatan<');
        expect(html).toMatch(/<label[^>]*>Metode Pengembalian.*?<\/label><select/);
        expect(html).toContain('<option value="Cash">Cash</option>');
        expect(html).toContain('<option value="Transfer">Transfer</option>');
        expect(html).toContain('<option value="QRIS">QRIS</option>');
        expect(html).toContain('value="50000.00"');
    });

    it('submits only reason and customer_fault for a customer-fault cancellation', () => {
        const spy = vi.spyOn(api, 'cancelInvoice').mockResolvedValue({ invoice: invoice() });

        renderDialog({ [REASON]: '  Pembeli membatalkan  ' });
        clickSubmit();

        expect(spy).toHaveBeenCalledWith('inv-1', {
            reason: 'Pembeli membatalkan',
            fault: 'customer_fault',
        });

        const [, payload] = spy.mock.calls[0]!;
        expect(payload).not.toHaveProperty('refund_method');
        expect(payload).not.toHaveProperty('refund_amount');
        expect(payload).not.toHaveProperty('refund_notes');
    });

    it('submits refund fields for a shop-fault cancellation', () => {
        const spy = vi.spyOn(api, 'cancelInvoice').mockResolvedValue({ invoice: invoice() });

        renderDialog({
            [REASON]: '  Salah cetak  ',
            [FAULT]: 'shop_fault',
            [REFUND_METHOD]: 'Transfer',
            [REFUND_AMOUNT]: '40000',
            [REFUND_NOTES]: '  Diganti transfer  ',
        });
        clickSubmit();

        expect(spy).toHaveBeenCalledWith('inv-1', {
            reason: 'Salah cetak',
            fault: 'shop_fault',
            refund_method: 'Transfer',
            refund_amount: 40000,
            refund_notes: 'Diganti transfer',
        });
    });

    it('submits only the reason for an unpaid invoice', () => {
        const spy = vi.spyOn(api, 'cancelInvoice').mockResolvedValue({ invoice: invoice() });

        renderDialog(
            { [REASON]: 'Salah input pesanan' },
            { status: 0, dp_amount: '0.00', accounts_receivable: '100000.00' }
        );
        clickSubmit();

        expect(spy).toHaveBeenCalledWith('inv-1', { reason: 'Salah input pesanan' });
        const [, payload] = spy.mock.calls[0]!;
        expect(payload).not.toHaveProperty('fault');
    });

    it('validates reason, refund method, and refund amount before calling the API', () => {
        const spy = vi.spyOn(api, 'cancelInvoice').mockResolvedValue({ invoice: invoice() });

        expect(validateCancelForm({
            isPaid: true,
            reason: 'ab',
            fault: 'customer_fault',
            refundMethod: '',
            refundAmount: '0',
            refundNotes: '',
        }, 50000)).toEqual({
            reason: 'Alasan wajib 3-255 karakter.',
        });
        expect(validateCancelForm({
            isPaid: true,
            reason: 'Salah cetak',
            fault: 'shop_fault',
            refundMethod: '',
            refundAmount: '50000',
            refundNotes: '',
        }, 50000)).toEqual({
            refund_method: 'Metode pengembalian dana wajib dipilih.',
        });
        expect(validateCancelForm({
            isPaid: true,
            reason: 'Salah cetak',
            fault: 'shop_fault',
            refundMethod: 'Cash',
            refundAmount: '0',
            refundNotes: '',
        }, 50000)).toHaveProperty('refund_amount');
        expect(validateCancelForm({
            isPaid: true,
            reason: 'Salah cetak',
            fault: 'shop_fault',
            refundMethod: 'Cash',
            refundAmount: '60000',
            refundNotes: '',
        }, 50000)).toEqual({
            refund_amount: 'Jumlah pengembalian tidak boleh melebihi total pembayaran.',
        });
        expect(validateCancelForm({
            isPaid: true,
            reason: 'Salah cetak',
            fault: 'shop_fault',
            refundMethod: 'Cash',
            refundAmount: '50000',
            refundNotes: '',
        }, 50000)).toEqual({});

        renderDialog({ [REASON]: 'ab' });
        clickSubmit();
        expect(spy).not.toHaveBeenCalled();
    });

    it('renders validation errors after a blocked submit', () => {
        renderDialog({ [REASON]: 'ab' });
        state.writes = [];
        state.capture = true;
        clickSubmit();
        state.capture = false;

        const applied = overridesFromWrites({ [REASON]: 'ab' }, state.writes);

        expect(renderDialog(applied)).toContain('Alasan wajib 3-255 karakter.');
    });

    it('invalidates invoice, orders, designer, dashboard, cashier pickup, shifts, and reports after success', () => {
        vi.spyOn(api, 'cancelInvoice').mockResolvedValue({ invoice: invoice() });

        renderDialog({ [REASON]: 'Pembeli membatalkan' });
        clickSubmit();
        state.mutations[0]?.onSuccess?.();

        for (const key of [
            ['invoices'],
            ['designer', 'invoices'],
            ['invoice'],
            ['orders'],
            ['dashboard'],
            ['cashier', 'pickup'],
            ['cashier-shifts'],
            ['reports'],
        ]) {
            expect(state.invalidateQueries).toHaveBeenCalledWith({ queryKey: key });
        }

        expect(state.invalidateQueries).not.toHaveBeenCalledWith({ queryKey: ['cashier', 'shifts'] });
        expect(state.invalidateQueries).not.toHaveBeenCalledWith({ queryKey: ['shifts'] });
        expect(state.onClose).toHaveBeenCalled();
    });

    it('builds payloads from raw form values', () => {
        expect(buildCancelPayload({
            isPaid: false,
            reason: '  Batal  ',
            fault: 'shop_fault',
            refundMethod: 'Cash',
            refundAmount: '1000',
            refundNotes: 'Diabaikan',
        })).toEqual({ reason: 'Batal' });

        expect(buildCancelPayload({
            isPaid: true,
            reason: '  Batal  ',
            fault: 'shop_fault',
            refundMethod: 'QRIS',
            refundAmount: '25000.50',
            refundNotes: '   ',
        })).toEqual({
            reason: 'Batal',
            fault: 'shop_fault',
            refund_method: 'QRIS',
            refund_amount: 25000.5,
        });
    });
});
