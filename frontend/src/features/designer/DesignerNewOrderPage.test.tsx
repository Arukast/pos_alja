import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { renderToStaticMarkup } from 'react-dom/server';
import { MemoryRouter } from 'react-router';
import { describe, expect, it } from 'vitest';

import type { QuoteOptions } from '../../api/queries';
import type { Attribute } from '../../api/types';
import { AuthProvider } from '../../auth/AuthProvider';
import {
    invoiceItemRequestBody,
    normalizeAttributeCount,
    quoteRequestBody,
} from './attributeQuantities';
import { AttributeQuantityInput, DesignerNewOrderPage } from './DesignerNewOrderPage';

const countedAttribute: Attribute = {
    id: 'attr-1',
    name: 'Laminasi',
    type: 'finishing',
    type_name: 'Finishing',
    price: '10000.00',
    cost: '4000.00',
    is_active: true,
    branch_id: null,
    branch: null,
    material_id: 'm-laminate',
};

const uncountedAttribute: Attribute = {
    ...countedAttribute,
    id: 'attr-2',
    name: 'Warna',
    material_id: null,
};

const options: QuoteOptions = {
    categories: [],
    products: [],
    materials: [],
    attributes: [],
    attribute_types: [],
};

function renderNewOrderPage(): string {
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    queryClient.setQueryData(['quote-options'], options);

    return renderToStaticMarkup(
        <QueryClientProvider client={queryClient}>
            <AuthProvider>
                <MemoryRouter initialEntries={['/designer/new-order']}>
                    <DesignerNewOrderPage />
                </MemoryRouter>
            </AuthProvider>
        </QueryClientProvider>
    );
}

describe('DesignerNewOrderPage attribute counts', () => {
    it('renders a bounded Indonesian number input defaulting to 1 for a counted attribute', () => {
        const html = renderToStaticMarkup(
            <AttributeQuantityInput attribute={countedAttribute} count={1} onChange={() => undefined} />
        );

        expect(html).toContain('Jumlah Laminasi');
        expect(html).toMatch(/type="number"/);
        expect(html).toMatch(/min="1"/);
        expect(html).toMatch(/max="1000"/);
        expect(html).toMatch(/value="1"/);
    });

    it('renders no count input when the selected attribute has no linked material', () => {
        const html = renderToStaticMarkup(
            <AttributeQuantityInput attribute={uncountedAttribute} count={1} onChange={() => undefined} />
        );

        expect(html).toBe('');
    });

    it('coerces the number input string to an integer within 1..1000', () => {
        expect(normalizeAttributeCount('4')).toBe(4);
        expect(typeof normalizeAttributeCount('4')).toBe('number');
        expect(normalizeAttributeCount('')).toBe(1);
        expect(normalizeAttributeCount('abc')).toBe(1);
        expect(normalizeAttributeCount('0')).toBe(1);
        expect(normalizeAttributeCount('1001')).toBe(1);
    });

    it('sends the changed count as an integer in the /quotes request body', () => {
        const body = quoteRequestBody(
            {
                product_id: 'p-1',
                material_id: 'm-1',
                selected_attributes: ['attr-1'],
                attribute_quantities: { 'attr-1': normalizeAttributeCount('4') },
                quantity: 2,
                width: 1,
                length: 1,
                file_name: '',
                notes: '',
                priority: 1,
            },
            { requiresMaterial: true, needsWidth: false, needsLength: false },
            'Reguler'
        );

        expect(body.attribute_quantities).toEqual({ 'attr-1': 4 });
    });

    it('sends the changed count as an integer in the /invoices request item body', () => {
        const body = invoiceItemRequestBody({
            quote: {
                unit_price: '10000.00',
                area: 1,
                quantity: 2,
                quantity_discount_percent: '0.00',
                discount_amount: '0.00',
                subtotal: '20000.00',
            },
            product_id: 'p-1',
            material_id: 'm-1',
            product_name: 'Produk',
            material_name: 'Bahan',
            attribute_labels: ['Laminasi'],
            selected_attributes: ['attr-1'],
            attribute_quantities: { 'attr-1': normalizeAttributeCount('4') },
            file_name: '',
            notes: '',
            width: 0,
            length: 0,
            quantity: 2,
            priority: 3,
        });

        expect(body.attribute_quantities).toEqual({ 'attr-1': 4 });
        expect(body.priority).toBe(3);
    });

    it('renders a Prioritas select with the three levels and defaults to 1', () => {
        const html = renderNewOrderPage();

        expect(html).toContain('>Prioritas<');
        expect(html).toMatch(/<option value="1" selected="">1 Normal<\/option>/);
        expect(html).toMatch(/<option value="3">3 Urgent<\/option>/);
        expect(html).not.toContain('<option value="0">');
        expect(html).not.toContain('<option value="4">');
    });
});
