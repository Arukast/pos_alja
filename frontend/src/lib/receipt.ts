import type { Invoice, Order, Payment } from '../api/types';
import { formatDateTime } from './dates';
import { paymentMethodLabel, priorityLabel } from './labels';
import { formatMoney, formatQuantity } from './money';

function priorityFeeLabel(invoice: Invoice): string | null {
    const fee = Number(invoice.priority_fee);

    if (!Number.isFinite(fee) || fee <= 0) {
        return null;
    }

    const level = priorityLabel(invoice.priority);

    if (invoice.priority_fee_type === 'flat') {
        return `Biaya prioritas (${level})`;
    }

    const value = Number(invoice.priority_fee_value);

    return `Biaya prioritas (${level} ${Number.isFinite(value) ? String(value) : invoice.priority_fee_value}%)`;
}

export function receiptTotals(invoice: Invoice): {
    hargaJual: string;
    diskon: string;
    total: string;
    dp: string;
    sisa: string;
    priorityFee: string | null;
    priorityLabel: string | null;
} {
    const priorityFee = Number(invoice.priority_fee ?? 0);
    const rawDeliveryFee = Number(invoice.delivery_fee ?? 0);
    const deliveryFee = Number.isFinite(rawDeliveryFee) ? rawDeliveryFee : 0;

    return {
        hargaJual: formatMoney(
            Number(invoice.grand_total) + Number(invoice.discount) - priorityFee - deliveryFee
        ),
        diskon: formatMoney(invoice.discount),
        total: formatMoney(invoice.grand_total),
        dp: formatMoney(invoice.dp_amount),
        sisa: formatMoney(invoice.accounts_receivable),
        priorityFee: priorityFee > 0 ? formatMoney(priorityFee) : null,
        priorityLabel: priorityFeeLabel(invoice),
    };
}

export function deliveryFeeRow(invoice: Invoice): { label: string; amount: string } | null {
    const fee = Number(invoice.delivery_fee ?? 0);

    return Number.isFinite(fee) && fee > 0
        ? { label: 'Biaya kirim', amount: formatMoney(fee) }
        : null;
}

export function downPaymentLabel(invoice: Invoice): string {
    const payments = (invoice.payments ?? []).filter((payment) => payment.type === 'down_payment');
    const first = payments[0];

    if (first && payments.every((payment) => payment.payment_method === first.payment_method)) {
        return `DP (${paymentMethodLabel(first.payment_method)})`;
    }

    return 'DP';
}

export function cancellationSummary(invoice: Invoice): string[] {
    const lines: string[] = [];
    const forfeited = Number(invoice.forfeited_amount ?? 0);

    if (Number.isFinite(forfeited) && forfeited > 0) {
        lines.push(`DP Hangus: ${formatMoney(forfeited)}`);
    }

    const refunded = Number(invoice.refunded_amount ?? 0);

    if (Number.isFinite(refunded) && refunded > 0) {
        lines.push(`Pengembalian Dana (${paymentMethodLabel(latestRefundMethod(invoice))}): ${formatMoney(refunded)}`);
    }

    return lines;
}

