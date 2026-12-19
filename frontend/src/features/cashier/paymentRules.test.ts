import { describe, expect, it } from 'vitest';

import {
    cashReceivedError,
    dpAmountError,
    firstDpMinimum,
    settlementCashField,
    settlementCashPayload,
    settlementCashValue,
    visibleFieldError,
} from './paymentRules';

describe('firstDpMinimum', () => {
    it('takes 70% of the grand total rounded to two decimals', () => {
        expect(firstDpMinimum('100000.00')).toBe(70000);
        expect(firstDpMinimum('100001.00')).toBe(70000.7);
        expect(firstDpMinimum('0.00')).toBe(0);
    });

    it('applies the configured branch or invoice percent', () => {
        expect(firstDpMinimum('100000.00', 0)).toBe(0);
        expect(firstDpMinimum('100000.00', 12.5)).toBe(12500);
        expect(firstDpMinimum('100001.00', 25)).toBe(25000.25);
    });
});

describe('dpAmountError', () => {
    it('requires a non-empty amount even when the minimum is zero', () => {
        expect(dpAmountError('', 70000)).toBe('Jumlah pembayaran wajib diisi.');
        expect(dpAmountError('', 0)).toBe('Jumlah pembayaran wajib diisi.');
    });

    it('rejects an amount below the first-DP minimum', () => {
        expect(dpAmountError('69999', 70000)).toBe('DP pertama minimal Rp 70.000.');
    });

    it('accepts the exact minimum, a larger amount, and any later DP', () => {
        expect(dpAmountError('70000', 70000)).toBeNull();
        expect(dpAmountError('70001', 70000)).toBeNull();
        expect(dpAmountError('20000', 0)).toBeNull();
    });
});

describe('cashReceivedError', () => {
    it('requires a non-empty cash amount even when the settlement is zero', () => {
        expect(cashReceivedError('', 30000)).toBe('Uang diterima wajib diisi.');
        expect(cashReceivedError('', 0)).toBe('Uang diterima wajib diisi.');
    });

    it('rejects cash below the settlement amount', () => {
        expect(cashReceivedError('29999.99', 30000)).toBe(
            'Uang diterima kurang dari jumlah pelunasan.'
        );
    });

    it('accepts the exact amount, change, and zero cash for a zero settlement', () => {
        expect(cashReceivedError('30000', 30000)).toBeNull();
        expect(cashReceivedError('30001', 30000)).toBeNull();
        expect(cashReceivedError('0', 0)).toBeNull();
    });
});

describe('settlementCashField', () => {
    it('describes the editable, required cash field', () => {
        expect(settlementCashField('Cash', 30000)).toEqual({
            label: 'Uang diterima',
            hint: 'Minimal Rp 30.000 (jumlah pelunasan).',
            readOnly: false,
            required: true,
            showChange: true,
        });
    });

    it('describes the read-only non-cash field for Transfer and QRIS', () => {
        const expected = {
            label: 'Nominal dibayar',
            hint: 'Sesuai jumlah pelunasan.',
            readOnly: true,
            required: false,
            showChange: false,
        };

        expect(settlementCashField('Transfer', 30000)).toEqual(expected);
        expect(settlementCashField('QRIS', 30000)).toEqual(expected);
    });
});

describe('settlement cash value and payload', () => {
    it('uses typed cash for Cash', () => {
        expect(settlementCashValue('Cash', '29999', 30000)).toBe('29999');
        expect(settlementCashPayload('Cash', '29999', 30000)).toBe(29999);
    });

    it('uses the settlement amount for Transfer and QRIS even with stale cash', () => {
        expect(settlementCashValue('Transfer', '1', 30000)).toBe('30000');
        expect(settlementCashPayload('Transfer', '1', 30000)).toBe(30000);
        expect(settlementCashValue('QRIS', '', 30000)).toBe('30000');
        expect(settlementCashPayload('QRIS', '', 30000)).toBe(30000);
    });
});

describe('visibleFieldError', () => {
    it('uses the amount error in down-payment mode', () => {
        expect(visibleFieldError('down_payment', 'Cash', { amount: 'jumlah DP invalid' })).toBe(
            'jumlah DP invalid'
        );
    });

    it('does not read a discount error in settlement mode', () => {
        expect(visibleFieldError('settlement', 'Transfer', { discount: 'diskon invalid' })).toBeUndefined();
        expect(visibleFieldError('settlement', 'Cash', { discount: 'diskon invalid' })).toBeUndefined();
    });

    it('uses the cash error for Cash settlement', () => {
        expect(
            visibleFieldError('settlement', 'Cash', { cash_received: 'uang diterima kurang' })
        ).toBe('uang diterima kurang');
    });

    it('ignores the cash error for non-cash settlement so the notice shows', () => {
        expect(
            visibleFieldError('settlement', 'Transfer', { cash_received: 'stale cash error' })
        ).toBeUndefined();
        expect(
            visibleFieldError('settlement', 'QRIS', { cash_received: 'stale cash error' })
        ).toBeUndefined();
    });

    it('returns undefined when only the invoice error is mapped', () => {
        expect(
            visibleFieldError('settlement', 'Cash', { invoice: 'Invoice sudah dibatalkan.' })
        ).toBeUndefined();
    });
});
