import { describe, expect, it } from 'vitest';

import { encodeCode128B } from './code128';

describe('encodeCode128B', () => {
    it('encodes INV-001 with the fixed checksum and module vector', () => {
        const result = encodeCode128B('INV-001');

        expect(result).not.toBeNull();
        expect(result?.value).toBe('INV-001');
        expect(result?.dataValues).toEqual([41, 46, 54, 13, 16, 16, 17]);
        expect(result?.checksum).toBe(25);
        expect(result?.modules).toHaveLength(152);
        expect(result?.modules.startsWith('0000000000')).toBe(true);
        expect(result?.modules.endsWith('0000000000')).toBe(true);
        expect(result?.modules.slice(0, 20)).toBe('0'.repeat(20));
        expect(result?.modules.slice(-20)).toBe('0'.repeat(20));
        expect(result?.modules.slice(20, 31)).toBe('11010010000');
        expect(result?.modules.slice(20 + 11 * 9, 20 + 11 * 9 + 13)).toBe('1100011101011');
        expect(result?.modules.slice(-33, -20)).toBe('1100011101011');
    });

    it('uses 11 modules per symbol and 13 for stop', () => {
        const result = encodeCode128B('INV-001');

        expect(result).not.toBeNull();
        const sequence = result?.modules.slice(20, -20) ?? '';
        const symbolCount = 1 + (result?.dataValues.length ?? 0) + 1;
        for (let i = 0; i < symbolCount; i += 1) {
            expect(sequence.slice(i * 11, (i + 1) * 11)).toHaveLength(11);
            expect(sequence.slice(i * 11, (i + 1) * 11)).toMatch(/^[01]{11}$/);
        }
        expect(sequence.slice(symbolCount * 11)).toBe('1100011101011');
        expect(sequence).toHaveLength(symbolCount * 11 + 13);
        expect(result?.modules).toMatch(/^[01]+$/);
    });

    it('encodes a full invoice number deterministically with a recomputed checksum', () => {
        const value = 'INV-BDG-20261215-0649';
        const first = encodeCode128B(value);
        const second = encodeCode128B(value);

        expect(first).not.toBeNull();
        expect(second?.modules).toBe(first?.modules);
        const recomputed =
            (104 +
                (first?.dataValues.reduce((sum, dataValue, index) => sum + dataValue * (index + 1), 0) ??
                    0)) %
            103;
        expect(first?.checksum).toBe(recomputed);
        expect(first?.modules).toHaveLength(40 + 11 * (value.length + 2) + 13);
        expect(first?.dataValues).toHaveLength(value.length);
    });

    it.each([
        ['empty', ''],
        ['non-ASCII', 'INV-€01'],
        ['control character', 'INV\n001'],
        ['DEL character', 'INV\x7f001'],
    ])('rejects %s input', (_label, value) => {
        expect(encodeCode128B(value)).toBeNull();
    });
});
