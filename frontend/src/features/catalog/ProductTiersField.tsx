import { useState } from 'react';

import type { FormValue, FormValues } from '../../components/admin/CrudPage';
import { Button } from '../../components/ui/Button';
import { Input } from '../../components/ui/Input';
import { Select } from '../../components/ui/Select';

export type ProductTierValue = {
    id?: string;
    min_qty: number | string;
    discount_percent?: string;
    tier_basis?: string;
    pricing_mode?: string;
    unit_price?: string;
};

const TIER_BASIS_OPTIONS = [
    { value: 'quantity', label: 'Jumlah' },
    { value: 'charge_units', label: 'Satuan muatan (luas/panjang)' },
];

const PRICING_MODE_OPTIONS = [
    { value: 'percent_discount', label: 'Diskon persen' },
    { value: 'fixed_unit_price', label: 'Harga satuan tetap' },
];

export function ProductTiersField({
    value,
    onChange,
    errors,
    disabled = false,
    defaultTierBasis,
}: {
    value: ProductTierValue[];
    onChange: (value: ProductTierValue[]) => void;
    errors: Record<string, string>;
    disabled?: boolean;
    defaultTierBasis?: string;
}) {
    const [pendingBasis, setPendingBasis] = useState<string | null>(null);
    const storedBasis = value.find(
        (row) => typeof row.tier_basis === 'string' && row.tier_basis !== ''
    )?.tier_basis;
    const basis =
        storedBasis
        ?? pendingBasis
        ?? (typeof defaultTierBasis === 'string' && defaultTierBasis !== ''
            ? defaultTierBasis
            : 'quantity');

    const updateRow = (index: number, patch: Partial<ProductTierValue>) => {
        onChange(value.map((row, position) => (position === index ? { ...row, ...patch } : row)));
    };

    const removeRow = (index: number) => {
        onChange(value.filter((_, position) => position !== index));
    };

    const changeBasis = (nextBasis: string) => {
        setPendingBasis(nextBasis);
        onChange(value.map((row) => ({ ...row, tier_basis: nextBasis })));
    };

    const addRow = () => {
        onChange([
            ...value,
            {
                min_qty: 1,
                discount_percent: '0',
                tier_basis: basis,
                pricing_mode: 'percent_discount',
            },
        ]);
    };

    return (
        <fieldset className="space-y-3">
            <legend className="text-light-muted block text-[10px] font-semibold tracking-wider uppercase dark:text-gray-400">
                Tier Jumlah
            </legend>
            <Select
                label="Dasar tier"
                hint="Berlaku untuk semua tier produk."
                value={basis}
                error={errors.tiers}
                disabled={disabled}
                onChange={(event) => changeBasis(event.target.value)}
            >
                {TIER_BASIS_OPTIONS.map((option) => (
                    <option key={option.value} value={option.value}>
                        {option.label}
                    </option>
                ))}
            </Select>
            {value.length === 0 ? (
                <p className="text-light-muted text-xs dark:text-gray-400">Belum ada tier.</p>
            ) : null}
            {value.map((row, index) => {
                const mode = row.pricing_mode === 'fixed_unit_price'
                    ? 'fixed_unit_price'
                    : 'percent_discount';

                return (
                    <div
                        key={row.id ?? index}
                        className="border-light-border grid gap-3 rounded-xl border p-3 sm:grid-cols-2 dark:border-surface-300"
                    >
                        <Input
                            label="Jumlah minimum"
                            type="number"
                            min={1}
                            max={100000}
                            value={String(row.min_qty)}
                            error={errors[`tiers.${index}.min_qty`]}
                            disabled={disabled}
                            onChange={(event) => updateRow(index, { min_qty: event.target.value })}
                        />
                        <Select
                            label="Mode harga"
                            value={mode}
                            error={errors[`tiers.${index}.pricing_mode`]}
                            disabled={disabled}
                            onChange={(event) =>
                                updateRow(index, { pricing_mode: event.target.value })
                            }
                        >
                            {PRICING_MODE_OPTIONS.map((option) => (
                                <option key={option.value} value={option.value}>
                                    {option.label}
                                </option>
                            ))}
                        </Select>
                        {mode === 'fixed_unit_price' ? (
                            <Input
                                label="Harga satuan (Rp)"
                                type="number"
                                min={0}
                                max={9999999999.99}
                                step="0.01"
                                hint="Harga jual per satuan pada tier ini."
                                value={String(row.unit_price ?? '')}
                                error={errors[`tiers.${index}.unit_price`]}
                                disabled={disabled}
                                onChange={(event) =>
                                    updateRow(index, { unit_price: event.target.value })
                                }
                            />
                        ) : (
                            <Input
                                label="Diskon (%)"
                                type="number"
                                min={0}
                                max={100}
                                hint="Persentase 0–100"
                                value={String(row.discount_percent ?? '0')}
                                error={errors[`tiers.${index}.discount_percent`]}
                                disabled={disabled}
                                onChange={(event) =>
                                    updateRow(index, { discount_percent: event.target.value })
                                }
                            />
                        )}
                        <div className="flex items-end justify-end">
                            {disabled ? null : (
                                <Button variant="secondary" onClick={() => removeRow(index)}>
                                    Hapus tier
                                </Button>
                            )}
                        </div>
                    </div>
                );
            })}
            {disabled ? null : (
                <Button variant="secondary" onClick={addRow}>
                    Tambah tier
                </Button>
            )}
        </fieldset>
    );
}

