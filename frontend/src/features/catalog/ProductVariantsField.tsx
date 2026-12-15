import type { Material } from '../../api/types';
import { Button } from '../../components/ui/Button';
import { Checkbox } from '../../components/ui/Checkbox';
import { Input } from '../../components/ui/Input';
import { Select } from '../../components/ui/Select';
import { unitLabel } from '../../lib/units';

export function ProductVariantsField({
    variants,
    materials,
    errors,
    onChange,
    disabled = false,
}: {
    variants: Array<Record<string, unknown>>;
    materials: Material[];
    errors: Record<string, string>;
    onChange: (variants: Array<Record<string, unknown>>) => void;
    disabled?: boolean;
}) {
    const updateRow = (index: number, patch: Record<string, unknown>) => {
        onChange(
            variants.map((row, position) => (position === index ? { ...row, ...patch } : row))
        );
    };

    const removeRow = (index: number) => {
        onChange(variants.filter((_, position) => position !== index));
    };

    const addRow = () => {
        onChange([
            ...variants,
            {
                name: '',
                sku: '',
                price_delta: '0',
                cost_delta: '0',
                material_id: null,
                sort_order: variants.length,
                is_active: true,
            },
        ]);
    };

    return (
        <fieldset className="space-y-3">
            <legend className="text-light-muted block text-[10px] font-semibold tracking-wider uppercase dark:text-gray-400">
                Varian
            </legend>
            {variants.length === 0 ? (
                <p className="text-light-muted text-xs dark:text-gray-400">
                    Belum ada varian.
                </p>
            ) : null}
            {variants.map((row, index) => (
                <div
                    key={typeof row.id === 'string' && row.id !== '' ? row.id : index}
                    className="border-light-border grid gap-3 rounded-xl border p-3 sm:grid-cols-2 dark:border-surface-300"
                >
                    <Input
                        label="Nama varian"
                        value={String(row.name ?? '')}
                        error={errors[`variants.${index}.name`]}
                        disabled={disabled}
                        onChange={(event) => updateRow(index, { name: event.target.value })}
                    />
                    <Input
                        label="SKU varian"
                        value={String(row.sku ?? '')}
                        error={errors[`variants.${index}.sku`]}
                        disabled={disabled}
                        onChange={(event) => updateRow(index, { sku: event.target.value })}
                    />
                    <Input
                        label="Selisih harga (Rp)"
                        type="number"
                        step="0.01"
                        hint="Boleh negatif."
                        value={String(row.price_delta ?? '0')}
                        error={errors[`variants.${index}.price_delta`]}
                        disabled={disabled}
                        onChange={(event) =>
                            updateRow(index, { price_delta: event.target.value })
                        }
                    />
                    <Input
                        label="Selisih biaya (Rp)"
                        type="number"
                        step="0.01"
                        hint="Boleh negatif."
                        value={String(row.cost_delta ?? '0')}
                        error={errors[`variants.${index}.cost_delta`]}
                        disabled={disabled}
                        onChange={(event) =>
                            updateRow(index, { cost_delta: event.target.value })
                        }
                    />
                    <Select
                        label="Bahan varian (opsional)"
                        value={String(row.material_id ?? '')}
                        error={errors[`variants.${index}.material_id`]}
                        disabled={disabled}
                        onChange={(event) =>
                            updateRow(index, {
                                material_id: event.target.value === '' ? null : event.target.value,
                            })
                        }
                    >
                        <option value="">Tanpa bahan</option>
                        {materials.map((material) => (
                            <option key={material.id} value={material.id}>
                                {material.name} ({unitLabel(material.unit)})
                            </option>
                        ))}
                    </Select>
                    <Input
                        label="Urutan"
                        type="number"
                        value={String(row.sort_order ?? 0)}
                        error={errors[`variants.${index}.sort_order`]}
                        disabled={disabled}
                        onChange={(event) =>
                            updateRow(index, { sort_order: event.target.value })
                        }
                    />
                    <div className="flex flex-col gap-2 sm:flex-row sm:items-end sm:justify-between sm:col-span-2">
                        <Checkbox
                            label="Varian aktif"
                            checked={row.is_active === undefined ? true : Boolean(row.is_active)}
                            error={errors[`variants.${index}.is_active`]}
                            disabled={disabled}
                            onChange={(event) =>
                                updateRow(index, { is_active: event.target.checked })
                            }
                        />
                        {disabled ? null : (
                            <Button variant="secondary" onClick={() => removeRow(index)}>
                                Hapus varian
                            </Button>
                        )}
                    </div>
                </div>
            ))}
            {errors.variants ? (
                <p className="text-xs text-red-600 dark:text-red-400">{errors.variants}</p>
            ) : null}
            {disabled ? null : (
                <Button variant="secondary" onClick={addRow}>
                    Tambah varian
                </Button>
            )}
        </fieldset>
    );
}
