import { describe, expect, it } from 'vitest';

import {
    draftValidationError,
    emptyItem,
    invoiceItemRequestBody,
    quoteRequestBody,
} from './attributeQuantities';

describe('pricing v2 draft defaults', () => {
    it('defaults variant_id to null, sides to 1, and page_count to 1', () => {
        expect(emptyItem.variant_id).toBeNull();
        expect(emptyItem.sides).toBe(1);
        expect(emptyItem.page_count).toBe(1);
    });
});

describe('pricing v2 quoteRequestBody', () => {
    const legacyFlags = { requiresMaterial: false, needsWidth: false, needsLength: false };

    it('includes null/default v2 fields for legacy flags', () => {
        const body = quoteRequestBody(
            { ...emptyItem, product_id: 'p-1', quantity: 2 },
            legacyFlags,
            'Reguler'
        );

        expect(body.variant_id).toBeNull();
        expect(body.sides).toBe(1);
        expect(body.page_count).toBe(1);
    });

    it('forwards variant, sides, and page_count when product capabilities support them', () => {
        const body = quoteRequestBody(
            {
                ...emptyItem,
                product_id: 'p-1',
                variant_id: 'v-1',
                sides: 2,
                page_count: 12,
            },
            {
                ...legacyFlags,
                requiresVariant: true,
                supportsDoubleSided: true,
                supportsPages: true,
            },
            'Reguler'
        );

        expect(body.variant_id).toBe('v-1');
        expect(body.sides).toBe(2);
        expect(body.page_count).toBe(12);
    });

    it('forces sides and page_count to defaults when the product does not support them', () => {
        const body = quoteRequestBody(
            {
                ...emptyItem,
                product_id: 'p-1',
                variant_id: 'v-1',
                sides: 2,
                page_count: 12,
            },
            legacyFlags,
            'Reguler'
        );

        expect(body.sides).toBe(1);
        expect(body.page_count).toBe(1);
    });

    it('omits width for meter_lari while keeping length', () => {
        const body = quoteRequestBody(
            {
                ...emptyItem,
                product_id: 'p-meter',
                width: 3,
                length: 2.5,
            },
            {
                requiresMaterial: false,
                needsWidth: false,
                needsLength: true,
                sellingUnit: 'meter_lari',
            },
            'Reguler'
        );

        expect('width' in body).toBe(false);
        expect(body.length).toBe(2.5);
    });
});

describe('pricing v2 invoiceItemRequestBody', () => {
    it('includes variant_id, sides, and page_count', () => {
        const body = invoiceItemRequestBody({
            quote: {
                unit_price: '10000.00',
                charge_multiplier: 1,
                area: 1,
                quantity: 1,
                quantity_discount_percent: '0.00',
                discount_amount: '0.00',
                subtotal: '10000.00',
            },
            product_id: 'p-1',
            material_id: '',
            variant_id: 'v-1',
            sides: 2,
            page_count: 12,
            product_name: 'Produk',
            material_name: '',
            attribute_labels: [],
            selected_attributes: [],
            attribute_quantities: {},
            file_name: '',
            notes: '',
            width: 0,
            length: 2,
            quantity: 1,
            design_mode: 'file_ready',
            design_fee: 0,
            deadline: '',
        });

        expect(body.variant_id).toBe('v-1');
        expect(body.sides).toBe(2);
        expect(body.page_count).toBe(12);
    });
});

describe('pricing v2 draftValidationError', () => {
    const base = { ...emptyItem, product_id: 'p-1', quantity: 1 };

    it('requires a variant when the product has active variants', () => {
        const flags = {
            requiresMaterial: false,
            needsWidth: false,
            needsLength: false,
            requiresVariant: true,
        };

        expect(draftValidationError(base, flags)).toBe('Pilih varian terlebih dahulu.');
        expect(draftValidationError({ ...base, variant_id: 'v-1' }, flags)).toBeNull();
    });

    it('validates page_count as an integer of at least one when pages are supported', () => {
        const flags = {
            requiresMaterial: false,
            needsWidth: false,
            needsLength: false,
            supportsPages: true,
        };

        expect(draftValidationError({ ...base, page_count: 0 }, flags)).toBe(
            'Jumlah halaman harus lebih besar dari nol.'
        );
        expect(draftValidationError({ ...base, page_count: 1.5 }, flags)).toBe(
            'Jumlah halaman harus lebih besar dari nol.'
        );
        expect(draftValidationError({ ...base, page_count: 3 }, flags)).toBeNull();
    });

    it('validates only length for meter_lari and ignores width', () => {
        const flags = {
            requiresMaterial: false,
            needsWidth: true,
            needsLength: true,
            sellingUnit: 'meter_lari',
        };

        expect(draftValidationError({ ...base, width: 0, length: 2 }, flags)).toBeNull();
        expect(draftValidationError({ ...base, width: 2, length: 0 }, flags)).toBe(
            'Panjang harus lebih dari 0 dan paling besar 999 meter.'
        );
    });

    it('keeps legacy validation messages unchanged', () => {
        expect(
            draftValidationError({ ...base, product_id: '' }, {
                requiresMaterial: false,
                needsWidth: false,
                needsLength: false,
            })
        ).toBe('Pilih produk dan bahan terlebih dahulu.');
        expect(
            draftValidationError({ ...base, quantity: 0 }, {
                requiresMaterial: false,
                needsWidth: false,
                needsLength: false,
            })
        ).toBe('Jumlah pesanan harus lebih besar dari nol.');
        expect(
            draftValidationError({ ...base, width: 0, length: 1 }, {
                requiresMaterial: false,
                needsWidth: true,
                needsLength: true,
            })
        ).toBe('Lebar harus lebih dari 0 dan paling besar 999 meter.');
    });
});
