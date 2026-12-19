import { describe, expect, it } from 'vitest';

import type { Invoice, Order, Payment } from '../api/types';
import {
    attributeLabelsWithCounts,
    attributeLine,
    attributePriceRows,
    basePriceRow,
    BASE_PRICE_LABEL,
    billingLine,
    compactDimensionLabel,
    designFeeRow,
    downPaymentLabel,
    materialLine,
    modalDimensionLabel,
    orderBreakdownRows,
    pelunasanAmount,
    receiptItemRows,
    receiptItemSpec,
    receiptTotals,
    sameFormattedTime,
    setupFeeRow,
    showInputter,
    specLine,
    specV2Line,
    unitLabel,
} from './receipt';

function payment(overrides: Partial<Payment> = {}): Payment {
    return {
        id: 'pay-1',
        amount: '100000.00',
        cash_received: null,
        change_amount: null,
        payment_method: 'QRIS',
        type: 'down_payment',
        cashier_name: 'Siti',
        created_at: '2026-11-30T10:00:00',
        ...overrides,
    };
}

function orderFixture(overrides: Partial<Order> = {}): Order {
    return {
        id: 'order-1',
        product_id: null,
        product: null,
        material_id: null,
        material: null,
        customer_type: 'Reguler',
        quantity_discount_percent: '0.00',
        discount_amount: '0.00',
        file_name: null,
        notes: null,
        area: '0.00',
        width: null,
        length: null,
        quantity: '1',
        selected_attributes: [],
        attribute_names: [],
        attribute_quantities: {},
        pricing_breakdown: null,
        unit_price: '10000.00',
        subtotal: '10000.00',
        ordered_at: '2026-11-30 10:00:00',
        designer_id: null,
        designer: null,
        status: 0,
        pickup_status: 0,
        requires_design: false,
        design_status: 0,
        design_mode: 'design_service',
        design_approved_at: null,
        priority: 0,
        is_manual_price: false,
        ...overrides,
    };
}

function invoiceWithCreator(id: string, payments: Payment[]): Invoice {
    return {
        ...invoice(payments),
        designer: { id, name: 'Dewi' },
    };
}

function invoice(payments?: Payment[]): Invoice {
    return {
        id: 'inv-1',
        invoice_number: 'INV-001',
        branch: null,
        customer: null,
        designer: null,
        created_date: '2026-11-30',
        deadline: null,
        status: 1,
        pickup_status: 0,
        pickup_date: null,
        follow_up: false,
        follow_up_note: null,
        cancelled_at: null,
        cancel_reason: null,
        source: 0,
        priority: 1,
        priority_fee_type: null,
        priority_fee_value: '0.00',
        priority_fee: '0.00',
        discount: '0.00',
        dp_amount: '100000.00',
        accounts_receivable: '0.00',
        grand_total: '100000.00',
        orders: [],
        payments,
    };
}

describe('downPaymentLabel', () => {
    it('names the method when every down-payment row shares one', () => {
        expect(downPaymentLabel(invoice([payment()]))).toBe('DP (QRIS)');
        expect(downPaymentLabel(invoice([
            payment({ id: 'pay-1', payment_method: 'Cash' }),
            payment({ id: 'pay-2', payment_method: 'Cash' }),
        ]))).toBe('DP (Tunai)');
        expect(downPaymentLabel(invoice([payment({ payment_method: 'Transfer' })]))).toBe('DP (Transfer)');
    });

    it('ignores non-down-payment rows when reading the method', () => {
        expect(downPaymentLabel(invoice([
            payment({ id: 'pay-1', type: 'settlement', payment_method: 'Transfer' }),
            payment({ id: 'pay-2', payment_method: 'QRIS' }),
        ]))).toBe('DP (QRIS)');
    });

    it('returns plain DP for mixed down-payment methods', () => {
        expect(downPaymentLabel(invoice([
            payment({ id: 'pay-1', payment_method: 'QRIS' }),
            payment({ id: 'pay-2', payment_method: 'Cash' }),
        ]))).toBe('DP');
    });

    it('returns plain DP with no down-payment rows or no payments', () => {
        expect(downPaymentLabel(invoice([payment({ type: 'settlement' })]))).toBe('DP');
        expect(downPaymentLabel(invoice([]))).toBe('DP');
        expect(downPaymentLabel(invoice())).toBe('DP');
    });
});

describe('receiptTotals', () => {
    it('keeps the existing money shape', () => {
        const totals = receiptTotals({
            ...invoice(),
            discount: '10000.00',
            dp_amount: '20000.00',
            accounts_receivable: '70000.00',
        });

        expect(totals).toEqual({
            hargaJual: 'Rp 110.000',
            diskon: 'Rp 10.000',
            total: 'Rp 100.000',
            dp: 'Rp 20.000',
            sisa: 'Rp 70.000',
            priorityFee: null,
            priorityLabel: null,
        });
    });

    it('labels a percent priority fee with its rate and subtracts it from Harga Jual', () => {
        const totals = receiptTotals({
            ...invoice(),
            priority: 2,
            priority_fee_type: 'percent',
            priority_fee_value: '10.00',
            priority_fee: '10000.00',
            discount: '0.00',
            grand_total: '110000.00',
        });

        expect(totals.hargaJual).toBe('Rp 100.000');
        expect(totals.priorityFee).toBe('Rp 10.000');
        expect(totals.priorityLabel).toBe('Biaya prioritas (Tinggi 10%)');
        expect(totals.total).toBe('Rp 110.000');
    });

    it('trims trailing zeros from the percent rate', () => {
        const totals = receiptTotals({
            ...invoice(),
            priority: 2,
            priority_fee_type: 'percent',
            priority_fee_value: '12.50',
            priority_fee: '12500.00',
        });

        expect(totals.priorityLabel).toBe('Biaya prioritas (Tinggi 12.5%)');
    });

    it('labels a flat priority fee by level only', () => {
        const totals = receiptTotals({
            ...invoice(),
            priority: 3,
            priority_fee_type: 'flat',
            priority_fee_value: '25000.00',
            priority_fee: '25000.00',
            grand_total: '125000.00',
        });

        expect(totals.hargaJual).toBe('Rp 100.000');
        expect(totals.priorityFee).toBe('Rp 25.000');
        expect(totals.priorityLabel).toBe('Biaya prioritas (Urgent)');
    });

    it('returns null priority fields for a zero fee', () => {
        const totals = receiptTotals({
            ...invoice(),
            priority: 1,
            priority_fee_type: null,
            priority_fee_value: '0.00',
            priority_fee: '0.00',
            discount: '10000.00',
            grand_total: '90000.00',
        });

        expect(totals.hargaJual).toBe('Rp 100.000');
        expect(totals.priorityFee).toBeNull();
        expect(totals.priorityLabel).toBeNull();
    });
});

