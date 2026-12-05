import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';

import type { Material } from '../../api/types';
import { ProductMaterialYieldField } from './ProductMaterialYieldField';

const material: Material = {
    id: 'm1',
    name: 'Art Paper 150g A4',
    type: null,
    dimensions: null,
    unit: 'lembar',
    cost: '600.00',
    price: '1800.00',
    is_active: true,
    category: null,
    current_stock: null,
    min_stock: null,
    is_low_stock: null,
    stocks: [],
};

describe('ProductMaterialYieldField', () => {
    it('renders one row per selected material with its stored yield and unit', () => {
        const html = renderToStaticMarkup(
            <ProductMaterialYieldField
                materialIds={['m1']}
                yields={[{ material_id: 'm1', yield_quantity: '2' }]}
                materials={[material]}
                errors={{}}
                onChange={vi.fn()}
            />
        );

        expect(html).toContain('Hasil per bahan (lembar)');
        expect(html).toContain('Jumlah produk dari 1 satuan bahan');
        expect(html).toContain('value="2"');
        expect(html).toContain('min="0.0001"');
    });

    it('defaults the yield to one', () => {
        const html = renderToStaticMarkup(
            <ProductMaterialYieldField
                materialIds={['m1']}
                yields={[]}
                materials={[material]}
                errors={{}}
                onChange={vi.fn()}
            />
        );

        expect(html).toContain('value="1"');
    });
});
