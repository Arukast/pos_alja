import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';

import { ProductTiersField, productPayload, type ProductTierValue } from './ProductTiersField';

const rows: ProductTierValue[] = [
    { id: 't1', min_qty: 50, discount_percent: '10.00' },
    { id: 't2', min_qty: 100, discount_percent: '20.00' },
];

describe('ProductTiersField', () => {
    it('test_tier_editor_renders_stored_rows_with_indonesian_labels', () => {
        const html = renderToStaticMarkup(
            <ProductTiersField value={rows} onChange={vi.fn()} errors={{ 'tiers.1.discount_percent': 'Diskon tidak valid' }} />
        );

        expect(html).toContain('Tier Jumlah');
        expect(html).toContain('Jumlah minimum');
        expect(html).toContain('Diskon (%)');
        expect(html).toContain('Persentase 0–100');
        expect(html).toContain('value="50"');
        expect(html).toContain('value="10.00"');
        expect(html).toContain('min="0"');
        expect(html).toContain('max="100"');
        expect(html).toContain('Diskon tidak valid');
        expect(html).toContain('>Tambah tier</button>');
        expect(html).toContain('>Hapus tier</button>');
    });

    it('test_tier_editor_has_no_default_row_and_hides_actions_when_disabled', () => {
        const empty = renderToStaticMarkup(<ProductTiersField value={[]} onChange={vi.fn()} errors={{}} />);
        expect(empty).not.toContain('value="1"');
        expect(empty).not.toContain('>Hapus tier</button>');

        const disabled = renderToStaticMarkup(
            <ProductTiersField value={rows} onChange={vi.fn()} errors={{}} disabled />
        );
        expect(disabled).not.toContain('>Tambah tier</button>');
        expect(disabled).not.toContain('>Hapus tier</button>');
        expect(disabled).toContain('disabled');
    });

    it('test_product_payload_preserves_hidden_pivot_ids_and_all_tiers', () => {
        const payload = productPayload({
            name: 'Spanduk',
            product_category_id: 'cat-1',
            selling_unit: 'pcs',
            requires_material: false,
            uses_attributes: false,
            material_ids: ['mat-1', 'mat-2'],
            attribute_type_ids: ['type-1'],
            attribute_ids: ['attr-1'],
            price: '0.00',
            cost: '0.00',
            tiers: rows,
        });

        expect(payload).toMatchObject({
            price: '0.00',
            cost: '0.00',
            material_ids: ['mat-1', 'mat-2'],
            attribute_type_ids: ['type-1'],
            attribute_ids: ['attr-1'],
            tiers: [
                { id: 't1', min_qty: 50, discount_percent: '10.00' },
                { id: 't2', min_qty: 100, discount_percent: '20.00' },
            ],
        });
        expect(payload.tiers).toEqual([
            { id: 't1', min_qty: 50, discount_percent: '10.00' },
            { id: 't2', min_qty: 100, discount_percent: '20.00' },
        ]);
    });

    it('test_tier_editor_renders_basis_and_pricing_mode_with_conditional_unit_price', () => {
        const percentHtml = renderToStaticMarkup(
            <ProductTiersField value={rows} onChange={vi.fn()} errors={{}} />
        );
        expect(percentHtml).toContain('Dasar tier');
        expect(percentHtml).toContain('Jumlah');
        expect(percentHtml).toContain('Satuan muatan');
        expect(percentHtml).toContain('Mode harga');
        expect(percentHtml).toContain('Harga satuan tetap');
        expect(percentHtml).not.toContain('Harga satuan (Rp)');

        const fixedHtml = renderToStaticMarkup(
            <ProductTiersField
                value={[
                    {
                        id: 't3',
                        min_qty: 10,
                        tier_basis: 'charge_units',
                        pricing_mode: 'fixed_unit_price',
                        unit_price: '5000',
                    },
                ]}
                onChange={vi.fn()}
                errors={{ 'tiers.0.unit_price': 'Harga satuan wajib diisi.' }}
            />
        );
        expect(fixedHtml).toContain('Harga satuan (Rp)');
        expect(fixedHtml).toContain('value="5000"');
        expect(fixedHtml).toContain('Harga satuan wajib diisi.');
        expect(fixedHtml).not.toContain('Diskon (%)');
    });

    it('test_product_payload_sends_new_tier_fields_only_for_form_rows', () => {
        const payload = productPayload({
            name: 'Spanduk',
            product_category_id: 'cat-1',
            selling_unit: 'm2',
            tiers: [
                {
                    id: 't1',
                    min_qty: '10',
                    discount_percent: '5.00',
                    tier_basis: 'charge_units',
                    pricing_mode: 'percent_discount',
                    unit_price: '123',
                },
                {
                    min_qty: '20',
                    discount_percent: '',
                    tier_basis: 'charge_units',
                    pricing_mode: 'fixed_unit_price',
                    unit_price: '4000',
                },
            ],
        });

        expect(payload.tiers).toEqual([
            {
                id: 't1',
                min_qty: 10,
                discount_percent: '5.00',
                tier_basis: 'charge_units',
                pricing_mode: 'percent_discount',
                unit_price: null,
            },
            {
                min_qty: 20,
                discount_percent: null,
                tier_basis: 'charge_units',
                pricing_mode: 'fixed_unit_price',
                unit_price: '4000',
            },
        ]);
    });
});
