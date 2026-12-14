import type { Material } from '../../api/types';
import { Input } from '../../components/ui/Input';
import { unitLabel } from '../../lib/units';

export function ProductMaterialYieldField({
    materialIds,
    yields,
    materials,
    errors,
    onChange,
    disabled = false,
}: {
    materialIds: string[];
    yields: Array<Record<string, unknown>>;
    materials: Material[];
    errors: Record<string, string>;
    onChange: (yields: Array<Record<string, unknown>>) => void;
    disabled?: boolean;
}) {
    const selected = materialIds
        .map((id) => materials.find((material) => material.id === id))
        .filter((material): material is Material => Boolean(material));
    const yieldFor = (materialId: string) =>
        yields.find((row) => String(row.material_id) === materialId)?.yield_quantity;
    const updateRow = (materialId: string, yieldQuantity: string) => {
        const existing = yields.find((row) => String(row.material_id) === materialId);

        if (existing) {
            onChange(
                yields.map((row) =>
                    String(row.material_id) === materialId
                        ? { ...row, yield_quantity: yieldQuantity }
                        : row
                )
            );

            return;
        }

        onChange([...yields, { material_id: materialId, yield_quantity: yieldQuantity }]);
    };

    return (
        <fieldset className="space-y-3">
            <legend className="text-light-muted block text-[10px] font-semibold tracking-wider uppercase dark:text-gray-400">
                Hasil bahan
            </legend>
            {selected.length === 0 ? (
                <p className="text-light-muted text-xs dark:text-gray-400">
                    Belum ada bahan terpilih.
                </p>
            ) : null}
            {selected.map((material) => {
                const yieldQuantity = yieldFor(material.id);
                const index = yields.findIndex(
                    (row) => String(row.material_id) === material.id
                );
                const error =
                    (index >= 0
                        ? errors[`material_yields.${index}.yield_quantity`]
                        : undefined) ?? errors[`material_yields.${material.id}`];

                return (
                    <div
                        key={material.id}
                        className="border-light-border grid gap-3 rounded-xl border p-3 sm:grid-cols-2 dark:border-surface-300"
                    >
                        <p className="text-sm font-medium sm:col-span-2">{material.name}</p>
                        <Input
                            label={`Hasil per bahan (${unitLabel(material.unit)})`}
                            hint="Jumlah produk dari 1 satuan bahan"
                            type="number"
                            min={0.0001}
                            step="0.0001"
                            value={yieldQuantity === undefined ? '1' : String(yieldQuantity)}
                            error={error}
                            disabled={disabled}
                            onChange={(event) => updateRow(material.id, event.target.value)}
                        />
                    </div>
                );
            })}
        </fieldset>
    );
}
