import { formatMoney } from '../../lib/money';

export function firstDpMinimum(grandTotal: string, minDpPercent = 70): number {
    return Math.round(Number(grandTotal) * minDpPercent) / 100;
}

export function dpAmountError(amount: string, minimum: number): string | null {
    if (amount === '') {
        return 'Jumlah pembayaran wajib diisi.';
    }

    if (Number(amount) < minimum) {
        return `DP pertama minimal ${formatMoney(minimum)}.`;
    }

    return null;
}

export function cashReceivedError(cashReceived: string, settlementAmount: number): string | null {
    if (cashReceived === '') {
        return 'Uang diterima wajib diisi.';
    }

    if (Number(cashReceived) < settlementAmount) {
        return 'Uang diterima kurang dari jumlah pelunasan.';
    }

    return null;
}

export interface SettlementCashField {
    label: string;
    hint: string;
    readOnly: boolean;
    required: boolean;
    showChange: boolean;
}

export function settlementCashField(method: string, settlementAmount: number): SettlementCashField {
    if (method === 'Cash') {
        return {
            label: 'Uang diterima',
            hint: `Minimal ${formatMoney(settlementAmount)} (jumlah pelunasan).`,
            readOnly: false,
            required: true,
            showChange: true,
        };
    }

    return {
        label: 'Nominal dibayar',
        hint: 'Sesuai jumlah pelunasan.',
        readOnly: true,
        required: false,
        showChange: false,
    };
}

export function settlementCashValue(
    method: string,
    cashReceived: string,
    settlementAmount: number
): string {
    return method === 'Cash' ? cashReceived : String(settlementAmount);
}

export function settlementCashPayload(
    method: string,
    cashReceived: string,
    settlementAmount: number
): number {
    return method === 'Cash' ? Number(cashReceived) : settlementAmount;
}

export function visibleFieldError(
    mode: 'down_payment' | 'settlement',
    method: string,
    mapped: Record<string, string>
): string | undefined {
    if (mode === 'down_payment') {
        return mapped.amount || mapped.cash_received;
    }

    return method === 'Cash' ? mapped.cash_received : undefined;
}
