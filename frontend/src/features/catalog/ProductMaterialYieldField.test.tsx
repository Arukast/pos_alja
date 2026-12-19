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

    it('test_server_error_renders_on_the_submitted_row', () => {
        const secondMaterial: Material = {
            ...material,
            id: 'm2',
            name: 'HVS 80g A4',
        };
        const html = renderToStaticMarkup(
            <ProductMaterialYieldField
                materialIds={['m1', 'm2']}
                yields={[{ material_id: 'm2', yield_quantity: '3' }]}
                materials={[material, secondMaterial]}
                errors={{ 'material_yields.0.yield_quantity': 'Hasil bahan wajib lebih dari 0.' }}
                onChange={vi.fn()}
            />
        );
        const errorText = 'Hasil bahan wajib lebih dari 0.';
        const errorIndex = html.indexOf(errorText);

        expect(errorIndex).toBeGreaterThan(-1);
        expect(errorIndex).toBeGreaterThan(html.indexOf('HVS 80g A4'));
        expect(
            html.slice(html.indexOf('Art Paper 150g A4'), html.indexOf('HVS 80g A4'))
        ).not.toContain(errorText);
    });

    it('test_no_error_when_row_absent', () => {
        const html = renderToStaticMarkup(
            <ProductMaterialYieldField
                materialIds={['m1']}
                yields={[]}
                materials={[material]}
                errors={{ 'material_yields.0.yield_quantity': 'Hasil bahan wajib lebih dari 0.' }}
                onChange={vi.fn()}
            />
        );

        expect(html).not.toContain('Hasil bahan wajib lebih dari 0.');
    });
});
