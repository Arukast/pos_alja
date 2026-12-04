import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';

import type { Attribute, Material } from '../../api/types';
import { ProductAttributeOverridesField } from './ProductAttributeOverridesField';

const attribute: Attribute = {
    id: 'a1',
    name: 'Laminating Glossy',
    type: 'finishing',
    type_name: 'Finishing',
    price: '3000.00',
    cost: '1500.00',
    is_active: true,
    branch_id: 'b1',
    branch: { id: 'b1', name: 'Cabang Satu' },
    material_id: 'm1',
    pricing_unit: 'per_m2',
    material_usage_per_unit: '0.0200',
};

const material: Material = {
    id: 'm1',
    name: 'Laminating Cair',
    type: null,
    dimensions: null,
    unit: 'liter',
    cost: '45000.00',
    price: '90000.00',
    is_active: true,
    category: null,
    current_stock: null,
    min_stock: null,
    is_low_stock: null,
    stocks: [],
};

describe('ProductAttributeOverridesField', () => {
    it('renders the unit select, default unit, usage input, and options', () => {
        const html = renderToStaticMarkup(
            <ProductAttributeOverridesField
                attributeIds={['a1']}
                overrides={[]}
                attributes={[attribute]}
                materials={[material]}
                sellingUnit="pcs"
                errors={{}}
                onChange={vi.fn()}
            />
        );

        expect(html).toContain('Satuan harga');
        expect(html).toContain('Ikuti default (per m2)');
        expect(html).toContain('per pcs');
        expect(html).toContain('per m2');
        expect(html).toContain('per lembar');
        expect(html).toContain('flat');
        expect(html).toContain('Pemakaian bahan per satuan (liter)');
        expect(html).toContain('value="0.0200"');
    });

    it('warns when a per_m2 attribute is used on a non-m2 product without an override', () => {
        const warning = renderToStaticMarkup(
            <ProductAttributeOverridesField
                attributeIds={['a1']}
                overrides={[]}
                attributes={[attribute]}
                materials={[material]}
                sellingUnit="pcs"
                errors={{}}
                onChange={vi.fn()}
            />
        );
        expect(warning).toContain('Atribut per m2');

        const overridden = renderToStaticMarkup(
            <ProductAttributeOverridesField
                attributeIds={['a1']}
                overrides={[
                    {
                        attribute_id: 'a1',
                        pricing_unit: 'per_pcs',
                        material_usage_per_unit: '0.0005',
                    },
                ]}
                attributes={[attribute]}
                materials={[material]}
                sellingUnit="pcs"
                errors={{}}
                onChange={vi.fn()}
            />
        );
        expect(overridden).not.toContain('Atribut per m2 memerlukan');
    });

    it('shows the warning inside the offending attribute card and announces it politely', () => {
        const secondAttribute: Attribute = {
            ...attribute,
            id: 'a2',
            name: 'Spot UV',
            pricing_unit: 'per_pcs',
            material_id: null,
        };
        const html = renderToStaticMarkup(
            <ProductAttributeOverridesField
                attributeIds={['a1', 'a2']}
                overrides={[]}
                attributes={[attribute, secondAttribute]}
                materials={[material]}
                sellingUnit="pcs"
                errors={{}}
                onChange={vi.fn()}
            />
        );
        const warningIndex = html.indexOf('Atribut per m2 memerlukan');

        expect(warningIndex).toBeGreaterThan(-1);
        expect(html).toContain('role="status"');
        expect(html).toContain('aria-live="polite"');
        expect(warningIndex).toBeLessThan(html.indexOf('Spot UV'));
    });

    it('hides the warning for a disabled (read-only) form', () => {
        const html = renderToStaticMarkup(
            <ProductAttributeOverridesField
                attributeIds={['a1']}
                overrides={[]}
                attributes={[attribute]}
                materials={[material]}
                sellingUnit="pcs"
                errors={{}}
                disabled
                onChange={vi.fn()}
            />
        );

        expect(html).not.toContain('Atribut per m2 memerlukan');
    });
});
