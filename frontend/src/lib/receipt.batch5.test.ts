import { describe, expect, it } from 'vitest';

import type { Invoice, InvoiceRefund, Payment } from '../api/types';
import { cancellationSummary, deliveryFeeRow, receiptPaymentRows, receiptStatusStamp, receiptTotals } from './receipt';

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

describe('receiptPaymentRows', () => {
    it('renders chronological payments plus Tunai and Kembali for the latest cash payment', () => {
        const rows = receiptPaymentRows(invoice({
            payments: [
                payment({
                    id: 'pay-1',
                    type: 'down_payment',
                    payment_method: 'Transfer',
                    amount: '320000.00',
                    created_at: '2026-12-19T12:30:00',
                }),
                payment({
                    id: 'pay-2',
                    type: 'settlement',
                    payment_method: 'Cash',
                    amount: '138200.00',
                    cash_received: '150000.00',
                    change_amount: '11800.00',
                    created_at: '2026-12-20T09:15:00',
                }),
            ],
        }));

        expect(rows).toHaveLength(4);
        expect(rows[0]?.label).toBe('DP');
        expect(rows[0]?.detail).toMatch(/^Transfer · /);
        expect(rows[0]?.amount).toBe('Rp 320.000');
        expect(rows[1]?.label).toBe('Pelunasan');
        expect(rows[1]?.detail).toMatch(/^Tunai · /);
        expect(rows[1]?.amount).toBe('Rp 138.200');
        expect(rows[2]).toEqual({ label: 'Tunai', amount: 'Rp 150.000' });
        expect(rows[3]).toEqual({ label: 'Kembali', amount: 'Rp 11.800' });
    });

    it('renders a Z-suffixed payment timestamp by wall clock without timezone shifting', () => {
        const rows = receiptPaymentRows(invoice({
            payments: [
                payment({
                    id: 'pay-1',
                    type: 'down_payment',
                    payment_method: 'Transfer',
                    amount: '100000.00',
                    created_at: '2026-12-19T12:30:00Z',
                }),
            ],
        }));

        expect(rows).toHaveLength(1);
        expect(rows[0]?.detail).toBe('Transfer · 19 Des, 12.30');
    });

    it('omits Tunai and Kembali when the latest payment is not cash', () => {
        const rows = receiptPaymentRows(invoice({
            payments: [
                payment({ id: 'pay-1', payment_method: 'QRIS', created_at: '2026-12-19T10:00:00' }),
                payment({
                    id: 'pay-2',
                    type: 'settlement',
                    payment_method: 'Transfer',
                    cash_received: '150000.00',
                    change_amount: '50000.00',
                    created_at: '2026-12-20T10:00:00',
                }),
            ],
        }));

        expect(rows).toHaveLength(2);
        expect(rows.map((row) => row.label)).not.toContain('Tunai');
        expect(rows.map((row) => row.label)).not.toContain('Kembali');
    });

    it('shows only the payment row when the latest cash payment has no tendered amount', () => {
        const rows = receiptPaymentRows(invoice({
            payments: [payment({
                payment_method: 'Cash',
                amount: '50000.00',
                cash_received: null,
                change_amount: null,
            })],
        }));

        expect(rows).toHaveLength(1);
        expect(rows[0]?.amount).toBe('Rp 50.000');
    });

    it('falls back to legacy DP and Pelunasan rows when no payments are recorded', () => {
        expect(receiptPaymentRows(invoice({
            payments: [],
            dp_amount: '32000.00',
            accounts_receivable: '0.00',
            grand_total: '100000.00',
        }))).toEqual([
            { label: 'DP', amount: 'Rp 32.000' },
            { label: 'Pelunasan', amount: 'Rp 68.000' },
        ]);
    });

    it('returns no rows when there are no payments and no legacy fallback applies', () => {
        expect(receiptPaymentRows(invoice({ payments: [] }))).toEqual([]);
        expect(receiptPaymentRows(invoice({
            payments: [],
            dp_amount: '32000.00',
            accounts_receivable: '68000.00',
        }))).toEqual([]);
        expect(receiptPaymentRows(invoice({ payments: undefined }))).toEqual([]);
    });
});

describe('receiptStatusStamp', () => {
    it('maps invoice statuses to stamp text and defaults unknown values', () => {
        expect(receiptStatusStamp(0)).toBe('STATUS: BELUM DIBAYAR');
        expect(receiptStatusStamp(1)).toBe('STATUS: DP (BELUM LUNAS)');
        expect(receiptStatusStamp(2)).toBe('STATUS: LUNAS');
        expect(receiptStatusStamp(3)).toBe('STATUS: DIBATALKAN');
        expect(receiptStatusStamp(99)).toBe('STATUS: BELUM DIBAYAR');
    });
});
