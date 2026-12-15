import type { Attribute, Material } from '../../api/types';
import { Input } from '../../components/ui/Input';
import { Select } from '../../components/ui/Select';
import { unitLabel } from '../../lib/units';

export const PRICING_UNIT_OPTIONS = [
    { value: 'per_pcs', label: 'per pcs' },
    { value: 'per_m2', label: 'per m2' },
    { value: 'per_sheet', label: 'per lembar' },
    { value: 'flat', label: 'flat' },
];

export function pricingUnitLabel(unit: string | null | undefined): string {
    return PRICING_UNIT_OPTIONS.find((option) => option.value === unit)?.label ?? '-';
}

export function ProductAttributeOverridesField({
    attributeIds,
    overrides,
    attributes,
    materials,
    sellingUnit,
    fixedRollWidth,
    errors,
    onChange,
    disabled = false,
}: {
    attributeIds: string[];
    overrides: Array<Record<string, unknown>>;
    attributes: Attribute[];
    materials: Material[];
    sellingUnit: string;
    fixedRollWidth?: string | number | null;
    errors: Record<string, string>;
    onChange: (overrides: Array<Record<string, unknown>>) => void;
    disabled?: boolean;
}) {
    const selected = attributeIds
        .map((id) => attributes.find((attribute) => attribute.id === id))
        .filter((attribute): attribute is Attribute => Boolean(attribute));
    const rowFor = (attributeId: string) =>
        overrides.find((row) => String(row.attribute_id) === attributeId);
    const updateRow = (attributeId: string, patch: Record<string, unknown>) => {
        const existing = rowFor(attributeId);

        if (existing) {
            onChange(
                overrides.map((row) =>
                    String(row.attribute_id) === attributeId ? { ...row, ...patch } : row
                )
            );

            return;
        }

        onChange([
            ...overrides,
            {
                attribute_id: attributeId,
                pricing_unit: null,
                material_usage_per_unit: null,
                ...patch,
            },
        ]);
    };
    const warningsFor = (attribute: Attribute) => {
        const row = rowFor(attribute.id);
        const override =
            typeof row?.pricing_unit === 'string' && row.pricing_unit !== ''
                ? row.pricing_unit
                : null;
        const effectivePricingUnit = override ?? attribute.pricing_unit;

        if (disabled || effectivePricingUnit !== 'per_m2') {
            return false;
        }

        if (sellingUnit === 'm2') {
            return false;
        }

        return !(sellingUnit === 'meter_lari' && Number(fixedRollWidth) > 0);
    };

    return (
        <fieldset className="space-y-3">
            <legend className="text-light-muted block text-[10px] font-semibold tracking-wider uppercase dark:text-gray-400">
                Atribut terpilih
            </legend>
            {selected.length === 0 ? (
                <p className="text-light-muted text-xs dark:text-gray-400">
                    Belum ada atribut terpilih.
                </p>
            ) : null}
            {selected.map((attribute) => {
                const index = overrides.findIndex(
                    (row) => String(row.attribute_id) === attribute.id
                );
                const row = index >= 0 ? overrides[index] : undefined;
                const pricingUnit =
                    typeof row?.pricing_unit === 'string' ? row.pricing_unit : '';
                const usageOverride = row?.material_usage_per_unit;
                const usage =
                    typeof usageOverride === 'string' || typeof usageOverride === 'number'
                        ? String(usageOverride)
                        : '';
                const inheritedUsage = attribute.material_usage_per_unit ?? '-';
                const pricingError =
                    index >= 0 ? errors[`attribute_overrides.${index}.pricing_unit`] : undefined;
                const usageError =
                    index >= 0
                        ? errors[`attribute_overrides.${index}.material_usage_per_unit`]
                        : undefined;
                const material = attribute.material_id
                    ? materials.find((item) => item.id === attribute.material_id)
                    : null;
                const usageLabel = material
                    ? `Pemakaian bahan per satuan (${unitLabel(material.unit)})`
                    : 'Pemakaian bahan per satuan';

                return (
                    <div
                        key={attribute.id}
                        className="border-light-border grid gap-3 rounded-xl border p-3 sm:grid-cols-2 dark:border-surface-300"
                    >
                        <p className="text-sm font-medium sm:col-span-2">{attribute.name}</p>
                        <Select
                            label="Satuan harga"
                            value={pricingUnit}
                            error={pricingError}
                            disabled={disabled}
                            onChange={(event) =>
                                updateRow(attribute.id, {
                                    pricing_unit: event.target.value || null,
                                })
                            }
                        >
                            <option value="">
                                Ikuti default ({pricingUnitLabel(attribute.pricing_unit)})
                            </option>
                            {PRICING_UNIT_OPTIONS.map((option) => (
                                <option key={option.value} value={option.value}>
                                    {option.label}
                                </option>
                            ))}
                        </Select>
                        {attribute.material_id ? (
                            <div className="space-y-1.5">
                                <Input
                                    label={usageLabel}
                                    type="number"
                                    min={0}
                                    step="0.0001"
                                    value={usage}
                                    placeholder={inheritedUsage}
                                    error={usageError}
                                    disabled={disabled}
                                    onChange={(event) =>
                                        updateRow(attribute.id, {
                                            material_usage_per_unit:
                                                event.target.value === ''
                                                    ? null
                                                    : event.target.value,
                                        })
                                    }
                                />
                                <span className="text-light-muted inline-flex items-center rounded-full bg-light-surface-2 px-2 py-0.5 text-xs dark:bg-surface-700 dark:text-gray-400">
                                    Bawaan: {inheritedUsage}
                                </span>
                            </div>
                        ) : null}
                        {warningsFor(attribute) ? (
                            <p
                                role="status"
                                aria-live="polite"
                                className="text-xs text-amber-700 sm:col-span-2 dark:text-amber-300"
                            >
                                Atribut per m2 memerlukan satuan jual m2 atau pilih satuan harga lain.
                            </p>
                        ) : null}
                    </div>
                );
            })}
            {errors.attribute_overrides ? (
                <p className="text-xs text-red-600 dark:text-red-400">
                    {errors.attribute_overrides}
                </p>
            ) : null}
        </fieldset>
    );
}