function nullableNumber(value: FormValue | undefined): number | null {
    if (value === undefined || value === null || value === '') {
        return null;
    }

    const numeric = Number(value);

    return Number.isFinite(numeric) ? numeric : null;
}

function stringOrDefault(value: FormValue | undefined, fallback: string): string {
    if (value === undefined || value === null || value === '') {
        return fallback;
    }

    return String(value);
}

function integerOrDefault(value: FormValue | undefined, fallback: number): number {
    if (value === undefined || value === null || value === '') {
        return fallback;
    }

    const numeric = Number(value);

    return Number.isFinite(numeric) ? numeric : fallback;
}

function numericString(value: unknown): string {
    const numeric = Number(value ?? 0);

    return String(Number.isFinite(numeric) ? numeric : 0);
}

export function productPayload(values: FormValues): Record<string, unknown> {
    const rows = Array.isArray(values.tiers) ? (values.tiers as ProductTierValue[]) : [];
    const overrides = Array.isArray(values.attribute_overrides)
        ? (values.attribute_overrides as Array<Record<string, unknown>>)
        : [];
    const yields = Array.isArray(values.material_yields)
        ? (values.material_yields as Array<Record<string, unknown>>)
        : [];
    const bomItems = Array.isArray(values.bom_items)
        ? (values.bom_items as Array<Record<string, unknown>>)
        : [];
    const variants = Array.isArray(values.variants)
        ? (values.variants as Array<Record<string, unknown>>)
        : [];
    const requiredTypeIds = Array.isArray(values.required_attribute_type_ids)
        ? (values.required_attribute_type_ids as string[])
        : [];

    return {
        name: values.name,
        product_category_id: values.product_category_id,
        selling_unit: values.selling_unit,
        price: String(values.price ?? '0.00'),
        cost: String(values.cost ?? '0.00'),
        sku: typeof values.sku === 'string' && values.sku.trim() !== '' ? values.sku.trim() : null,
        estimated_lead_hours: nullableNumber(values.estimated_lead_hours),
        fixed_roll_width: nullableNumber(values.fixed_roll_width),
        min_charge_unit: nullableNumber(values.min_charge_unit),
        min_charge_mode: stringOrDefault(values.min_charge_mode, 'total'),
        min_charge_amount: stringOrDefault(values.min_charge_amount, '0.00'),
        setup_fee: stringOrDefault(values.setup_fee, '0.00'),
        setup_cost: stringOrDefault(values.setup_cost, '0.00'),
        supports_double_sided: Boolean(values.supports_double_sided),
        double_sided_price_multiplier: stringOrDefault(
            values.double_sided_price_multiplier,
            '1.0000'
        ),
        supports_pages: Boolean(values.supports_pages),
        default_pages: integerOrDefault(values.default_pages, 1),
        pages_per_sheet: integerOrDefault(values.pages_per_sheet, 1),
        is_active: Boolean(values.is_active),
        requires_material: Boolean(values.requires_material),
        requires_design: Boolean(values.requires_design),
        uses_attributes: Boolean(values.uses_attributes),
        material_ids: Array.isArray(values.material_ids) ? values.material_ids : [],
        attribute_type_ids: Array.isArray(values.attribute_type_ids) ? values.attribute_type_ids : [],
        required_attribute_type_ids: requiredTypeIds,
        attribute_ids: Array.isArray(values.attribute_ids) ? values.attribute_ids : [],
        attribute_overrides: overrides.map((row) => ({
            attribute_id: String(row.attribute_id),
            pricing_unit:
                typeof row.pricing_unit === 'string' && row.pricing_unit !== ''
                    ? row.pricing_unit
                    : null,
            material_usage_per_unit:
                row.material_usage_per_unit === ''
                || row.material_usage_per_unit === undefined
                || row.material_usage_per_unit === null
                    ? null
                    : Number(row.material_usage_per_unit),
        })),
        material_yields: yields.map((row) => ({
            material_id: String(row.material_id),
            yield_quantity:
                row.yield_quantity === '' || row.yield_quantity === undefined
                    ? 1
                    : Number(row.yield_quantity),
        })),
        bom_items: bomItems.map((row) => ({
            material_id: String(row.material_id ?? ''),
            usage_per_unit: Number(row.usage_per_unit ?? 0),
            usage_basis:
                typeof row.usage_basis === 'string' && row.usage_basis !== ''
                    ? row.usage_basis
                    : 'per_unit',
            include_price: Boolean(row.include_price),
        })),
        variants: variants.map((row) => {
            const id = typeof row.id === 'string' && row.id !== '' ? row.id : null;
            const sku =
                typeof row.sku === 'string' && row.sku.trim() !== '' ? row.sku.trim() : null;
            const materialId =
                typeof row.material_id === 'string' && row.material_id !== ''
                    ? row.material_id
                    : null;
            const sortOrder = Number(row.sort_order ?? 0);

            return {
                ...(id ? { id } : {}),
                name: String(row.name ?? ''),
                sku,
                price_delta: numericString(row.price_delta),
                cost_delta: numericString(row.cost_delta),
                material_id: materialId,
                sort_order: Number.isFinite(sortOrder) ? sortOrder : 0,
                is_active: Boolean(row.is_active),
            };
        }),
        tiers: rows.map((row) => {
            const hasNewFields =
                row.tier_basis !== undefined
                || row.pricing_mode !== undefined
                || row.unit_price !== undefined;
            const mode = row.pricing_mode === 'fixed_unit_price'
                ? 'fixed_unit_price'
                : 'percent_discount';
            const tier: Record<string, unknown> = {
                ...(row.id ? { id: String(row.id) } : {}),
                min_qty: Number(row.min_qty),
                discount_percent:
                    mode === 'fixed_unit_price' ? null : String(row.discount_percent ?? '0'),
            };

            if (hasNewFields) {
                tier.tier_basis =
                    typeof row.tier_basis === 'string' && row.tier_basis !== ''
                        ? row.tier_basis
                        : 'quantity';
                tier.pricing_mode = mode;
                tier.unit_price =
                    mode === 'fixed_unit_price'
                    && row.unit_price !== undefined
                    && row.unit_price !== null
                    && String(row.unit_price) !== ''
                        ? String(row.unit_price)
                        : null;
            }

            return tier;
        }),
    };
}
