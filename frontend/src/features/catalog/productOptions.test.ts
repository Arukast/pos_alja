import { describe, expect, it } from 'vitest';

import type { Product } from '../../api/types';
import { productCompositionLabels } from './productOptions';

const base: Product = {
    id: 'p1',
    name: 'Banner',
    selling_unit: 'pcs',
    price: '0.00',
    branch_id: 'b1',
    branch_name: null,
    is_active: true,
    category: null,
    materials: [],
    material_ids: [],
    requires_material: true,
    requires_design: true,
    uses_attributes: true,
    attribute_types: [],
    attribute_type_ids: [],
    compatible_attributes: [],
    attribute_ids: [],
};

describe('productCompositionLabels', () => {
    it('uses Semua labels for empty pivots', () => {
        expect(productCompositionLabels(base)).toEqual({
            materials: 'Semua bahan',
            types: 'Semua tipe',
            attributes: 'Semua atribut',
        });
    });

    it('joins loaded names', () => {
        expect(
            productCompositionLabels({
                ...base,
                materials: [{ id: 'm1', name: 'Vinyl', yield_quantity: '1' }],
                attribute_types: [{ id: 't1', name: 'Finishing' }],
                compatible_attributes: [
                    { id: 'a1', name: 'Glossy', type: 'finishing', type_name: 'Finishing', pricing_unit: 'per_pcs' },
                ],
            })
        ).toEqual({
            materials: 'Vinyl',
            types: 'Finishing',
            attributes: 'Glossy',
        });
    });

    it('ignores stored materials when requires_material is false', () => {
        expect(
            productCompositionLabels({
                ...base,
                requires_material: false,
                materials: [{ id: 'm1', name: 'Vinyl', yield_quantity: '1' }],
            })
        ).toEqual({
            materials: 'Tanpa bahan',
            types: 'Semua tipe',
            attributes: 'Semua atribut',
        });
    });

    it('ignores stored types and attributes when uses_attributes is false', () => {
        expect(
            productCompositionLabels({
                ...base,
                uses_attributes: false,
                attribute_types: [{ id: 't1', name: 'Finishing' }],
                compatible_attributes: [
                    { id: 'a1', name: 'Glossy', type: 'finishing', type_name: 'Finishing', pricing_unit: 'per_pcs' },
                ],
            })
        ).toEqual({
            materials: 'Semua bahan',
            types: 'Tanpa tipe',
            attributes: 'Tanpa atribut',
        });
    });
});
