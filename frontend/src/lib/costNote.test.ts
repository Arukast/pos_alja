import { describe, expect, it } from 'vitest';

import { costNote } from './costNote';

describe('costNote', () => {
    it('returns the exact note when cost exceeds price', () => {
        expect(costNote('150000', '100000')).toBe(
            'Biaya dasar lebih besar dari harga dasar — cek kembali'
        );
    });

    it('returns the exact note when price is zero and cost is positive', () => {
        expect(costNote('150000', '0.00')).toBe(
            'Biaya dasar lebih besar dari harga dasar — cek kembali'
        );
    });

    it('returns null when cost equals price', () => {
        expect(costNote('100000', '100000')).toBeNull();
    });

    it('returns null when cost is zero', () => {
        expect(costNote('0.00', '0.00')).toBeNull();
    });

    it('returns null when cost is below price', () => {
        expect(costNote('50000', '100000')).toBeNull();
    });

    it('returns null for non-numeric input', () => {
        expect(costNote('abc', '100000')).toBeNull();
        expect(costNote('150000', 'xyz')).toBeNull();
        expect(costNote(null, '100000')).toBeNull();
    });
});