function latestRefundMethod(invoice: Invoice): string {
    const refunds = [...(invoice.refunds ?? [])].sort(
        (a, b) => a.refunded_at.localeCompare(b.refunded_at) || a.id.localeCompare(b.id)
    );
    const latestRefund = refunds[refunds.length - 1];

    if (latestRefund?.refund_method) {
        return latestRefund.refund_method;
    }

    const payment = latestPayment(invoice);

    return payment?.payment_method ?? 'Cash';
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

function positiveDimension(value: string | number | null | undefined): number | null {
    if (value === null || value === undefined) {
        return null;
    }

    if (typeof value === 'string' && value.trim() === '') {
        return null;
    }

    const numeric = typeof value === 'number' ? value : Number(value);

    return Number.isFinite(numeric) && numeric > 0 ? numeric : null;
}

function dimensionParts(order: Order): { width: number | null; length: number | null; area: number | null } {
    const width = positiveDimension(order.width);
    const length = positiveDimension(order.length);

    return {
        width,
        length,
        area: width !== null && length !== null ? null : positiveDimension(order.area),
    };
}

export function compactDimensionLabel(order: Order): string {
    const { width, length, area } = dimensionParts(order);

    if (width !== null && length !== null) {
        return `${formatQuantity(width)} x ${formatQuantity(length)} m`;
    }

    return area !== null ? `${formatQuantity(area)} m2` : '';
}

export function modalDimensionLabel(order: Order): string {
    const { width, length, area } = dimensionParts(order);

    if (width !== null && length !== null) {
        return `Lebar ${formatQuantity(width)} m x Panjang ${formatQuantity(length)} m`;
    }

    return area !== null ? `Luas ${formatQuantity(area)} m2` : '';
}

export const BASE_PRICE_LABEL = 'Harga dasar (produk + bahan)';

export function basePriceRow(order: Order): { label: string; amount: string } | null {
    const breakdown = order.pricing_breakdown;

    if (! breakdown) {
        return null;
    }

    const hasV2Base = Number(breakdown.setup_fee ?? 0) > 0 || Number(breakdown.bom_sell ?? 0) > 0;

    if (breakdown.attributes.length === 0 && !hasV2Base) {
        return null;
    }

    return { label: BASE_PRICE_LABEL, amount: formatMoney(breakdown.base_amount) };
}

export function attributePriceRows(order: Order): Array<{ label: string; amount: string }> {
    const breakdown = order.pricing_breakdown;

    if (! breakdown || breakdown.attributes.length === 0) {
        return [];
    }

    return breakdown.attributes.map((entry) => ({
        label: attributePriceLabel(entry),
        amount: formatMoney(entry.amount),
    }));
}

function attributePriceLabel(entry: NonNullable<Order['pricing_breakdown']>['attributes'][number]): string {
    const count = entry.quantity;
    const suffix = (unit: string) => (count > 1 ? ` x ${formatQuantity(count)} ${unit}` : '');

    switch (entry.pricing_unit) {
        case 'per_pcs':
            return `${entry.name}${suffix('pcs')}`;
        case 'per_sheet':
            return `${entry.name}${suffix('lembar')}`;
        case 'per_m2':
            return entry.multiplier === undefined
                ? entry.name
                : `${entry.name} (${formatQuantity(entry.multiplier)} m2)`;
        case 'flat':
            return entry.name;
        default:
            return count > 1 ? `${entry.name} x ${formatQuantity(count)}` : entry.name;
    }
}

export function designFeeRow(order: Order): { label: string; amount: string } | null {
    const fee = Number(order.pricing_breakdown?.design_fee ?? 0);

    return Number.isFinite(fee) && fee > 0
        ? { label: 'Jasa desain', amount: formatMoney(fee) }
        : null;
}

export function setupFeeRow(order: Order): { label: string; amount: string } | null {
    const fee = Number(order.pricing_breakdown?.setup_fee ?? order.setup_fee ?? 0);

    return Number.isFinite(fee) && fee > 0
        ? { label: 'Biaya setup', amount: formatMoney(fee) }
        : null;
}

export function attributeLabelsWithCounts(
    names: string[],
    selectedIds: string[],
    quantities: Record<string, number>
): string[] {
    if (names.length !== selectedIds.length) {
        return names;
    }

    return names.map((name, index) => {
        const count = quantities[selectedIds[index]];

        return typeof count === 'number' && Number.isFinite(count) && count > 1
            ? `${name} x ${formatQuantity(count)}`
            : name;
    });
}

export function materialLine(order: Order, includeMaterial = true): string {
    return [includeMaterial ? order.material : null, compactDimensionLabel(order)]
        .filter((part): part is string => typeof part === 'string' && part.trim() !== '')
        .join(' | ');
}

export function attributeLine(order: Order): string {
    return attributeLabelsWithCounts(
        order.attribute_names ?? [],
        order.selected_attributes ?? [],
        order.attribute_quantities ?? {}
    ).join(' | ');
}

export function specV2Line(order: Order): string {
    const parts: string[] = [];
    const variantName = order.variant_name?.trim();

    if (variantName) {
        parts.push(variantName);
    }

    if (Number(order.sides) === 2) {
        parts.push('2 Sisi');
    }

    const pages = Number(order.page_count);

    if (Number.isFinite(pages) && pages > 1) {
        parts.push(`${pages} hal`);
    }

    return parts.join(' | ');
}

export function specLine(order: Order, includeDimension = true, includeMaterial = true): string {
    const parts = includeMaterial ? [order.material] : [];

    if (includeDimension) {
        parts.push(compactDimensionLabel(order));
    }

    parts.push(...attributeLabelsWithCounts(
        order.attribute_names ?? [],
        order.selected_attributes ?? [],
        order.attribute_quantities ?? {}
    ));

    const v2Line = specV2Line(order);

    if (v2Line) {
        parts.push(v2Line);
    }

    return parts.filter((part): part is string => typeof part === 'string' && part.trim() !== '').join(' | ');
}

export function billingLine(order: Order): string | null {
    if (!order.unit_price?.trim() || !order.subtotal?.trim()) {
        return null;
    }

    const quantity = formatQuantity(order.quantity);
    const area = Number(order.area);

    if (Number.isFinite(area) && area > 0) {
        return `${quantity} pcs (${formatQuantity(area * Number(order.quantity))} m²) x ${formatMoney(order.unit_price)}`;
    }

    const sellingUnit = order.selling_unit?.trim() ? order.selling_unit : 'pcs';

    return `${quantity} ${sellingUnit} x ${formatMoney(order.unit_price)}`;
}

export function showInputter(invoice: Invoice, payment: Payment | null): boolean {
    const creatorId = invoice.designer?.id;

    if (!creatorId) {
        return false;
    }

    const cashierId = payment?.cashier_id;

    return !cashierId || cashierId !== creatorId;
}

export function sameFormattedTime(first: string, second: string): boolean {
    return formatDateTime(first) === formatDateTime(second);
}

export function pelunasanAmount(invoice: Invoice): string {
    return formatMoney(Number(invoice.grand_total) - Number(invoice.dp_amount));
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
