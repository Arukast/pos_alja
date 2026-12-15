import { type ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import type { Attribute, Material } from '../../api/types';

type InputProps = {
    label?: string;
    value?: string;
    placeholder?: string;
    error?: string;
    disabled?: boolean;
    type?: string;
    min?: number;
    step?: string;
    onChange?: (event: { target: { value: string } }) => void;
    [key: string]: unknown;
};

type SelectProps = {
    label?: string;
    value?: string;
    error?: string;
    disabled?: boolean;
    onChange?: (event: { target: { value: string } }) => void;
    children?: ReactNode;
    [key: string]: unknown;
};

const inputProps: InputProps[] = [];
const selectProps: SelectProps[] = [];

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
    beforeEach(() => {
        inputProps.length = 0;
        selectProps.length = 0;
    });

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
        expect(html).toContain('placeholder="0.0200"');
        expect(html).toContain('Bawaan: 0.0200');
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

    it('test_inherited_value_is_a_placeholder_and_badge', () => {
        const inheritedAttribute: Attribute = {
            ...attribute,
            material_usage_per_unit: '2.0000',
        };
        const html = renderToStaticMarkup(
            <ProductAttributeOverridesField
                attributeIds={['a1']}
                overrides={[]}
                attributes={[inheritedAttribute]}
                materials={[material]}
                sellingUnit="pcs"
                errors={{}}
                onChange={vi.fn()}
            />
        );
        const usageInput = inputProps.find(
            (props) => props.label === 'Pemakaian bahan per satuan (liter)'
        );

        expect(usageInput?.value).toBe('');
        expect(usageInput?.placeholder).toBe('2.0000');
        expect(html).toContain('Bawaan: 2.0000');
    });

    it('test_clearing_override_emits_null', () => {
        const onChange = vi.fn();
        renderToStaticMarkup(
            <ProductAttributeOverridesField
                attributeIds={['a1']}
                overrides={[
                    {
                        attribute_id: 'a1',
                        pricing_unit: 'per_pcs',
                        material_usage_per_unit: '0.5',
                    },
                ]}
                attributes={[attribute]}
                materials={[material]}
                sellingUnit="pcs"
                errors={{}}
                onChange={onChange}
            />
        );
        const usageInput = inputProps.find(
            (props) => props.label === 'Pemakaian bahan per satuan (liter)'
        );

        expect(usageInput?.value).toBe('0.5');
        usageInput?.onChange?.({ target: { value: '' } });

        expect(onChange).toHaveBeenCalledWith([
            {
                attribute_id: 'a1',
                pricing_unit: 'per_pcs',
                material_usage_per_unit: null,
            },
        ]);
    });

    it('test_meter_lari_per_m2_warning_depends_on_positive_fixed_roll_width', () => {
        const warns = renderToStaticMarkup(
            <ProductAttributeOverridesField
                attributeIds={['a1']}
                overrides={[]}
                attributes={[attribute]}
                materials={[material]}
                sellingUnit="meter_lari"
                fixedRollWidth={0}
                errors={{}}
                onChange={vi.fn()}
            />
        );
        expect(warns).toContain('Atribut per m2 memerlukan');

        const warnsWithoutProp = renderToStaticMarkup(
            <ProductAttributeOverridesField
                attributeIds={['a1']}
                overrides={[]}
                attributes={[attribute]}
                materials={[material]}
                sellingUnit="meter_lari"
                errors={{}}
                onChange={vi.fn()}
            />
        );
        expect(warnsWithoutProp).toContain('Atribut per m2 memerlukan');

        const meterLariWithRoll = renderToStaticMarkup(
            <ProductAttributeOverridesField
                attributeIds={['a1']}
                overrides={[]}
                attributes={[attribute]}
                materials={[material]}
                sellingUnit="meter_lari"
                fixedRollWidth="0.6"
                errors={{}}
                onChange={vi.fn()}
            />
        );
        expect(meterLariWithRoll).not.toContain('Atribut per m2 memerlukan');

        const m2 = renderToStaticMarkup(
            <ProductAttributeOverridesField
                attributeIds={['a1']}
                overrides={[]}
                attributes={[attribute]}
                materials={[material]}
                sellingUnit="m2"
                errors={{}}
                onChange={vi.fn()}
            />
        );
        expect(m2).not.toContain('Atribut per m2 memerlukan');
    });

    it('test_override_errors_render_on_the_right_row', () => {
        const secondAttribute: Attribute = {
            ...attribute,
            id: 'a2',
            name: 'Spot UV',
        };
        renderToStaticMarkup(
            <ProductAttributeOverridesField
                attributeIds={['a1', 'a2']}
                overrides={[
                    { attribute_id: 'a1', pricing_unit: null, material_usage_per_unit: null },
                    { attribute_id: 'a2', pricing_unit: null, material_usage_per_unit: null },
                ]}
                attributes={[attribute, secondAttribute]}
                materials={[material]}
                sellingUnit="pcs"
                errors={{
                    'attribute_overrides.1.material_usage_per_unit': 'Pemakaian bahan wajib diisi.',
                    'attribute_overrides.1.pricing_unit': 'Satuan harga tidak valid.',
                }}
                onChange={vi.fn()}
            />
        );

        expect(inputProps[0]?.error).toBeUndefined();
        expect(inputProps[1]?.error).toBe('Pemakaian bahan wajib diisi.');
        expect(selectProps[0]?.error).toBeUndefined();
        expect(selectProps[1]?.error).toBe('Satuan harga tidak valid.');
    });
});