describe('dimension labels', () => {
    it('builds the compact nota label from positive dimensions or area', () => {
        expect(compactDimensionLabel(orderFixture({ width: '3', length: '2', area: '6.00' }))).toBe('3 x 2 m');
        expect(compactDimensionLabel(orderFixture({ width: null, length: null, area: '1.5' }))).toBe('1,5 m2');
        expect(compactDimensionLabel(orderFixture({ width: '0', length: '0', area: '0.00' }))).toBe('');
    });

    it('builds labelled modal dimensions', () => {
        expect(modalDimensionLabel(orderFixture({ width: '3', length: '2' }))).toBe('Lebar 3 m x Panjang 2 m');
        expect(modalDimensionLabel(orderFixture({ width: null, length: null, area: '1.5' }))).toBe('Luas 1,5 m2');
        expect(modalDimensionLabel(orderFixture({ width: null, length: null, area: '0.00' }))).toBe('');
    });

    it('accepts numeric dimensions returned by sqlite', () => {
        expect(compactDimensionLabel(orderFixture({
            width: 2.5 as unknown as string,
            length: 2 as unknown as string,
        }))).toBe('2,5 x 2 m');
        expect(modalDimensionLabel(orderFixture({
            width: 2.5 as unknown as string,
            length: 2 as unknown as string,
        }))).toBe('Lebar 2,5 m x Panjang 2 m');
        expect(compactDimensionLabel(orderFixture({
            width: null,
            length: null,
            area: 1.5 as unknown as string,
        }))).toBe('1,5 m2');
    });
});

describe('specLine', () => {
    it('joins material, optional dimension, and attribute names with pipes', () => {
        expect(specLine(orderFixture({
            material: 'Vinyl 440g', width: '3', length: '2',
            attribute_names: ['Laminating Glossy'], file_name: 'desain.pdf',
        }))).toBe('Vinyl 440g | 3 x 2 m | Laminating Glossy');
    });

    it('omits the dimension when requested and ignores empty parts', () => {
        expect(specLine(orderFixture({ material: 'Vinyl 440g', attribute_names: ['Laminating Glossy'] }), false))
            .toBe('Vinyl 440g | Laminating Glossy');
        expect(specLine(orderFixture({ material: null, width: null, length: null, area: '0.00' }))).toBe('');
    });

    it('omits the material when the product already names the item', () => {
        expect(specLine(orderFixture({
            material: 'Vinyl 440g', width: '3', length: '2',
            attribute_names: ['Laminating Glossy'],
        }), true, false)).toBe('3 x 2 m | Laminating Glossy');
    });

    it('prints attribute counts above one as their own pipe segments', () => {
        expect(specLine(orderFixture({
            material: 'Vinyl 440g', width: '3', length: '2',
            attribute_names: ['Laminating Glossy', 'Mata Ayam'],
            selected_attributes: ['a1', 'a2'],
            attribute_quantities: { a1: 1, a2: 4 },
        }))).toBe('Vinyl 440g | 3 x 2 m | Laminating Glossy | Mata Ayam x 4');
    });

    it('drops out-of-sync attribute ids and keeps plain names', () => {
        expect(specLine(orderFixture({
            material: null, width: null, length: null, area: '0.00',
            attribute_names: ['Mata Ayam'],
            selected_attributes: ['a1', 'a2'],
            attribute_quantities: { a1: 4 },
        }))).toBe('Mata Ayam');
    });
});

describe('attributeLabelsWithCounts', () => {
    it('adds the count only for finite values above one', () => {
        expect(attributeLabelsWithCounts(
            ['Laminating Glossy', 'Mata Ayam', 'Potong A3'],
            ['a1', 'a2', 'a3'],
            { a1: 1, a2: 4, a3: Number.NaN }
        )).toEqual(['Laminating Glossy', 'Mata Ayam x 4', 'Potong A3']);
    });

    it('returns plain names when ids do not line up', () => {
        expect(attributeLabelsWithCounts(['Mata Ayam'], ['a1', 'a2'], { a2: 4 })).toEqual(['Mata Ayam']);
    });
});

describe('nota item lines', () => {
    it('puts material and dimensions on one line and omits material when requested', () => {
        const order = orderFixture({ material: 'Vinyl 440g', width: '3', length: '2' });

        expect(materialLine(order)).toBe('Vinyl 440g | 3 x 2 m');
        expect(materialLine(order, false)).toBe('3 x 2 m');
    });

    it('puts attribute names with counts on one pipe-separated line', () => {
        expect(attributeLine(orderFixture({
            attribute_names: ['Laminating Glossy', 'Mata Ayam'],
            selected_attributes: ['a1', 'a2'],
            attribute_quantities: { a1: 1, a2: 4 },
        }))).toBe('Laminating Glossy | Mata Ayam x 4');
    });
});

