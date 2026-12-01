import { describe, expect, it } from 'vitest';

import { cashReceivedError, dpAmountError, firstDpMinimum } from './paymentRules';

describe('firstDpMinimum', () => {
    it('takes 70% of the grand total rounded to two decimals', () => {
        expect(firstDpMinimum('100000.00')).toBe(70000);
        expect(firstDpMinimum('100001.00')).toBe(70000.7);
        expect(firstDpMinimum('0.00')).toBe(0);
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
