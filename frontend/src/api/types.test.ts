import { describe, expect, it } from 'vitest';

import type { Quote } from './queries';
import type { DesignQueueItem, MaterialStock, Order, Product } from './types';
import { CUSTOMER_INSTITUTIONS } from './types';

describe('CUSTOMER_INSTITUTIONS', () => {
    it('test_customer_institution_constants_match_backend', () => {
        expect(CUSTOMER_INSTITUTIONS).toEqual([
            'Masyarakat/Retail',
            'Sekolah',
            'Universitas',
            'Pemerintahan',
            'Bisnis/Perusahaan',
            'Organisasi/Yayasan',
        ]);
        expect(CUSTOMER_INSTITUTIONS).toContain('Bisnis/Perusahaan');
        expect(CUSTOMER_INSTITUTIONS).toContain('Organisasi/Yayasan');
        expect(CUSTOMER_INSTITUTIONS[0]).toBe('Masyarakat/Retail');
    });
});

describe('quantity discount contract', () => {
    it('types the published quote fields', () => {
        const quote = {
            unit_price: '25000.00',
            charge_multiplier: 10,
            area: 6,
            quantity: 10,
            subtotal: '2250000.00',
            quantity_discount_percent: '5.00',
            discount_amount: '125000.00',
        } satisfies Quote;

        expect(quote.quantity_discount_percent).toBe('5.00');
        expect(quote.discount_amount).toBe('125000.00');
    });

    it('types the published order fields', () => {
        const order = {
            id: 'order-1',
            product_id: 'p-banner',
            material_id: 'm-flexy',
            material: 'Flexy',
            customer_type: 'Reguler',
            quantity_discount_percent: '5.00',
            discount_amount: '125000.00',
            file_name: null,
            notes: null,
            area: '6.00',
            width: '2',
            length: '3',
            quantity: '10',
            selected_attributes: [],
            attribute_quantities: {},
            ordered_at: '2026-11-27',
            designer_id: null,
            status: 0,
            pickup_status: 0,
            requires_design: false,
            design_mode: 'design_service',
            design_status: 2,
            design_approved_at: null,
            priority: 1,
            is_manual_price: false,
        } satisfies Order;

        expect(order.quantity_discount_percent).toBe('5.00');
        expect(order.discount_amount).toBe('125000.00');
    });

    it('types the design queue row fields', () => {
        const item = {
            id: 'order-1',
            invoice_number: 'INV-001',
            customer_name: 'Budi',
            product_name: 'Banner Vinyl',
            file_name: null,
            notes: null,
            area: '6.00',
            quantity: '10',
            ordered_at: '2026-11-27',
            deadline: '2026-12-01',
            priority: 1,
            status: 0,
            invoice_status: 0,
            design_status: 0,
            designer_id: null,
        } satisfies DesignQueueItem;

        expect(item.design_status).toBe(0);
    });
});

describe('branch-scoped catalog contract', () => {
    const product = {
        id: 'prod-1',
        name: 'Banner Vinyl',
        selling_unit: 'm2',
        price: '25000.00',
        is_active: true,
        branch_id: 'br-1',
        branch_name: 'Cabang Pusat',
        category: null,
        materials: [],
        material_ids: [],
        requires_material: false,
        requires_design: false,
        uses_attributes: false,
        attribute_types: [],
        attribute_type_ids: [],
        compatible_attributes: [],
        attribute_ids: [],
    } satisfies Product;

    const stock = {
        branch_id: 'br-1',
        branch_name: 'Cabang Pusat',
        current_stock: '10.00',
        min_stock: '2.00',
        price: '12000.00',
        cost: '7000.00',
        is_active: true,
        is_low_stock: false,
    } satisfies MaterialStock;

    it('types product branch fields as required with a nullable name', () => {
        const globalProduct: Product = { ...product, branch_name: null };

        expect(product.branch_id).toBe('br-1');
        expect(product.branch_name).toBe('Cabang Pusat');
        expect(globalProduct.branch_name).toBeNull();
    });

    it('types material stock prices as nullable decimal strings', () => {
        const unpricedStock: MaterialStock = { ...stock, price: null, cost: null };

        expect(stock.price).toBe('12000.00');
        expect(stock.cost).toBe('7000.00');
        expect(unpricedStock.price).toBeNull();
        expect(unpricedStock.cost).toBeNull();
    });
});
