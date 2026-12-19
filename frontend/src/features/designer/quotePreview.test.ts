import { describe, expect, it } from 'vitest';

import { invoiceItemPreviewRequest } from './quotePreview';

describe('invoiceItemPreviewRequest', () => {
    it('builds a numeric quote request and omits an empty dimension', () => {
        const request = invoiceItemPreviewRequest(
            {
                product_id: 'p-1',
                material_id: 'm-1',
                selected_attributes: ['a-1'],
                quantity: '2',
                width: '1.5',
                length: '',
            },
            { 'a-1': 2 },
            'Reseller'
        );

        expect(request).toEqual({
            product_id: 'p-1',
            material_id: 'm-1',
            selected_attributes: ['a-1'],
            attribute_quantities: { 'a-1': 2 },
            quantity: 2,
            width: 1.5,
            length: undefined,
            customer_type: 'Reseller',
        });
        expect(request.quantity).toBe(2);
        expect(request.width).toBe(1.5);
        expect(request.length).toBeUndefined();
        expect(request.customer_type).toBe('Reseller');
    });

    it('drops stale attribute counts no longer in the selection', () => {
        const request = invoiceItemPreviewRequest(
            {
                product_id: 'p-1',
                material_id: 'm-1',
                selected_attributes: ['attr-b-uuid'],
                quantity: '1',
                width: '1',
                length: '1',
            },
            { 'attr-a-uuid': 3, 'ATTR-B-UUID': 2 },
            'Reguler'
        );

        expect(request.attribute_quantities).toEqual({ 'ATTR-B-UUID': 2 });
    });

    it('keeps the design fee out of the quote request', () => {
        const request = invoiceItemPreviewRequest(
            {
                product_id: 'p-1',
                material_id: null,
                selected_attributes: [],
                quantity: '1',
                width: '1',
                length: '1',
                design_mode: 'design_service',
                design_fee: '25000',
            },
            {},
            'Reguler'
        );

        expect('design_fee' in request).toBe(false);
        expect(JSON.stringify(request)).not.toContain('design_fee');
        expect(JSON.stringify(request)).not.toContain('design_mode');
    });

    it('forwards variant, sides, and page_count when present', () => {
        const request = invoiceItemPreviewRequest(
            {
                product_id: 'p-1',
                material_id: null,
                selected_attributes: [],
                quantity: '2',
                width: '1',
                length: '1',
                variant_id: 'v-1',
                sides: 2,
                page_count: 12,
            },
            {},
            'Reguler'
        );

        expect(request).toEqual({
            product_id: 'p-1',
            material_id: null,
            selected_attributes: [],
            attribute_quantities: {},
            quantity: 2,
            width: 1,
            length: 1,
            customer_type: 'Reguler',
            variant_id: 'v-1',
            sides: 2,
            page_count: 12,
        });
    });

    it('omits absent or null v2 fields from the request', () => {
        const request = invoiceItemPreviewRequest(
            {
                product_id: 'p-1',
                material_id: null,
                selected_attributes: [],
                quantity: '1',
                width: '1',
                length: '1',
                variant_id: null,
            },
            {},
            'Reguler'
        );

        expect('variant_id' in request).toBe(false);
        expect('sides' in request).toBe(false);
        expect('page_count' in request).toBe(false);
    });
});
