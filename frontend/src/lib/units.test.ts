import { describe, expect, it } from 'vitest';

import {
    ledgerQuantity,
    productSellingUnitOptions,
    purchaseUnitLabel,
    purchaseUnitOptions,
    quantityWithUnit,
    sumQuantities,
    unitLabel,
    unitOptions,
    wasteByUnitLabel,
} from './units';

describe('unitOptions', () => {
    it('lists the seven stored units in a fixed order', () => {
        expect(unitOptions.map((option) => option.value)).toEqual([
            'm2',
            'pcs',
            'lembar',
            'roll',
            'kg',
            'liter',
            'batang',
        ]);
    });
});

describe('purchaseUnitOptions', () => {
    it('lists ten purchase units including rim, box, and pack', () => {
        expect(purchaseUnitOptions.map((option) => option.value)).toEqual([
            'm2',
            'pcs',
            'lembar',
            'roll',
            'kg',
            'liter',
            'batang',
            'rim',
            'box',
            'pack',
        ]);
        expect(purchaseUnitOptions.find((option) => option.value === 'm2')).toEqual({
            value: 'm2',
            label: 'm²',
        });
        expect(purchaseUnitOptions.find((option) => option.value === 'rim')).toEqual({
            value: 'rim',
            label: 'rim',
        });
        expect(purchaseUnitOptions.find((option) => option.value === 'box')).toEqual({
            value: 'box',
            label: 'box',
        });
        expect(purchaseUnitOptions.find((option) => option.value === 'pack')).toEqual({
            value: 'pack',
            label: 'pack',
        });
    });

    it('does not widen the storage unit options', () => {
        expect(unitOptions).toHaveLength(7);
        expect(unitOptions.map((option) => option.value)).not.toContain('rim');
    });
});

describe('purchaseUnitLabel', () => {
    it('labels purchase units with m² for square metres', () => {
        expect(purchaseUnitLabel('m2')).toBe('m²');
        expect(purchaseUnitLabel('roll')).toBe('roll');
        expect(purchaseUnitLabel('rim')).toBe('rim');
        expect(purchaseUnitLabel('box')).toBe('box');
        expect(purchaseUnitLabel('pack')).toBe('pack');
    });

    it('falls back to pcs for a missing or unknown purchase unit', () => {
        expect(purchaseUnitLabel(null)).toBe('pcs');
        expect(purchaseUnitLabel(undefined)).toBe('pcs');
        expect(purchaseUnitLabel('sak')).toBe('pcs');
    });
});

describe('productSellingUnitOptions', () => {
    it('includes meter_lari with the meter lari label and keeps material unit options unchanged', () => {
        expect(productSellingUnitOptions.map((option) => option.value)).toEqual([
            'm2',
            'meter_lari',
            'pcs',
            'lembar',
            'roll',
            'kg',
            'liter',
            'batang',
        ]);
        expect(productSellingUnitOptions.find((option) => option.value === 'meter_lari')).toEqual({
            value: 'meter_lari',
            label: 'meter lari',
        });
        expect(unitOptions.map((option) => option.value)).not.toContain('meter_lari');
        expect(unitOptions).toHaveLength(7);
        expect(unitLabel('meter_lari')).toBe('meter lari');
    });
});

describe('unitLabel', () => {
    it('supports the product selling-unit field with pcs default and m² label', () => {
        expect(unitOptions.find((option) => option.value === 'pcs')).toEqual({
            value: 'pcs',
            label: 'pcs',
        });
        expect(unitLabel('m2')).toBe('m²');
    });

    it('renders square metres with a superscript', () => {
        expect(unitLabel('m2')).toBe('m²');
    });

    it('renders every other stored unit unchanged', () => {
        expect(unitLabel('pcs')).toBe('pcs');
        expect(unitLabel('lembar')).toBe('lembar');
        expect(unitLabel('roll')).toBe('roll');
        expect(unitLabel('kg')).toBe('kg');
        expect(unitLabel('liter')).toBe('liter');
        expect(unitLabel('batang')).toBe('batang');
    });

    it('falls back to pcs for a missing or unknown unit', () => {
        expect(unitLabel(null)).toBe('pcs');
        expect(unitLabel(undefined)).toBe('pcs');
        expect(unitLabel('sheet')).toBe('pcs');
    });
});

describe('quantityWithUnit', () => {
    it('appends the display label to a formatted quantity', () => {
        expect(quantityWithUnit('2', 'lembar')).toBe('2 lembar');
        expect(quantityWithUnit('1.5', 'm2')).toBe('1,5 m²');
    });

    it('keeps the dash for missing or invalid quantities', () => {
        expect(quantityWithUnit(null, 'm2')).toBe('-');
        expect(quantityWithUnit(undefined, 'pcs')).toBe('-');
        expect(quantityWithUnit('', 'kg')).toBe('-');
        expect(quantityWithUnit('not-a-number', 'roll')).toBe('-');
    });
});

describe('sumQuantities', () => {
    it('sums decimal strings in integer hundredths without float error', () => {
        expect(sumQuantities(['0.1', '0.2'])).toBe('0.30');
        expect(quantityWithUnit(sumQuantities(['0.1', '0.2']), 'm2')).toBe('0,3 m²');
        expect(sumQuantities(['2.50', '1.5'])).toBe('4.00');
    });

    it('treats null, blank, and non-finite values as zero', () => {
        expect(sumQuantities([])).toBe('0.00');
        expect(sumQuantities([null, undefined, '', '  ', 'abc', Number.NaN, Number.POSITIVE_INFINITY])).toBe('0.00');
        expect(sumQuantities(['1.00', null, 'junk'])).toBe('1.00');
    });

    it('keeps large quantities exact and rounds beyond two decimals to hundredths', () => {
        expect(sumQuantities(['999999.99', '0.01'])).toBe('1000000.00');
        expect(sumQuantities(['1.234'])).toBe('1.23');
        expect(sumQuantities(['1.236'])).toBe('1.24');
    });

    it('accepts number inputs through the same decimal path', () => {
        expect(sumQuantities([0.1, 0.2])).toBe('0.30');
    });
});

describe('ledgerQuantity', () => {
    it('renders a zero movement as a dash', () => {
        expect(ledgerQuantity('0.00', 'lembar')).toBe('-');
        expect(ledgerQuantity(0, 'm2')).toBe('-');
    });

    it('renders nonzero movements like quantityWithUnit', () => {
        expect(ledgerQuantity('2.50', 'm2')).toBe('2,5 m²');
        expect(ledgerQuantity(null, 'kg')).toBe('-');
    });
});

describe('wasteByUnitLabel', () => {
    it('joins one entry per unit in order', () => {
        expect(
            wasteByUnitLabel([
                { unit: 'lembar', quantity: 2 },
                { unit: 'm2', quantity: 1.5 },
            ]),
        ).toBe('2 lembar · 1,5 m²');
    });

    it('renders a dash when there is no waste', () => {
        expect(wasteByUnitLabel([])).toBe('-');
    });
});