describe('priced rows', () => {
    it('uses the exact base label and the backend amount without recomputing', () => {
        const order = orderFixture({
            pricing_breakdown: {
                base_amount: '200000.00',
                attributes: [{ id: 'attr-laminating', name: 'Laminating Glossy', quantity: 2, amount: '930000.00' }],
                line_total: '1130000.00',
            },
        });

        expect(basePriceRow(order)).toEqual({ label: BASE_PRICE_LABEL, amount: 'Rp 200.000' });
        expect(basePriceRow({
            ...order,
            pricing_breakdown: { ...order.pricing_breakdown!, base_amount: '999.99' },
        })).toEqual({ label: BASE_PRICE_LABEL, amount: 'Rp 999,99' });
    });

    it('keeps count formatting and backend amounts for attribute rows', () => {
        const order = orderFixture({
            pricing_breakdown: {
                base_amount: '200000.00',
                attributes: [{ id: 'attr-laminating', name: 'Laminating Glossy', quantity: 2, amount: '930000.00' }],
                line_total: '1130000.00',
            },
        });

        expect(attributePriceRows(order)).toEqual([{ label: 'Laminating Glossy x 2', amount: 'Rp 930.000' }]);
        expect(attributePriceRows({
            ...order,
            pricing_breakdown: {
                ...order.pricing_breakdown!,
                attributes: [{ id: 'attr-laminating', name: 'Laminating Glossy', quantity: 1, amount: '930000.00' }],
            },
        })).toEqual([{ label: 'Laminating Glossy', amount: 'Rp 930.000' }]);
    });

    it('returns nothing without priced attributes', () => {
        expect(basePriceRow(orderFixture({ pricing_breakdown: null }))).toBeNull();
        expect(attributePriceRows(orderFixture({ pricing_breakdown: null }))).toEqual([]);
        expect(basePriceRow(orderFixture({
            pricing_breakdown: { base_amount: '10.00', attributes: [], line_total: '10.00' },
        }))).toBeNull();
        expect(attributePriceRows(orderFixture({
            pricing_breakdown: { base_amount: '10.00', attributes: [], line_total: '10.00' },
        }))).toEqual([]);
    });

    it('uses each backend entry name, quantity, and amount in order', () => {
        const order = orderFixture({
            attribute_names: ['Different Name'],
            selected_attributes: ['different-id'],
            pricing_breakdown: {
                base_amount: '100.00',
                attributes: [
                    { id: 'a1', name: 'First', quantity: 1, amount: '10.50' },
                    { id: 'a2', name: 'Second', quantity: 3, amount: '20.25' },
                ],
                line_total: '130.75',
            },
        });

        expect(attributePriceRows(order)).toEqual([
            { label: 'First', amount: 'Rp 10,50' },
            { label: 'Second x 3', amount: 'Rp 20,25' },
        ]);
    });
});

describe('design fee row', () => {
    it('shows Jasa desain only when the stored fee is positive', () => {
        const order = orderFixture({
            pricing_breakdown: {
                base_amount: '100000.00',
                design_fee: '25000.00',
                attributes: [],
                line_total: '125000.00',
            },
        });

        expect(designFeeRow(order)).toEqual({ label: 'Jasa desain', amount: 'Rp 25.000' });
    });

    it('returns nothing for a zero or missing fee and for an old breakdown', () => {
        const zero = orderFixture({
            pricing_breakdown: {
                base_amount: '100000.00',
                design_fee: '0.00',
                attributes: [],
                line_total: '100000.00',
            },
        });
        const old = orderFixture({
            pricing_breakdown: { base_amount: '100000.00', attributes: [], line_total: '100000.00' },
        });

        expect(designFeeRow(zero)).toBeNull();
        expect(designFeeRow(old)).toBeNull();
        expect(designFeeRow(orderFixture({ pricing_breakdown: null }))).toBeNull();
    });
});

describe('attribute price rows by pricing unit', () => {
    type BreakdownAttributes = NonNullable<Order['pricing_breakdown']>['attributes'];

    function rows(attributes: BreakdownAttributes): string[] {
        const order = orderFixture({
            pricing_breakdown: {
                base_amount: '0.00',
                design_fee: '0.00',
                attributes,
                line_total: '0.00',
            },
        });

        return attributePriceRows(order).map((row) => row.label);
    }

    it('labels per_pcs rows with pcs only when the count exceeds one', () => {
        expect(rows([{ id: 'a1', name: 'Mata Ayam', quantity: 4, pricing_unit: 'per_pcs', multiplier: 4, amount: '8000.00' }]))
            .toEqual(['Mata Ayam x 4 pcs']);
        expect(rows([{ id: 'a1', name: 'Mata Ayam', quantity: 1, pricing_unit: 'per_pcs', multiplier: 1, amount: '2000.00' }]))
            .toEqual(['Mata Ayam']);
    });

    it('labels per_sheet rows with lembar', () => {
        expect(rows([{ id: 'a2', name: 'Potong A3', quantity: 3, pricing_unit: 'per_sheet', multiplier: 3, amount: '15000.00' }]))
            .toEqual(['Potong A3 x 3 lembar']);
        expect(rows([{ id: 'a2', name: 'Potong A3', quantity: 1, pricing_unit: 'per_sheet', multiplier: 1, amount: '5000.00' }]))
            .toEqual(['Potong A3']);
    });

    it('always shows the m2 basis from the multiplier', () => {
        expect(rows([{ id: 'a3', name: 'Laminating Glossy', quantity: 1, pricing_unit: 'per_m2', multiplier: 6, amount: '30000.00' }]))
            .toEqual(['Laminating Glossy (6 m2)']);
        expect(rows([{ id: 'a3', name: 'Laminating Glossy', quantity: 1, pricing_unit: 'per_m2', multiplier: 1.5, amount: '30000.00' }]))
            .toEqual(['Laminating Glossy (1,5 m2)']);
    });

    it('keeps flat rows plain regardless of count', () => {
        expect(rows([{ id: 'a4', name: 'Biaya finishing', quantity: 2, pricing_unit: 'flat', multiplier: 1, amount: '10000.00' }]))
            .toEqual(['Biaya finishing']);
    });

    it('falls back to Name x Count when the breakdown has no pricing unit', () => {
        expect(rows([{ id: 'a5', name: 'Laminating Glossy', quantity: 2, amount: '930000.00' }]))
            .toEqual(['Laminating Glossy x 2']);
        expect(rows([{ id: 'a5', name: 'Laminating Glossy', quantity: 1, amount: '930000.00' }]))
            .toEqual(['Laminating Glossy']);
    });
});

