import { describe, expect, it } from 'vitest';

import { emptyItem, invoiceItemRequestBody, type CartLine } from './attributeQuantities';

const line: CartLine = {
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
    variant_id: null,
    sides: 1,
    page_count: 1,
    product_name: 'Produk',
    material_name: '',
    attribute_labels: [],
    selected_attributes: [],
    attribute_quantities: {},
    file_name: '',
    notes: '',
    width: 0,
    length: 0,
    quantity: 1,
    design_mode: 'file_ready',
    design_fee: 0,
    deadline: '',
};

describe('per-item deadline state and payload', () => {
    it('defaults the draft item deadline to an empty string', () => {
        expect(emptyItem.deadline).toBe('');
    });

    it('sends a trimmed per-item deadline in the invoice item payload', () => {
        const body = invoiceItemRequestBody({ ...line, deadline: ' 2026-12-20 ' });

        expect(body.deadline).toBe('2026-12-20');
    });

    it('sends null when the per-item deadline is blank', () => {
        expect(invoiceItemRequestBody({ ...line, deadline: '' }).deadline).toBeNull();
        expect(invoiceItemRequestBody({ ...line, deadline: '   ' }).deadline).toBeNull();
    });
});
