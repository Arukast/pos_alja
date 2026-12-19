import type { WasteByUnit } from '../api/types';
import { formatQuantity } from './money';

const units = [
    ['m2', 'm²'],
    ['pcs', 'pcs'],
    ['lembar', 'lembar'],
    ['roll', 'roll'],
    ['kg', 'kg'],
    ['liter', 'liter'],
    ['batang', 'batang'],
] as const;

const productUnits = [
    ['m2', 'm²'],
    ['meter_lari', 'meter lari'],
    ['pcs', 'pcs'],
    ['lembar', 'lembar'],
    ['roll', 'roll'],
    ['kg', 'kg'],
    ['liter', 'liter'],
    ['batang', 'batang'],
] as const;

const purchaseUnits = [
    ...units,
    ['rim', 'rim'],
    ['box', 'box'],
    ['pack', 'pack'],
] as const;

const unitLabels: Record<string, string> = Object.fromEntries(productUnits);
const purchaseUnitLabels: Record<string, string> = Object.fromEntries(purchaseUnits);

export const unitOptions = units.map(([value, label]) => ({ value, label }));
export const purchaseUnitOptions = purchaseUnits.map(([value, label]) => ({ value, label }));

export const productSellingUnitOptions = productUnits.map(([value, label]) => ({ value, label }));

export function unitLabel(unit: string | null | undefined): string {
    return unit && Object.hasOwn(unitLabels, unit) ? unitLabels[unit] : 'pcs';
}

export function purchaseUnitLabel(unit: string | null | undefined): string {
    return unit && Object.hasOwn(purchaseUnitLabels, unit) ? purchaseUnitLabels[unit] : 'pcs';
}

export function quantityWithUnit(
    value: string | number | null | undefined,
    unit: string | null | undefined,
): string {
    const quantity = formatQuantity(value);

    return quantity === '-' ? '-' : `${quantity} ${unitLabel(unit)}`;
}

export function sumQuantities(
    values: ReadonlyArray<string | number | null | undefined>,
): string {
    let total = 0n;

    for (const value of values) {
        if (value === null || value === undefined) {
            continue;
        }
        const text = typeof value === 'number' ? (Number.isFinite(value) ? String(value) : '') : value.trim();
        const match = /^([+-]?)(?:(\d+)(?:\.(\d*))?|\.(\d+))$/.exec(text);
        if (!match) {
            continue;
        }
        const negative = match[1] === '-';
        const intPart = match[2] ?? '0';
        const fracPart = match[3] ?? match[4] ?? '';
        let hundredths = BigInt(intPart) * 100n + BigInt((fracPart + '00').slice(0, 2));
        if ((fracPart[2] ?? '0') >= '5') {
            hundredths += 1n;
        }
        total += negative ? -hundredths : hundredths;
    }

    const negative = total < 0n;
    const absolute = negative ? -total : total;
    const whole = absolute / 100n;
    const fraction = (absolute % 100n).toString().padStart(2, '0');
    return `${negative ? '-' : ''}${whole.toString()}.${fraction}`;
}

export function ledgerQuantity(
    value: string | number | null | undefined,
    unit: string | null | undefined,
): string {
    return formatQuantity(value) === '0' ? '-' : quantityWithUnit(value, unit);
}

export function wasteByUnitLabel(entries: WasteByUnit[]): string {
    return entries.map((entry) => quantityWithUnit(entry.quantity, entry.unit)).join(' · ') || '-';
}