describe('pricing v2 receipt details', () => {
    it('keeps legacy spec, material, billing, and base outputs byte-identical', () => {
        const order = orderFixture({
            material: 'Vinyl 440g',
            width: '3',
            length: '2',
            attribute_names: ['Laminating Glossy'],
            selected_attributes: ['a1'],
            attribute_quantities: { a1: 2 },
            area: '1.5',
            quantity: '2',
            unit_price: '20000.00',
            subtotal: '60000.00',
            selling_unit: 'm2',
            pricing_breakdown: {
                base_amount: '200000.00',
                attributes: [{ id: 'attr-laminating', name: 'Laminating Glossy', quantity: 2, amount: '930000.00' }],
                line_total: '1130000.00',
            },
        });

        expect(specLine(order)).toBe('Vinyl 440g | 3 x 2 m | Laminating Glossy x 2');
        expect(materialLine(order)).toBe('Vinyl 440g | 3 x 2 m');
        expect(billingLine(order)).toBe('2 pcs (3 m²) x Rp 20.000');
        expect(basePriceRow(order)).toEqual({ label: BASE_PRICE_LABEL, amount: 'Rp 200.000' });
        expect(specV2Line(order)).toBe('');
    });

    it('builds v2 spec details in variant, sides, pages order', () => {
        expect(specV2Line(orderFixture({
            variant_name: 'Hitam XL',
            sides: 2,
            page_count: 40,
        }))).toBe('Hitam XL | 2 Sisi | 40 hal');
        expect(specV2Line(orderFixture({ variant_name: 'Hitam XL' }))).toBe('Hitam XL');
        expect(specV2Line(orderFixture({ sides: 2 }))).toBe('2 Sisi');
        expect(specV2Line(orderFixture({ page_count: 3 }))).toBe('3 hal');
    });

    it('omits default v2 details', () => {
        expect(specV2Line(orderFixture({
            variant_name: '',
            sides: 1,
            page_count: 1,
        }))).toBe('');
        expect(specV2Line(orderFixture({ sides: 2, page_count: 1 }))).toBe('2 Sisi');
        expect(specV2Line(orderFixture({ variant_name: '   ' }))).toBe('');
    });

    it('appends v2 details to specLine without changing legacy output', () => {
        const order = orderFixture({
            material: 'Vinyl 440g',
            width: '3',
            length: '2',
            attribute_names: ['Laminating Glossy'],
            selected_attributes: ['a1'],
            variant_name: 'Doff',
            sides: 2,
            page_count: 4,
        });

        expect(specLine(order)).toBe('Vinyl 440g | 3 x 2 m | Laminating Glossy | Doff | 2 Sisi | 4 hal');
        expect(specLine({ ...order, variant_name: null, sides: 1, page_count: 1 }))
            .toBe('Vinyl 440g | 3 x 2 m | Laminating Glossy');
    });

    it('shows Biaya setup from breakdown setup fee, falling back to order setup fee', () => {
        const withBreakdown = orderFixture({
            setup_fee: '5000.00',
            pricing_breakdown: {
                base_amount: '100000.00',
                setup_fee: '15000.00',
                attributes: [],
                line_total: '115000.00',
            },
        });
        const fallback = orderFixture({ setup_fee: '20000.00', pricing_breakdown: null });

        expect(setupFeeRow(withBreakdown)).toEqual({ label: 'Biaya setup', amount: 'Rp 15.000' });
        expect(setupFeeRow(fallback)).toEqual({ label: 'Biaya setup', amount: 'Rp 20.000' });
        expect(setupFeeRow(orderFixture({
            setup_fee: '5000.00',
            pricing_breakdown: {
                base_amount: '100000.00',
                setup_fee: '0.00',
                attributes: [],
                line_total: '100000.00',
            },
        }))).toBeNull();
    });

    it('returns null for zero or absent setup fees', () => {
        expect(setupFeeRow(orderFixture({ setup_fee: '0.00' }))).toBeNull();
        expect(setupFeeRow(orderFixture())).toBeNull();
        expect(setupFeeRow(orderFixture({
            pricing_breakdown: { base_amount: '100000.00', attributes: [], line_total: '100000.00' },
        }))).toBeNull();
    });

    it('renders base price for new orders with setup fee or BOM sell and no attributes', () => {
        expect(basePriceRow(orderFixture({
            pricing_breakdown: {
                base_amount: '100000.00',
                setup_fee: '15000.00',
                attributes: [],
                line_total: '115000.00',
            },
        }))).toEqual({ label: BASE_PRICE_LABEL, amount: 'Rp 100.000' });
        expect(basePriceRow(orderFixture({
            pricing_breakdown: {
                base_amount: '100000.00',
                bom_sell: '25000.00',
                attributes: [],
                line_total: '125000.00',
            },
        }))).toEqual({ label: BASE_PRICE_LABEL, amount: 'Rp 100.000' });
        expect(basePriceRow(orderFixture({
            pricing_breakdown: { base_amount: '100000.00', attributes: [], line_total: '100000.00' },
        }))).toBeNull();
    });
});

describe('billingLine', () => {
    it('prints area pieces in m² and zero-area lines with the selling unit', () => {
        expect(billingLine(orderFixture({
            area: '1.5', quantity: '2', unit_price: '20000.00', subtotal: '60000.00', selling_unit: 'm2',
        }))).toBe('2 pcs (3 m²) x Rp 20.000');
        expect(billingLine(orderFixture({
            area: '0.00', quantity: '3', unit_price: '35000.00', subtotal: '105000.00',
        }))).toBe('3 pcs x Rp 35.000');
    });

    it('returns null when line money is missing', () => {
        expect(billingLine(orderFixture({
            area: '0.00', quantity: '3', unit_price: undefined, subtotal: undefined,
        }))).toBeNull();
    });
});

describe('showInputter', () => {
    it('hides the inputter when the creator is the cashier', () => {
        expect(showInputter(invoiceWithCreator('u-1', [payment({ cashier_id: 'u-1' })]),
            payment({ cashier_id: 'u-1' }))).toBe(false);
    });

    it('shows the inputter for a different cashier or no payment', () => {
        expect(showInputter(invoiceWithCreator('u-1', [payment({ cashier_id: 'u-2' })]),
            payment({ cashier_id: 'u-2' }))).toBe(true);
        expect(showInputter(invoiceWithCreator('u-1', []), null)).toBe(true);
        expect(showInputter({ ...invoice(), designer: null }, null)).toBe(false);
    });
});

describe('sameFormattedTime', () => {
    it('compares formatted wall-clock values regardless of Z suffix', () => {
        expect(sameFormattedTime('2026-11-30 10:00:00', '2026-11-30T10:00:00Z')).toBe(true);
        expect(sameFormattedTime('2026-11-30 10:00:00', '2026-11-30T11:00:00Z')).toBe(false);
    });
});

describe('pelunasanAmount', () => {
    it('subtracts the down payment from the grand total', () => {
        expect(pelunasanAmount({ ...invoice(), grand_total: '100000.00', dp_amount: '20000.00' })).toBe('Rp 80.000');
    });
});

