import { describe, expect, it } from 'vitest';

import type { Invoice, InvoiceRefund, Payment } from '../api/types';
import { cancellationSummary, deliveryFeeRow, receiptTotals } from './receipt';

function payment(overrides: Partial<Payment> = {}): Payment {
    return {
        id: 'pay-1',
        amount: '100000.00',
        cash_received: null,
        change_amount: null,
        payment_method: 'Cash',
        type: 'down_payment',
        cashier_name: 'Siti',
        created_at: '2026-11-30T10:00:00',
        ...overrides,
    };
}

function refund(overrides: Partial<InvoiceRefund> = {}): InvoiceRefund {
    return {
        id: 'refund-1',
        amount: '50000.00',
        refund_method: 'Transfer',
        refunded_at: '2026-12-01T10:00:00',
        reason: 'Kesalahan cetak',
        notes: null,
        ...overrides,
    };
}

function invoice(overrides: Partial<Invoice> = {}): Invoice {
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
        priority: 1,
        priority_fee_type: null,
        priority_fee_value: '0.00',
        priority_fee: '0.00',
        discount: '0.00',
        dp_amount: '0.00',
        accounts_receivable: '0.00',
        grand_total: '100000.00',
        orders: [],
        payments: [],
        ...overrides,
    };
}

describe('receiptTotals with delivery fee', () => {
    it('subtracts the delivery fee from Harga Jual and keeps the existing keys', () => {
        const totals = receiptTotals(
            invoice({
                discount: '10000.00',
                grand_total: '150000.00',
                delivery_method: 'delivery',
                delivery_fee: '20000.00',
            })
        );

        expect(totals).toEqual({
            hargaJual: 'Rp 140.000',
            diskon: 'Rp 10.000',
            total: 'Rp 150.000',
            dp: 'Rp 0',
            sisa: 'Rp 0',
            priorityFee: null,
            priorityLabel: null,
        });
        expect(Object.keys(totals)).toEqual([
            'hargaJual',
            'diskon',
            'total',
            'dp',
            'sisa',
            'priorityFee',
            'priorityLabel',
        ]);
    });

    it('treats a missing delivery fee as zero', () => {
        const totals = receiptTotals(invoice({ grand_total: '100000.00' }));

        expect(totals.hargaJual).toBe('Rp 100.000');
    });
});

describe('deliveryFeeRow', () => {
    it('returns a Biaya kirim row only when the delivery fee is positive', () => {
        expect(deliveryFeeRow(invoice({ delivery_fee: '20000.00' }))).toEqual({
            label: 'Biaya kirim',
            amount: 'Rp 20.000',
        });
        expect(deliveryFeeRow(invoice({ delivery_fee: '0.00' }))).toBeNull();
        expect(deliveryFeeRow(invoice())).toBeNull();
    });
});

describe('cancellationSummary', () => {
    it('returns a DP Hangus line for a customer-fault cancellation', () => {
        const lines = cancellationSummary(
            invoice({
                status: 3,
                cancel_fault: 'customer_fault',
                forfeited_amount: '50000.00',
                refunded_amount: '0.00',
                refunds: [],
            })
        );

        expect(lines).toEqual(['DP Hangus: Rp 50.000']);
    });

    it('returns a refund line using the latest refund method', () => {
        const lines = cancellationSummary(
            invoice({
                status: 3,
                cancel_fault: 'shop_fault',
                forfeited_amount: '0.00',
                refunded_amount: '50000.00',
                refunds: [
                    refund({ id: 'refund-1', refund_method: 'QRIS', refunded_at: '2026-12-01T10:00:00' }),
                    refund({ id: 'refund-2', refund_method: 'Transfer', refunded_at: '2026-12-01T11:00:00' }),
                ],
            })
        );

        expect(lines).toEqual(['Pengembalian Dana (Transfer): Rp 50.000']);
    });

    it('returns both forfeit and refund lines when a partial refund leaves a forfeited remainder', () => {
        const lines = cancellationSummary(
            invoice({
                status: 3,
                cancel_fault: 'shop_fault',
                forfeited_amount: '10000.00',
                refunded_amount: '40000.00',
                refunds: [refund({ refund_method: 'Cash' })],
            })
        );

        expect(lines).toEqual([
            'DP Hangus: Rp 10.000',
            'Pengembalian Dana (Tunai): Rp 40.000',
        ]);
    });

    it('falls back to the latest payment method when refund rows are absent', () => {
        const lines = cancellationSummary(
            invoice({
                status: 3,
                cancel_fault: 'shop_fault',
                forfeited_amount: '0.00',
                refunded_amount: '30000.00',
                refunds: undefined,
                payments: [payment({ payment_method: 'QRIS' })],
            })
        );

        expect(lines).toEqual(['Pengembalian Dana (QRIS): Rp 30.000']);
    });

    it('returns no lines when forfeited and refunded amounts are zero or absent', () => {
        expect(cancellationSummary(invoice())).toEqual([]);
        expect(
            cancellationSummary(
                invoice({
                    status: 3,
                    cancel_fault: 'customer_fault',
                    forfeited_amount: '0.00',
                    refunded_amount: '0.00',
                    refunds: [],
                })
            )
        ).toEqual([]);
    });
});
