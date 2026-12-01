import { formatMoney } from '../../lib/money';

export function firstDpMinimum(grandTotal: string): number {
    return Math.round(Number(grandTotal) * 70) / 100;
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