describe('unitLabel', () => {
    it('maps receipt unit labels and defaults to pcs', () => {
        expect(unitLabel('m2')).toBe('m²');
        expect(unitLabel('meter_lari')).toBe('m');
        expect(unitLabel('lembar')).toBe('lbr');
        expect(unitLabel('pcs')).toBe('pcs');
        expect(unitLabel('roll')).toBe('roll');
        expect(unitLabel('kg')).toBe('kg');
        expect(unitLabel('liter')).toBe('liter');
        expect(unitLabel('batang')).toBe('batang');
        expect(unitLabel('')).toBe('pcs');
        expect(unitLabel(null)).toBe('pcs');
        expect(unitLabel(undefined)).toBe('pcs');
        expect(unitLabel('unknown')).toBe('pcs');
    });
});

describe('receiptItemSpec', () => {
    it('builds the m2 dimensional spec with material and piece count', () => {
        const order = orderFixture({
            product: 'Spanduk',
            material: 'Flexi China 280g',
            width: '2.5',
            length: '2',
            area: '5.00',
            quantity: '1',
            selling_unit: 'm2',
            pricing_breakdown: {
                base_amount: '125000.00',
                product_base_amount: '125000.00',
                base_unit_price: '25000.00',
                charge_multiplier: 5,
                raw_units: 5,
                charge_unit: 'm2',
                attributes: [],
                line_total: '125000.00',
            },
        });

        expect(receiptItemSpec(order)).toBe('Flexi China 280g · 2,5 × 2 m (5 m²) · 1 pcs');
    });

    it('adds the minimum-charge suffix when the charge multiplier exceeds raw units', () => {
        const order = orderFixture({
            product: 'Spanduk',
            material: 'Flexi China 280g',
            width: '0.5',
            length: '0.5',
            area: '0.25',
            quantity: '1',
            selling_unit: 'm2',
            pricing_breakdown: {
                base_amount: '25000.00',
                product_base_amount: '25000.00',
                base_unit_price: '25000.00',
                charge_multiplier: 1,
                raw_units: 0.25,
                charge_unit: 'm2',
                attributes: [],
                line_total: '25000.00',
            },
        });

        expect(receiptItemSpec(order)).toContain(', min. 1 m²');
    });

    it('builds the lembar spec with variant and sides', () => {
        const order = orderFixture({
            product: 'Brosur',
            material: 'Art Paper 150g',
            variant_name: 'A5',
            sides: 2,
            quantity: '100',
            selling_unit: 'lembar',
        });

        expect(receiptItemSpec(order)).toBe('Art Paper 150g · A5 · 2 Sisi · 100 lbr');
    });

    it('appends Harga khusus for manual-price orders from order or breakdown', () => {
        const byOrder = orderFixture({
            product: 'Brosur',
            material: 'Art Paper 150g',
            quantity: '10',
            selling_unit: 'pcs',
            is_manual_price: true,
        });
        const byBreakdown = orderFixture({
            product: 'Brosur',
            material: 'Art Paper 150g',
            quantity: '10',
            selling_unit: 'pcs',
            pricing_breakdown: {
                base_amount: '100000.00',
                is_manual_price: true,
                attributes: [],
                line_total: '100000.00',
            },
        });

        expect(receiptItemSpec(byOrder)).toContain(' · Harga khusus');
        expect(receiptItemSpec(byBreakdown)).toContain(' · Harga khusus');
    });

    it('uses area-only and meter_lari dimensions with the pcs piece count', () => {
        expect(receiptItemSpec(orderFixture({
            product: 'Spanduk',
            material: 'Flexi China 280g',
            area: '1.5',
            quantity: '2',
            selling_unit: 'm2',
        }))).toBe('Flexi China 280g · 1,5 m² · 2 pcs');
        expect(receiptItemSpec(orderFixture({
            product: 'Banner',
            material: 'Vinyl 440g',
            length: '3',
            quantity: '2',
            selling_unit: 'meter_lari',
        }))).toContain('3 m · 2 pcs');
    });

    it('shows metres for a plain meter_lari item with zero area', () => {
        const spec = receiptItemSpec(orderFixture({
            product: 'Banner',
            material: 'Vinyl 440g',
            length: '3',
            area: '0.00',
            quantity: '2',
            selling_unit: 'meter_lari',
        }));

        expect(spec).toContain('3 m ·');
        expect(spec).not.toContain('m²');
    });

    it('shows metres for a meter_lari item with fixed-roll width area', () => {
        const spec = receiptItemSpec(orderFixture({
            product: 'Banner',
            material: 'Vinyl 440g',
            width: null,
            length: '3.6',
            area: '3.60',
            quantity: '1',
            selling_unit: 'meter_lari',
        }));

        expect(spec).toContain('3,6 m');
        expect(spec).not.toContain('3,6 m²');
    });

    it('uses the metre unit for the min-charge suffix of a meter_lari item with roll area', () => {
        const spec = receiptItemSpec(orderFixture({
            product: 'Banner',
            material: 'Vinyl 440g',
            width: null,
            length: '3.6',
            area: '3.60',
            quantity: '1',
            selling_unit: 'meter_lari',
            pricing_breakdown: {
                base_amount: '10000.00',
                charge_multiplier: 1,
                raw_units: 0.36,
                charge_unit: 'meter_lari',
                attributes: [],
                line_total: '10000.00',
            },
        }));

        expect(spec).toContain(', min. 1 m');
        expect(spec).not.toContain('min. 1 m²');
    });

    it('omits the material when it matches the product name', () => {
        expect(receiptItemSpec(orderFixture({
            product: 'Flexi China 280g',
            material: 'Flexi China 280g',
            quantity: '1',
            selling_unit: 'pcs',
        }))).toBe('1 pcs');
    });
});

