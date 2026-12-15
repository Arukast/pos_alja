import type { ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { beforeEach, describe, expect, it, vi } from 'vitest';

type InputProps = {
    label?: string;
    value?: string;
    error?: string;
    disabled?: boolean;
    checked?: boolean;
    onChange?: (event?: { target?: { value?: string; checked?: boolean } }) => void;
    [key: string]: unknown;
};

type SelectProps = {
    label?: string;
    value?: string;
    error?: string;
    disabled?: boolean;
    onChange?: (event?: { target?: { value?: string } }) => void;
    children?: ReactNode;
    [key: string]: unknown;
};

type CheckboxProps = {
    label?: string;
    checked?: boolean;
    error?: string;
    disabled?: boolean;
    onChange?: (event?: { target?: { checked?: boolean } }) => void;
    [key: string]: unknown;
};

type ButtonProps = {
    children?: ReactNode;
    disabled?: boolean;
    onClick?: () => void;
    [key: string]: unknown;
};

const inputProps: InputProps[] = [];
const selectProps: SelectProps[] = [];
const checkboxProps: CheckboxProps[] = [];
const buttonProps: ButtonProps[] = [];

vi.mock('../../components/ui/Input', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../../components/ui/Input')>();

    return {
        ...actual,
        Input: (props: InputProps) => {
            inputProps.push(props);

            return (actual.Input as unknown as (props: InputProps) => ReactNode)(props);
        },
    };
});

vi.mock('../../components/ui/Select', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../../components/ui/Select')>();

    return {
        ...actual,
        Select: (props: SelectProps) => {
            selectProps.push(props);

            return (actual.Select as unknown as (props: SelectProps) => ReactNode)(props);
        },
    };
});

vi.mock('../../components/ui/Checkbox', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../../components/ui/Checkbox')>();

    return {
        ...actual,
        Checkbox: (props: CheckboxProps) => {
            checkboxProps.push(props);

            return (actual.Checkbox as unknown as (props: CheckboxProps) => ReactNode)(props);
        },
    };
});

vi.mock('../../components/ui/Button', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../../components/ui/Button')>();

    return {
        ...actual,
        Button: (props: ButtonProps) => {
            buttonProps.push(props);

            return (actual.Button as unknown as (props: ButtonProps) => ReactNode)(props);
        },
    };
});

import type { Material } from '../../api/types';
import { ProductBomField } from './ProductBomField';
import { ProductTiersField } from './ProductTiersField';
import { ProductVariantsField } from './ProductVariantsField';
import { productPayload } from './ProductTiersField';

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

const buttonByLabel = (label: string) => {
    const button = buttonProps.find((props) => props.children === label);
    expect(button).toBeDefined();

    return button!;
};

beforeEach(() => {
    inputProps.length = 0;
    selectProps.length = 0;
    checkboxProps.length = 0;
    buttonProps.length = 0;
});

