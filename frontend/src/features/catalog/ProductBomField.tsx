import type { Material } from '../../api/types';
import { Button } from '../../components/ui/Button';
import { Checkbox } from '../../components/ui/Checkbox';
import { Input } from '../../components/ui/Input';
import { Select } from '../../components/ui/Select';
import { unitLabel } from '../../lib/units';

const USAGE_BASIS_OPTIONS = [
    { value: 'per_unit', label: 'Per satuan produk' },
    { value: 'per_page', label: 'Per halaman' },
    { value: 'per_sheet', label: 'Per lembar' },
    { value: 'flat', label: 'Flat per baris' },
];

export function ProductBomField({
    items,
    materials,
    errors,
    onChange,
    disabled = false,
}: {
    items: Array<Record<string, unknown>>;
    materials: Material[];
    errors: Record<string, string>;
    onChange: (items: Array<Record<string, unknown>>) => void;
    disabled?: boolean;
}) {
    const updateRow = (index: number, patch: Record<string, unknown>) => {
        onChange(
            items.map((row, position) => (position === index ? { ...row, ...patch } : row))
        );
    };

    const removeRow = (index: number) => {
        onChange(items.filter((_, position) => position !== index));
    };

    const addRow = () => {
        onChange([
            ...items,
            {
                material_id: '',
                usage_per_unit: '1',
                usage_basis: 'per_unit',
                include_price: false,
            },
        ]);
    };

    return (
        <fieldset className="space-y-3">
            <legend className="text-light-muted block text-[10px] font-semibold tracking-wider uppercase dark:text-gray-400">
                Bahan BOM
            </legend>
            {items.length === 0 ? (
                <p className="text-light-muted text-xs dark:text-gray-400">
                    Belum ada bahan BOM.
                </p>
            ) : null}
            {items.map((row, index) => (
                <div
                    key={`${String(row.material_id ?? '')}-${index}`}
                    className="border-light-border grid gap-3 rounded-xl border p-3 sm:grid-cols-2 dark:border-surface-300"
                >
                    <Select
                        label="Bahan"
                        value={String(row.material_id ?? '')}
                        error={errors[`bom_items.${index}.material_id`]}
                        disabled={disabled}
                        onChange={(event) =>
                            updateRow(index, { material_id: event.target.value })
                        }
                    >
                        <option value="">Pilih bahan</option>
                        {materials.map((material) => (
                            <option key={material.id} value={material.id}>
                                {material.name} ({unitLabel(material.unit)})
                            </option>
                        ))}
                    </Select>
                    <Input
                        label="Pemakaian per satuan"
                        type="number"
                        min={0.0001}
                        max={99999999.9999}
                        step="0.0001"
                        hint="Jumlah bahan yang dipakai untuk setiap unit."
                        value={
                            row.usage_per_unit === undefined || row.usage_per_unit === null
                                ? '1'
                                : String(row.usage_per_unit)
                        }
                        error={errors[`bom_items.${index}.usage_per_unit`]}
                        disabled={disabled}
                        onChange={(event) =>
                            updateRow(index, { usage_per_unit: event.target.value })
                        }
                    />
                    <Select
                        label="Basis pemakaian"
                        value={
                            typeof row.usage_basis === 'string' && row.usage_basis !== ''
                                ? row.usage_basis
                                : 'per_unit'
                        }
                        error={errors[`bom_items.${index}.usage_basis`]}
                        disabled={disabled}
                        onChange={(event) =>
                            updateRow(index, { usage_basis: event.target.value })
                        }
                    >
                        {USAGE_BASIS_OPTIONS.map((option) => (
                            <option key={option.value} value={option.value}>
                                {option.label}
                            </option>
                        ))}
                    </Select>
                    <div className="flex flex-col gap-2 sm:flex-row sm:items-end sm:justify-between">
                        <Checkbox
                            label="Masukkan ke harga jual"
                            checked={Boolean(row.include_price)}
                            error={errors[`bom_items.${index}.include_price`]}
                            disabled={disabled}
                            onChange={(event) =>
                                updateRow(index, { include_price: event.target.checked })
                            }
                        />
                        {disabled ? null : (
                            <Button variant="secondary" onClick={() => removeRow(index)}>
                                Hapus bahan
                            </Button>
                        )}
                    </div>
                </div>
            ))}
            {errors.bom_items ? (
                <p className="text-xs text-red-600 dark:text-red-400">{errors.bom_items}</p>
            ) : null}
            {disabled ? null : (
                <Button variant="secondary" onClick={addRow}>
                    Tambah bahan
                </Button>
            )}
        </fieldset>
    );
}