describe('receiptItemRows standard mode', () => {
    it('renders base, attribute, and design rows that sum to line_total', () => {
        const order = orderFixture({
            pricing_breakdown: {
                base_amount: '125000.00',
                design_fee: '25000.00',
                product_base_amount: '125000.00',
                base_unit_price: '25000.00',
                charge_multiplier: 5,
                raw_units: 5,
                charge_unit: 'm2',
                attributes: [
                    {
                        id: 'a1',
                        name: 'Laminating Glossy',
                        quantity: 1,
                        pricing_unit: 'per_m2',
                        multiplier: 5,
                        billed_units: 5,
                        unit_price: '15000.00',
                        amount: '75000.00',
                    },
                    {
                        id: 'a2',
                        name: 'Mata Ayam',
                        quantity: 4,
                        pricing_unit: 'per_pcs',
                        multiplier: 4,
                        billed_units: 4,
                        unit_price: '2500.00',
                        amount: '10000.00',
                    },
                ],
                line_total: '235000.00',
            },
        });

        const rows = receiptItemRows(order);

        expect(rows).toEqual([
            { label: '· Cetak & Bahan', formula: '5 m² × Rp 25.000', amount: 'Rp 125.000' },
            { label: '+ Laminating Glossy', formula: '5 m² × Rp 15.000', amount: 'Rp 75.000' },
            { label: '+ Mata Ayam', formula: '4 pcs × Rp 2.500', amount: 'Rp 10.000' },
            { label: '+ Jasa desain', amount: 'Rp 25.000' },
        ]);
        const parseAmount = (amount: string): number =>
            Number(amount.replace('Rp ', '').replace(/\./g, '').replace(',', '.'));
        const displayedTotal = rows.reduce((sum, row) => sum + parseAmount(row.amount ?? 'Rp 0'), 0);

        expect(displayedTotal).toBe(Number(order.pricing_breakdown?.line_total));
    });

    it('renders the per_m2 quantity factor only above one', () => {
        const order = orderFixture({
            pricing_breakdown: {
                base_amount: '0.00',
                product_base_amount: '0.00',
                base_unit_price: '0.00',
                charge_multiplier: 1,
                raw_units: 1,
                charge_unit: 'pcs',
                attributes: [{
                    id: 'a1',
                    name: 'Laminating',
                    quantity: 2,
                    pricing_unit: 'per_m2',
                    multiplier: 6,
                    billed_units: 12,
                    unit_price: '5000.00',
                    amount: '60000.00',
                }],
                line_total: '60000.00',
            },
        });

        expect(receiptItemRows(order)).toEqual([
            { label: '+ Laminating', formula: '6 m² × 2 × Rp 5.000', amount: 'Rp 60.000' },
        ]);
    });

    it('renders flat attributes without a formula', () => {
        const order = orderFixture({
            pricing_breakdown: {
                base_amount: '0.00',
                product_base_amount: '0.00',
                base_unit_price: '0.00',
                charge_multiplier: 1,
                raw_units: 1,
                charge_unit: 'pcs',
                attributes: [{
                    id: 'a1',
                    name: 'Biaya finishing',
                    quantity: 1,
                    pricing_unit: 'flat',
                    multiplier: 1,
                    billed_units: 1,
                    unit_price: '10000.00',
                    amount: '10000.00',
                }],
                line_total: '10000.00',
            },
        });

        expect(receiptItemRows(order)).toEqual([
            { label: '+ Biaya finishing', amount: 'Rp 10.000' },
        ]);
    });

    it('falls back to the legacy attribute label when unit price data is missing', () => {
        const order = orderFixture({
            pricing_breakdown: {
                base_amount: '0.00',
                product_base_amount: '0.00',
                attributes: [{ id: 'a1', name: 'Laminating Glossy', quantity: 2, amount: '930000.00' }],
                line_total: '930000.00',
            },
        });

        expect(receiptItemRows(order)).toEqual([
            { label: 'Laminating Glossy x 2', amount: 'Rp 930.000' },
        ]);
    });

    it('renders BOM, setup, discount, and min-charge rows in order', () => {
        const order = orderFixture({
            pricing_breakdown: {
                base_amount: '100000.00',
                design_fee: '0.00',
                product_base_amount: '100000.00',
                base_unit_price: '20000.00',
                charge_multiplier: 5,
                raw_units: 5,
                charge_unit: 'pcs',
                attributes: [],
                setup_fee: '15000.00',
                bom_items: [{
                    id: 'b1',
                    name: 'Plastik Packing',
                    quantity: 100,
                    unit: 'pcs',
                    unit_price: '100.00',
                    amount: '10000.00',
                }],
                discounts: [{ type: 'quantity_tier', label: 'Diskon Grosir', percent: '10.00', amount: '18000.00' }],
                min_charge_applied: true,
                min_charge_adjustment: '5000.00',
                line_total: '112000.00',
            },
        });

        expect(receiptItemRows(order)).toEqual([
            { label: '· Cetak & Bahan', formula: '5 pcs × Rp 20.000', amount: 'Rp 100.000' },
            { label: '+ Plastik Packing', formula: '100 pcs × Rp 100', amount: 'Rp 10.000' },
            { label: '+ Biaya setup', amount: 'Rp 15.000' },
            { label: '- Diskon Grosir (10%)', amount: '-Rp 18.000' },
            { label: '+ Penyesuaian Min. Order', amount: 'Rp 5.000' },
        ]);
    });

    it('suffixes the base formula for fixed-tier wholesale pricing', () => {
        const order = orderFixture({
            pricing_breakdown: {
                base_amount: '50000.00',
                product_base_amount: '50000.00',
                base_unit_price: '5000.00',
                charge_multiplier: 10,
                raw_units: 10,
                charge_unit: 'pcs',
                tier_pricing_mode: 'fixed_unit_price',
                attributes: [],
                line_total: '50000.00',
            },
        });

        expect(receiptItemRows(order)[0]?.formula).toBe('10 pcs × Rp 5.000 (Harga grosir)');
    });

    it('suppresses a zero base row when a positive attribute row exists', () => {
        const order = orderFixture({
            pricing_breakdown: {
                base_amount: '0.00',
                product_base_amount: '0.00',
                base_unit_price: '0.00',
                charge_multiplier: 5,
                raw_units: 5,
                charge_unit: 'm2',
                attributes: [{
                    id: 'a1',
                    name: 'Laminating',
                    quantity: 1,
                    pricing_unit: 'per_m2',
                    multiplier: 5,
                    billed_units: 5,
                    unit_price: '15000.00',
                    amount: '75000.00',
                }],
                line_total: '75000.00',
            },
        });

        expect(receiptItemRows(order).map((row) => row.label)).toEqual(['+ Laminating']);
    });

    it('renders per_sheet formulas with billed units', () => {
        const order = orderFixture({
            pricing_breakdown: {
                base_amount: '0.00',
                product_base_amount: '0.00',
                base_unit_price: '0.00',
                charge_multiplier: 1,
                raw_units: 1,
                charge_unit: 'pcs',
                attributes: [{
                    id: 'a1',
                    name: 'Potong A3',
                    quantity: 3,
                    pricing_unit: 'per_sheet',
                    multiplier: 3,
                    billed_units: 3,
                    unit_price: '5000.00',
                    amount: '15000.00',
                }],
                line_total: '15000.00',
            },
        });

        expect(receiptItemRows(order)).toEqual([
            { label: '+ Potong A3', formula: '3 lbr × Rp 5.000', amount: 'Rp 15.000' },
        ]);
    });

    it('renders the non-priced finishing line when priced attributes are empty', () => {
        const order = orderFixture({
            attribute_names: ['Laminating'],
            pricing_breakdown: {
                base_amount: '100000.00',
                product_base_amount: '100000.00',
                base_unit_price: '100000.00',
                charge_multiplier: 1,
                raw_units: 1,
                charge_unit: 'pcs',
                attributes: [],
                line_total: '100000.00',
            },
        });

        expect(receiptItemRows(order)).toEqual([
            { label: '· Cetak & Bahan', formula: '1 pcs × Rp 100.000', amount: 'Rp 100.000' },
            { label: 'Finishing: Laminating' },
        ]);
    });
});

