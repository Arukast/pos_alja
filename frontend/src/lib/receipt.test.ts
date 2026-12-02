import { describe, expect, it } from 'vitest';

import type { Invoice, Payment } from '../api/types';
import { downPaymentLabel, receiptTotals } from './receipt';

function payment(overrides: Partial<Payment> = {}): Payment {
    return {
        id: 'pay-1',
        amount: '100000.00',
        cash_received: null,
        change_amount: null,
        payment_method: 'QRIS',
        type: 'down_payment',
        cashier_name: 'Siti',
        created_at: '2026-11-30T10:00:00',
        ...overrides,
    };
}

function invoice(payments?: Payment[]): Invoice {
    return {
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
        discount: '0.00',
        dp_amount: '100000.00',
        accounts_receivable: '0.00',
        grand_total: '100000.00',
        orders: [],
        payments,
    };
}

describe('downPaymentLabel', () => {
    it('names the method when every down-payment row shares one', () => {
        expect(downPaymentLabel(invoice([payment()]))).toBe('DP (QRIS)');
        expect(downPaymentLabel(invoice([
            payment({ id: 'pay-1', payment_method: 'Cash' }),
            payment({ id: 'pay-2', payment_method: 'Cash' }),
        ]))).toBe('DP (Tunai)');
        expect(downPaymentLabel(invoice([payment({ payment_method: 'Transfer' })]))).toBe('DP (Transfer)');
    });

    it('ignores non-down-payment rows when reading the method', () => {
        expect(downPaymentLabel(invoice([
            payment({ id: 'pay-1', type: 'settlement', payment_method: 'Transfer' }),
            payment({ id: 'pay-2', payment_method: 'QRIS' }),
        ]))).toBe('DP (QRIS)');
    });

    it('returns plain DP for mixed down-payment methods', () => {
        expect(downPaymentLabel(invoice([
            payment({ id: 'pay-1', payment_method: 'QRIS' }),
            payment({ id: 'pay-2', payment_method: 'Cash' }),
        ]))).toBe('DP');
    });

    it('returns plain DP with no down-payment rows or no payments', () => {
        expect(downPaymentLabel(invoice([payment({ type: 'settlement' })]))).toBe('DP');
        expect(downPaymentLabel(invoice([]))).toBe('DP');
        expect(downPaymentLabel(invoice())).toBe('DP');
    });
});

describe('receiptTotals', () => {
    it('keeps the existing money shape', () => {
        const totals = receiptTotals({
            ...invoice(),
            discount: '10000.00',
            dp_amount: '20000.00',
            accounts_receivable: '70000.00',
        });

        expect(totals).toEqual({
            hargaJual: 'Rp 110.000',
            diskon: 'Rp 10.000',
            total: 'Rp 100.000',
            dp: 'Rp 20.000',
            sisa: 'Rp 70.000',
        });
    });
});
