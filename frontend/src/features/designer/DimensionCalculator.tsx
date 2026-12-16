import { Input } from '../../components/ui/Input';
import { Select } from '../../components/ui/Select';
import type { DimensionUnit } from './attributeQuantities';
import { dimensionDisplay } from './attributeQuantities';
import { AreaBadge } from './AreaBadge';

export interface DimensionCalculatorArea {
    value: string | number | null;
    source: 'server' | 'local';
}

/**
 * Presentational dimension calculator. `width`/`length` are stored metres;
 * `onWidthChange`/`onLengthChange` emit the typed number in the active unit
 * and the page converts it to metres via `dimensionToMeters`.
 */
export function DimensionCalculator({
    needsWidth,
    needsLength,
    isMeterLari,
    unit,
    onUnitChange,
    width,
    length,
    onWidthChange,
    onLengthChange,
    widthError,
    lengthError,
    quantity,
    onQuantityChange,
    rollWidth,
    area,
}: {
    needsWidth: boolean;
    needsLength: boolean;
    isMeterLari: boolean;
    unit: DimensionUnit;
    onUnitChange: (unit: DimensionUnit) => void;
    width: number;
    length: number;
    onWidthChange: (value: number) => void;
    onLengthChange: (value: number) => void;
    widthError?: string;
    lengthError?: string;
    quantity: number;
    onQuantityChange: (quantity: number) => void;
    rollWidth?: string | null;
    area: DimensionCalculatorArea | null;
}) {
    const quantityInput = (
        <Input
            label="Jml"
            type="number"
            min="1"
            value={quantity}
            onChange={(event) => onQuantityChange(Number(event.target.value))}
        />
    );

    if (!needsWidth && !needsLength) {
        return quantityInput;
    }

    const rollWidthValue = Number(rollWidth);
    const rollDisplay = rollWidth && Number.isFinite(rollWidthValue)
        ? `${rollWidthValue} m`
        : rollWidth || null;

    return (
        <div className="space-y-3 sm:col-span-2">
            <Select
                label="Satuan dimensi"
                value={unit}
                onChange={(event) => onUnitChange(event.target.value === 'cm' ? 'cm' : 'm')}
            >
                <option value="m">m</option>
                <option value="cm">cm</option>
            </Select>
            <div className="flex flex-col gap-3 sm:flex-row sm:items-start">
                {needsLength ? (
                    <div className="min-w-0 flex-1">
                        <Input
                            label={`Panjang (${unit})`}
                            type="number"
                            min="0"
                            step={unit === 'cm' ? '0.1' : '0.001'}
                            value={dimensionDisplay(length, unit)}
                            error={lengthError}
                            onChange={(event) => onLengthChange(Number(event.target.value))}
                        />
                    </div>
                ) : null}
                {needsLength && needsWidth ? (
                    <span aria-hidden="true" className="hidden shrink-0 self-start pt-7 text-on-surface-variant sm:block">
                        ×
                    </span>
                ) : null}
                {needsWidth ? (
                    <div className="min-w-0 flex-1">
                        <Input
                            label={`Lebar (${unit})`}
                            type="number"
                            min="0"
                            step={unit === 'cm' ? '0.1' : '0.001'}
                            value={dimensionDisplay(width, unit)}
                            error={widthError}
                            onChange={(event) => onWidthChange(Number(event.target.value))}
                        />
                    </div>
                ) : null}
                {isMeterLari && rollDisplay ? (
                    <div className="min-w-0 flex-1">
                        <Input label="Lebar roll" value={rollDisplay} readOnly />
                    </div>
                ) : null}
                {needsWidth ? (
                    <span aria-hidden="true" className="hidden shrink-0 self-start pt-7 text-on-surface-variant sm:block">
                        ×
                    </span>
                ) : null}
                <div className="min-w-0 flex-1">{quantityInput}</div>
                {area !== null ? (
                    <div className="flex shrink-0 items-end sm:self-end sm:pb-1">
                        <AreaBadge value={area.value} source={area.source} />
                    </div>
                ) : null}
            </div>
        </div>
    );
}