describe('receiptItemRows manual and fallback modes', () => {
    it('renders manual-price rows without priced attribute or BOM rows', () => {
        const order = orderFixture({
            attribute_names: ['Laminating'],
            pricing_breakdown: {
                base_amount: '100000.00',
                product_base_amount: '100000.00',
                base_unit_price: '50000.00',
                charge_multiplier: 2,
                raw_units: 2,
                charge_unit: 'pcs',
                is_manual_price: true,
                attributes: [],
                line_total: '100000.00',
            },
        });

        expect(receiptItemRows(order)).toEqual([
            { label: 'Harga khusus', formula: '2 pcs × Rp 50.000', amount: 'Rp 100.000' },
            { label: 'Finishing: Laminating' },
        ]);
    });

    it('renders the fallback attribute and design rows without a breakdown', () => {
        const order = orderFixture({
            attribute_names: ['Laminating Glossy'],
            selected_attributes: ['a1'],
            attribute_quantities: { a1: 2 },
            design_fee: '25000.00',
            pricing_breakdown: null,
        });

        expect(receiptItemRows(order)).toEqual([
            { label: 'Laminating Glossy x 2' },
            { label: 'Jasa desain', amount: 'Rp 25.000' },
        ]);
    });

    it('renders drift rows with the historical-transaction note', () => {
        const order = orderFixture({
            attribute_names: ['Laminating Glossy'],
            selected_attributes: ['a1'],
            attribute_quantities: { a1: 2 },
            design_fee: '25000.00',
            pricing_breakdown: {
                base_amount: '0.00',
                design_fee: '25000.00',
                historical_drift: true,
                attributes: [],
                line_total: '25000.00',
            },
        });

        expect(receiptItemRows(order)).toEqual([
            { label: 'Laminating Glossy x 2' },
            { label: 'Jasa desain', amount: 'Rp 25.000' },
            { label: 'Harga sesuai transaksi saat pemesanan' },
        ]);
    });

    it('renders drift attribute amounts without formulas when priced attributes exist', () => {
        const order = orderFixture({
            attribute_names: ['Other Name'],
            pricing_breakdown: {
                base_amount: '0.00',
                design_fee: '0.00',
                historical_drift: true,
                attributes: [{ id: 'a1', name: 'Laminating Glossy', quantity: 2, amount: '930000.00' }],
                line_total: '930000.00',
            },
        });

        expect(receiptItemRows(order)).toEqual([
            { label: 'Laminating Glossy', amount: 'Rp 930.000' },
            { label: 'Harga sesuai transaksi saat pemesanan' },
        ]);
    });
});

