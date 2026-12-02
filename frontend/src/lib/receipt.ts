import type { Invoice, Order, Payment } from '../api/types';
import { paymentMethodLabel } from './labels';
import { formatMoney, formatQuantity } from './money';

export function receiptTotals(invoice: Invoice): {
    hargaJual: string;
    diskon: string;
    total: string;
    dp: string;
    sisa: string;
} {
    return {
        hargaJual: formatMoney(Number(invoice.grand_total) + Number(invoice.discount)),
        diskon: formatMoney(invoice.discount),
        total: formatMoney(invoice.grand_total),
        dp: formatMoney(invoice.dp_amount),
        sisa: formatMoney(invoice.accounts_receivable),
    };
}

export function downPaymentLabel(invoice: Invoice): string {
    const payments = (invoice.payments ?? []).filter((payment) => payment.type === 'down_payment');
    const first = payments[0];

    if (first && payments.every((payment) => payment.payment_method === first.payment_method)) {
        return `DP (${paymentMethodLabel(first.payment_method)})`;
    }

    return 'DP';
}

export function sortedPayments(invoice: Invoice): Payment[] {
    return [...(invoice.payments ?? [])].sort(
        (a, b) => a.created_at.localeCompare(b.created_at) || a.id.localeCompare(b.id)
    );
}

export function latestPayment(invoice: Invoice): Payment | null {
    const payments = sortedPayments(invoice);

    return payments.length === 0 ? null : payments[payments.length - 1];
}

export function tenderedAndChange(invoice: Invoice): {
    label: string;
    amount: string;
    change: string | null;
} | null {
    const payment = latestPayment(invoice);

    if (!payment) {
        return null;
    }

    if (payment.payment_method === 'Cash') {
        return {
            label: 'Tunai',
            amount: formatMoney(payment.cash_received ?? payment.amount),
            change: formatMoney(payment.change_amount ?? '0.00'),
        };
    }

    return {
        label: paymentMethodLabel(payment.payment_method),
        amount: formatMoney(payment.amount),
        change: null,
    };
}

export function itemDimensionLabel(order: Order): string {
    const hasWidth = typeof order.width === 'string' && order.width.trim() !== '';
    const hasLength = typeof order.length === 'string' && order.length.trim() !== '';

    if (hasWidth && hasLength) {
        return `${formatQuantity(order.width)} x ${formatQuantity(order.length)} m`;
    }

    return `${formatQuantity(order.area)} m2`;
}

export function receiptStatusLabel(status: number): string {
    const labels: Record<number, string> = {
        0: 'BELUM DIBAYAR',
        1: 'DP',
        2: 'LUNAS',
        3: 'DIBATALKAN',
    };

    return labels[status] ?? 'BELUM DIBAYAR';
}