describe('product pricing v2 form fields', () => {
    it('test_product_payload_applies_neutral_v2_scalar_defaults', () => {
        const payload = productPayload({
            name: 'Spanduk',
            product_category_id: 'cat-1',
            selling_unit: 'pcs',
            tiers: [],
        });

        expect(payload).toMatchObject({
            sku: null,
            estimated_lead_hours: null,
            fixed_roll_width: null,
            min_charge_unit: null,
            min_charge_mode: 'total',
            min_charge_amount: '0.00',
            setup_fee: '0.00',
            setup_cost: '0.00',
            supports_double_sided: false,
            double_sided_price_multiplier: '1.0000',
            supports_pages: false,
            default_pages: 1,
            pages_per_sheet: 1,
            required_attribute_type_ids: [],
            bom_items: [],
            variants: [],
        });
    });

    it('test_tier_basis_change_applies_to_all_rows', () => {
        const onChange = vi.fn();
        const value = [
            {
                id: 't1',
                min_qty: 10,
                discount_percent: '5.00',
                tier_basis: 'quantity',
                pricing_mode: 'percent_discount',
            },
            {
                id: 't2',
                min_qty: 20,
                discount_percent: '10.00',
                tier_basis: 'quantity',
                pricing_mode: 'percent_discount',
            },
        ];
        renderToStaticMarkup(
            <ProductTiersField
                value={value}
                onChange={onChange}
                errors={{}}
                defaultTierBasis="quantity"
            />
        );

        const basisSelect = selectProps.find((props) => props.label === 'Dasar tier');
        expect(basisSelect).toBeDefined();
        expect(basisSelect?.value).toBe('quantity');

        basisSelect?.onChange?.({ target: { value: 'charge_units' } });

        expect(onChange).toHaveBeenCalledWith([
            { ...value[0], tier_basis: 'charge_units' },
            { ...value[1], tier_basis: 'charge_units' },
        ]);
    });

    it('test_tier_add_row_uses_default_basis_and_percent_defaults', () => {
        const onChange = vi.fn();
        renderToStaticMarkup(
            <ProductTiersField
                value={[]}
                onChange={onChange}
                errors={{}}
                defaultTierBasis="charge_units"
            />
        );

        buttonByLabel('Tambah tier').onClick?.();

        expect(onChange).toHaveBeenCalledWith([
            {
                min_qty: 1,
                discount_percent: '0',
                tier_basis: 'charge_units',
                pricing_mode: 'percent_discount',
            },
        ]);
    });

    it('test_bom_field_renders_rows_errors_and_updates_with_add_remove', () => {
        const onChange = vi.fn();
        const items = [
            {
                material_id: 'm1',
                usage_per_unit: '2.5',
                usage_basis: 'per_sheet',
                include_price: true,
            },
        ];
        const html = renderToStaticMarkup(
            <ProductBomField
                items={items}
                materials={[material]}
                errors={{ 'bom_items.0.usage_per_unit': 'Pemakaian harus lebih dari 0.' }}
                onChange={onChange}
            />
        );

        expect(html).toContain('Bahan BOM');
        expect(html).toContain('Tambah bahan');
        expect(html).toContain('Hapus bahan');
        expect(html).toContain('Laminating Cair');
        expect(selectProps.find((props) => props.label === 'Basis pemakaian')?.value).toBe(
            'per_sheet'
        );
        expect(checkboxProps.find((props) => props.label === 'Masukkan ke harga jual')?.checked).toBe(
            true
        );
        const usageInput = inputProps.find((props) => props.label === 'Pemakaian per satuan');
        expect(usageInput?.value).toBe('2.5');
        expect(usageInput?.error).toBe('Pemakaian harus lebih dari 0.');

        usageInput?.onChange?.({ target: { value: '3' } });
        expect(onChange).toHaveBeenLastCalledWith([
            { ...items[0], usage_per_unit: '3' },
        ]);

        buttonByLabel('Tambah bahan').onClick?.();
        expect(onChange).toHaveBeenLastCalledWith([
            ...items,
            {
                material_id: '',
                usage_per_unit: '1',
                usage_basis: 'per_unit',
                include_price: false,
            },
        ]);

        buttonByLabel('Hapus bahan').onClick?.();
        expect(onChange).toHaveBeenLastCalledWith([]);
    });

    it('test_variants_field_preserves_ids_and_updates_rows', () => {
        const onChange = vi.fn();
        const variants = [
            {
                id: 'v1',
                name: 'XL',
                sku: 'KAOS-XL',
                price_delta: '15000',
                cost_delta: '5000',
                material_id: 'm1',
                sort_order: 2,
                is_active: true,
            },
        ];
        const html = renderToStaticMarkup(
            <ProductVariantsField
                variants={variants}
                materials={[material]}
                errors={{ 'variants.0.name': 'Nama varian wajib diisi.' }}
                onChange={onChange}
            />
        );

        expect(html).toContain('Varian');
        expect(html).toContain('Tambah varian');
        expect(html).toContain('Hapus varian');
        expect(html).toContain('Laminating Cair');
        expect(
            selectProps.find((props) => props.label === 'Bahan varian (opsional)')?.value
        ).toBe('m1');
        expect(checkboxProps.find((props) => props.label === 'Varian aktif')?.checked).toBe(true);
        const nameInput = inputProps.find((props) => props.label === 'Nama varian');
        expect(nameInput?.value).toBe('XL');
        expect(nameInput?.error).toBe('Nama varian wajib diisi.');

        nameInput?.onChange?.({ target: { value: 'XXL' } });
        expect(onChange).toHaveBeenLastCalledWith([
            { ...variants[0], name: 'XXL' },
        ]);

        buttonByLabel('Tambah varian').onClick?.();
        expect(onChange).toHaveBeenLastCalledWith([
            ...variants,
            {
                name: '',
                sku: '',
                price_delta: '0',
                cost_delta: '0',
                material_id: null,
                sort_order: 1,
                is_active: true,
            },
        ]);

        buttonByLabel('Hapus varian').onClick?.();
        expect(onChange).toHaveBeenLastCalledWith([]);
    });
});