describe('orderBreakdownRows', () => {
    const parseAmount = (amount: string): number =>
        Number(amount.replace('Rp ', '').replace(/\./g, '').replace(',', '.'));

    const rowSum = (rows: ReturnType<typeof orderBreakdownRows>): number =>
        rows.reduce((sum, row) => sum + parseAmount(row.amount ?? 'Rp 0'), 0);

    it('renders a discounted standard order that reconciles to line_total', () => {
        const order = orderFixture({
            pricing_breakdown: {
                base_amount: '100000.00',
                design_fee: '0.00',
                product_base_amount: '100000.00',
                base_unit_price: '20000.00',
                charge_multiplier: 5,
                raw_units: 5,
                charge_unit: 'pcs',
                attributes: [],
                setup_fee: '15000.00',
                bom_items: [{
                    id: 'b1',
                    name: 'Plastik Packing',
                    quantity: 100,
                    unit: 'pcs',
                    unit_price: '100.00',
                    amount: '10000.00',
                }],
                discounts: [{ type: 'quantity_tier', label: 'Diskon Grosir', percent: '10.00', amount: '18000.00' }],
                min_charge_applied: true,
                min_charge_adjustment: '5000.00',
                line_total: '112000.00',
            },
        });

        const rows = orderBreakdownRows(order);

        expect(rows).toEqual([
            { label: 'Harga dasar (produk + bahan)', formula: '5 pcs × Rp 20.000', amount: 'Rp 100.000' },
            { label: 'Plastik Packing', formula: '100 pcs × Rp 100', amount: 'Rp 10.000' },
            { label: 'Biaya setup', amount: 'Rp 15.000' },
            { label: '- Diskon Grosir (10%)', amount: '-Rp 18.000' },
            { label: 'Penyesuaian Min. Order', amount: 'Rp 5.000' },
        ]);
        expect(rowSum(rows)).toBe(112000);
    });

    it('renders gross attributes and design fee with formulas preserved', () => {
        const order = orderFixture({
            pricing_breakdown: {
                base_amount: '125000.00',
                design_fee: '25000.00',
                product_base_amount: '125000.00',
                base_unit_price: '25000.00',
                charge_multiplier: 5,
                raw_units: 5,
                charge_unit: 'm2',
                attributes: [
                    {
                        id: 'a1',
                        name: 'Laminating Glossy',
                        quantity: 1,
                        pricing_unit: 'per_m2',
                        multiplier: 5,
                        billed_units: 5,
                        unit_price: '15000.00',
                        amount: '75000.00',
                    },
                    {
                        id: 'a2',
                        name: 'Mata Ayam',
                        quantity: 4,
                        pricing_unit: 'per_pcs',
                        multiplier: 4,
                        billed_units: 4,
                        unit_price: '2500.00',
                        amount: '10000.00',
                    },
                ],
                line_total: '235000.00',
            },
        });

        const rows = orderBreakdownRows(order);

        expect(rows).toEqual([
            { label: 'Harga dasar (produk + bahan)', formula: '5 m² × Rp 25.000', amount: 'Rp 125.000' },
            { label: 'Laminating Glossy', formula: '5 m² × Rp 15.000', amount: 'Rp 75.000' },
            { label: 'Mata Ayam', formula: '4 pcs × Rp 2.500', amount: 'Rp 10.000' },
            { label: 'Jasa desain', amount: 'Rp 25.000' },
        ]);
        expect(rowSum(rows)).toBe(235000);
    });

    it('renders manual-price rows only, ignoring a stray priced attribute', () => {
        const order = orderFixture({
            attribute_names: ['Laminating'],
            pricing_breakdown: {
                base_amount: '100000.00',
                product_base_amount: '100000.00',
                base_unit_price: '50000.00',
                charge_multiplier: 2,
                raw_units: 2,
                charge_unit: 'pcs',
                is_manual_price: true,
                design_fee: '25000.00',
                setup_fee: '15000.00',
                attributes: [{
                    id: 'a1',
                    name: 'Laminating Glossy',
                    quantity: 1,
                    pricing_unit: 'flat',
                    multiplier: 1,
                    billed_units: 1,
                    unit_price: '9999.00',
                    amount: '9999.00',
                }],
                bom_items: [{
                    id: 'b1',
                    name: 'Stray BOM',
                    quantity: 1,
                    unit: 'pcs',
                    unit_price: '8888.00',
                    amount: '8888.00',
                }],
                line_total: '140000.00',
            },
        });

        const rows = orderBreakdownRows(order);

        expect(rows).toEqual([
            { label: 'Harga khusus', formula: '2 pcs × Rp 50.000', amount: 'Rp 100.000' },
            { label: 'Jasa desain', amount: 'Rp 25.000' },
            { label: 'Biaya setup', amount: 'Rp 15.000' },
        ]);
        expect(JSON.stringify(rows)).not.toContain('Laminating Glossy');
        expect(JSON.stringify(rows)).not.toContain('Stray BOM');
        expect(JSON.stringify(rows)).not.toContain('Finishing:');
    });

    it('renders drift attribute amounts with the historical note and no base row', () => {
        const order = orderFixture({
            attribute_names: ['Other Name'],
            pricing_breakdown: {
                base_amount: '0.00',
                design_fee: '0.00',
                historical_drift: true,
                attributes: [{ id: 'a1', name: 'Laminating Glossy', quantity: 2, amount: '930000.00' }],
                line_total: '930000.00',
            },
        });

        expect(orderBreakdownRows(order)).toEqual([
            { label: 'Laminating Glossy', amount: 'Rp 930.000' },
            { label: 'Harga sesuai transaksi saat pemesanan' },
        ]);
    });

    it('renders only the design fee row when there is no breakdown', () => {
        const order = orderFixture({
            attribute_names: ['Laminating Glossy'],
            design_fee: '25000.00',
            pricing_breakdown: null,
        });

        expect(orderBreakdownRows(order)).toEqual([
            { label: 'Jasa desain', amount: 'Rp 25.000' },
        ]);
    });

    it('drops the base row for a legacy empty breakdown but keeps it with a legacy attribute', () => {
        const legacyEmpty = orderFixture({
            pricing_breakdown: {
                base_amount: '200000.00',
                attributes: [],
                line_total: '1130000.00',
            },
        });
        const legacyWithAttribute = orderFixture({
            pricing_breakdown: {
                base_amount: '200000.00',
                attributes: [{ id: 'attr-laminating', name: 'Laminating Glossy', quantity: 2, amount: '930000.00' }],
                line_total: '1130000.00',
            },
        });

        expect(orderBreakdownRows(legacyEmpty)).toEqual([]);
        expect(orderBreakdownRows(legacyWithAttribute)).toEqual([
            { label: 'Harga dasar (produk + bahan)', amount: 'Rp 200.000' },
            { label: 'Laminating Glossy x 2', amount: 'Rp 930.000' },
        ]);
    });

    it('never leaks bom_cost into the rows', () => {
        const order = orderFixture({
            pricing_breakdown: {
                base_amount: '100000.00',
                design_fee: '0.00',
                product_base_amount: '100000.00',
                base_unit_price: '20000.00',
                charge_multiplier: 5,
                raw_units: 5,
                charge_unit: 'pcs',
                attributes: [],
                setup_fee: '15000.00',
                bom_sell: '10000.00',
                bom_cost: '7777.00',
                bom_items: [{
                    id: 'b1',
                    name: 'Plastik Packing',
                    quantity: 100,
                    unit: 'pcs',
                    unit_price: '100.00',
                    amount: '10000.00',
                }],
                discounts: [{ type: 'quantity_tier', label: 'Diskon Grosir', percent: '10.00', amount: '18000.00' }],
                min_charge_applied: true,
                min_charge_adjustment: '5000.00',
                line_total: '112000.00',
            },
        });

        expect(JSON.stringify(orderBreakdownRows(order))).not.toContain('7777');
    });
});

describe('basePriceRow and designFeeRow fallbacks', () => {
    it('shows the base row for a design-fee-only breakdown', () => {
        expect(basePriceRow(orderFixture({
            pricing_breakdown: {
                base_amount: '100000.00',
                design_fee: '25000.00',
                attributes: [],
                line_total: '125000.00',
            },
        }))).toEqual({ label: BASE_PRICE_LABEL, amount: 'Rp 100.000' });
    });

    it('falls back to the order design fee only when the breakdown fee is absent', () => {
        expect(designFeeRow(orderFixture({
            pricing_breakdown: null,
            design_fee: '25000.00',
        }))).toEqual({ label: 'Jasa desain', amount: 'Rp 25.000' });
        expect(designFeeRow(orderFixture({
            design_fee: '25000.00',
            pricing_breakdown: {
                base_amount: '100000.00',
                design_fee: '0.00',
                attributes: [],
                line_total: '100000.00',
            },
        }))).toBeNull();
    });
});
