import type { Invoice, Order, Payment } from '../api/types';
import { formatDateTime } from './dates';
import { paymentMethodLabel, paymentTypeLabel, priorityLabel } from './labels';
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

    const hasV2Base = Number(breakdown.setup_fee ?? 0) > 0
        || Number(breakdown.bom_sell ?? 0) > 0
        || Number(breakdown.design_fee ?? 0) > 0;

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
    const fee = Number(order.pricing_breakdown?.design_fee ?? order.design_fee ?? 0);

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

function finiteMoneyValue(value: string | number | null | undefined): number | null {
    if (value === null || value === undefined) {
        return null;
    }

    if (typeof value === 'string' && value.trim() === '') {
        return null;
    }

    const numeric = typeof value === 'number' ? value : Number(value);

    return Number.isFinite(numeric) ? numeric : null;
}

function positiveFeeValue(value: string | number | null | undefined): number {
    const numeric = finiteMoneyValue(value);

    return numeric !== null && numeric > 0 ? numeric : 0;
}

function shortDateTime(value: string): string {
    const date = new Date(value);

    if (Number.isNaN(date.getTime())) {
        return value;
    }

    return new Intl.DateTimeFormat('id-ID', {
        day: 'numeric',
        month: 'short',
        hour: '2-digit',
        minute: '2-digit',
    }).format(date);
}

export function unitLabel(sellingUnit?: string | null): string {
    switch (sellingUnit) {
        case 'm2':
            return 'm²';
        case 'meter_lari':
            return 'm';
        case 'lembar':
            return 'lbr';
        case 'pcs':
        case 'roll':
        case 'kg':
        case 'liter':
        case 'batang':
            return sellingUnit;
        default:
            return 'pcs';
    }
}

export function receiptItemSpec(order: Order): string {
    const parts: string[] = [];
    const breakdown = order.pricing_breakdown;
    const material = order.material;

    if (order.product && material && material.trim() !== '' && material !== order.product) {
        parts.push(material);
    }

    const { width, length, area } = dimensionParts(order);
    const chargeMultiplier = finiteMoneyValue(breakdown?.charge_multiplier);
    const rawUnits = finiteMoneyValue(breakdown?.raw_units);
    const hasMinChargeFloor = chargeMultiplier !== null
        && rawUnits !== null
        && chargeMultiplier > rawUnits;
    const minSuffix = (unit: string): string => (
        hasMinChargeFloor ? `, min. ${formatQuantity(chargeMultiplier)} ${unit}` : ''
    );

    if (width !== null && length !== null) {
        parts.push(
            `${formatQuantity(width)} × ${formatQuantity(length)} m (${formatQuantity(width * length)} m²${minSuffix('m²')})`
        );
    } else if (area !== null) {
        parts.push(`${formatQuantity(area)} m²${minSuffix('m²')}`);
    } else if (order.selling_unit === 'meter_lari' && length !== null) {
        parts.push(`${formatQuantity(length)} m${minSuffix('m')}`);
    }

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

    const isDimensional = width !== null || length !== null || area !== null;
    const pieceUnit = isDimensional ? 'pcs' : unitLabel(order.selling_unit ?? 'pcs');

    parts.push(`${formatQuantity(order.quantity)} ${pieceUnit}`);

    if (order.is_manual_price || breakdown?.is_manual_price) {
        parts.push('Harga khusus');
    }

    return parts.filter((part) => part.trim() !== '').join(' · ');
}

export type ReceiptItemRow = { label: string; formula?: string; amount?: string };

function fallbackReceiptItemRows(order: Order): ReceiptItemRow[] {
    const breakdown = order.pricing_breakdown;
    const rows: ReceiptItemRow[] = [];

    if (breakdown?.historical_drift === true && (breakdown.attributes?.length ?? 0) > 0) {
        for (const entry of breakdown.attributes) {
            rows.push({ label: entry.name, amount: formatMoney(entry.amount) });
        }
    } else {
        const finishing = attributeLine(order);

        if (finishing) {
            rows.push({ label: finishing });
        }
    }

    const designFee = positiveFeeValue(breakdown?.design_fee ?? order.design_fee ?? 0);

    if (designFee > 0) {
        rows.push({ label: 'Jasa desain', amount: formatMoney(designFee) });
    }

    const setupFee = positiveFeeValue(breakdown?.setup_fee ?? order.setup_fee ?? 0);

    if (setupFee > 0) {
        rows.push({ label: 'Biaya setup', amount: formatMoney(setupFee) });
    }

    if (breakdown?.historical_drift === true) {
        rows.push({ label: 'Harga sesuai transaksi saat pemesanan' });
    }

    return rows;
}

export function receiptItemRows(order: Order): ReceiptItemRow[] {
    const breakdown = order.pricing_breakdown;

    if (!breakdown || breakdown.historical_drift === true) {
        return fallbackReceiptItemRows(order);
    }

    const rows: ReceiptItemRow[] = [];

    if (breakdown.is_manual_price === true) {
        const chargeMultiplier = finiteMoneyValue(breakdown.charge_multiplier);
        const baseUnitPrice = finiteMoneyValue(breakdown.base_unit_price);
        const formula = chargeMultiplier !== null && baseUnitPrice !== null
            ? `${formatQuantity(chargeMultiplier)} ${unitLabel(breakdown.charge_unit)} × ${formatMoney(baseUnitPrice)}`
            : undefined;
        const amount = finiteMoneyValue(breakdown.product_base_amount ?? breakdown.base_amount) ?? 0;

        rows.push({
            label: 'Harga khusus',
            ...(formula ? { formula } : {}),
            amount: formatMoney(amount),
        });

        const finishing = attributeLine(order);

        if (finishing) {
            rows.push({ label: `Finishing: ${finishing}` });
        }

        const designFee = positiveFeeValue(breakdown.design_fee ?? order.design_fee ?? 0);

        if (designFee > 0) {
            rows.push({ label: '+ Jasa desain', amount: formatMoney(designFee) });
        }

        const setupFee = positiveFeeValue(breakdown.setup_fee ?? order.setup_fee ?? 0);

        if (setupFee > 0) {
            rows.push({ label: '+ Biaya setup', amount: formatMoney(setupFee) });
        }

        return rows;
    }

    const bomItems = breakdown.bom_items ?? [];
    const attributes = breakdown.attributes ?? [];
    const productBaseAmount = finiteMoneyValue(breakdown.product_base_amount ?? breakdown.base_amount) ?? 0;
    const hasPositiveSubRow = bomItems.some((item) => positiveFeeValue(item.amount) > 0)
        || attributes.some((entry) => positiveFeeValue(entry.amount) > 0);

    if (!(productBaseAmount === 0 && hasPositiveSubRow)) {
        const chargeMultiplier = finiteMoneyValue(breakdown.charge_multiplier);
        const baseUnitPrice = finiteMoneyValue(breakdown.base_unit_price);
        const formula = chargeMultiplier !== null && baseUnitPrice !== null
            ? `${formatQuantity(chargeMultiplier)} ${unitLabel(breakdown.charge_unit)} × ${formatMoney(baseUnitPrice)}`
                + (breakdown.tier_pricing_mode === 'fixed_unit_price' ? ' (Harga grosir)' : '')
            : undefined;

        rows.push({
            label: '· Cetak & Bahan',
            ...(formula ? { formula } : {}),
            amount: formatMoney(productBaseAmount),
        });
    }

    for (const bom of bomItems) {
        const unitPrice = finiteMoneyValue(bom.unit_price);
        const quantity = finiteMoneyValue(bom.quantity);
        const formula = unitPrice !== null && quantity !== null
            ? `${formatQuantity(bom.quantity)} ${bom.unit} × ${formatMoney(bom.unit_price)}`
            : undefined;

        rows.push({
            label: `+ ${bom.name}`,
            ...(formula ? { formula } : {}),
            amount: formatMoney(bom.amount),
        });
    }

    if (attributes.length > 0) {
        for (const entry of attributes) {
            const unitPrice = finiteMoneyValue(entry.unit_price);
            const billedUnits = finiteMoneyValue(entry.billed_units);

            if (unitPrice === null || billedUnits === null) {
                rows.push({ label: attributePriceLabel(entry), amount: formatMoney(entry.amount) });
                continue;
            }

            switch (entry.pricing_unit) {
                case 'flat':
                    rows.push({ label: `+ ${entry.name}`, amount: formatMoney(entry.amount) });
                    break;
                case 'per_m2': {
                    const multiplier = finiteMoneyValue(entry.multiplier);

                    if (multiplier === null) {
                        rows.push({ label: attributePriceLabel(entry), amount: formatMoney(entry.amount) });
                        break;
                    }

                    const formula = entry.quantity > 1
                        ? `${formatQuantity(multiplier)} m² × ${formatQuantity(entry.quantity)} × ${formatMoney(unitPrice)}`
                        : `${formatQuantity(multiplier)} m² × ${formatMoney(unitPrice)}`;

                    rows.push({ label: `+ ${entry.name}`, formula, amount: formatMoney(entry.amount) });
                    break;
                }
                case 'per_sheet':
                    rows.push({
                        label: `+ ${entry.name}`,
                        formula: `${formatQuantity(billedUnits)} lbr × ${formatMoney(unitPrice)}`,
                        amount: formatMoney(entry.amount),
                    });
                    break;
                case 'per_pcs':
                default:
                    rows.push({
                        label: `+ ${entry.name}`,
                        formula: `${formatQuantity(billedUnits)} pcs × ${formatMoney(unitPrice)}`,
                        amount: formatMoney(entry.amount),
                    });
                    break;
            }
        }
    } else {
        const finishing = attributeLine(order);

        if (finishing) {
            rows.push({ label: `Finishing: ${finishing}` });
        }
    }

    const designFee = positiveFeeValue(breakdown.design_fee ?? order.design_fee ?? 0);

    if (designFee > 0) {
        rows.push({ label: '+ Jasa desain', amount: formatMoney(designFee) });
    }

    const setupFee = positiveFeeValue(breakdown.setup_fee ?? order.setup_fee ?? 0);

    if (setupFee > 0) {
        rows.push({ label: '+ Biaya setup', amount: formatMoney(setupFee) });
    }

    for (const discount of breakdown.discounts ?? []) {
        rows.push({
            label: `- ${discount.label} (${formatQuantity(discount.percent)}%)`,
            amount: `-${formatMoney(discount.amount)}`,
        });
    }

    const minChargeAdjustment = positiveFeeValue(breakdown.min_charge_adjustment);

    if (breakdown.min_charge_applied && minChargeAdjustment > 0) {
        rows.push({ label: '+ Penyesuaian Min. Order', amount: formatMoney(minChargeAdjustment) });
    }

    return rows;
}

export function orderBreakdownRows(order: Order): ReceiptItemRow[] {
    const breakdown = order.pricing_breakdown;
    const showBaseRow = breakdown !== null
        && breakdown !== undefined
        && ((breakdown.attributes?.length ?? 0) > 0
            || positiveFeeValue(breakdown.setup_fee ?? order.setup_fee) > 0
            || positiveFeeValue(breakdown.bom_sell) > 0
            || positiveFeeValue(breakdown.design_fee ?? order.design_fee) > 0
            || (breakdown.bom_items ?? []).some((item) => positiveFeeValue(item.amount) > 0)
            || (breakdown.discounts?.length ?? 0) > 0
            || positiveFeeValue(breakdown.min_charge_adjustment) > 0
            || breakdown.product_base_amount !== undefined);

    return receiptItemRows(order)
        .filter((row) => {
            if (row.label === '· Cetak & Bahan') {
                return showBaseRow;
            }

            if (row.amount === undefined) {
                return row.label === 'Harga sesuai transaksi saat pemesanan';
            }

            return true;
        })
        .map((row) => {
            let label = row.label;

            if (label === '· Cetak & Bahan') {
                label = BASE_PRICE_LABEL;
            } else if (label.startsWith('+ ')) {
                label = label.slice(2);
            }

            return { ...row, label };
        });
}

export function receiptPaymentRows(invoice: Invoice): Array<{ label: string; detail?: string; amount: string }> {
    const payments = sortedPayments(invoice);

    if (payments.length > 0) {
        const rows: Array<{ label: string; detail?: string; amount: string }> = payments.map((payment) => ({
            label: paymentTypeLabel(payment.type),
            detail: `${paymentMethodLabel(payment.payment_method)} · ${shortDateTime(payment.created_at)}`,
            amount: formatMoney(payment.amount),
        }));
        const latest = payments[payments.length - 1];
        const cashReceived = latest !== undefined ? finiteMoneyValue(latest.cash_received) : null;

        if (latest?.payment_method === 'Cash' && cashReceived !== null && cashReceived > 0) {
            rows.push({ label: 'Tunai', amount: formatMoney(cashReceived) });

            const changeAmount = finiteMoneyValue(latest.change_amount);

            if (changeAmount !== null && changeAmount > 0) {
                rows.push({ label: 'Kembali', amount: formatMoney(changeAmount) });
            }
        }

        return rows;
    }

    const dpAmount = finiteMoneyValue(invoice.dp_amount) ?? 0;
    const accountsReceivable = finiteMoneyValue(invoice.accounts_receivable) ?? 0;

    if (dpAmount > 0 && accountsReceivable === 0) {
        return [
            { label: 'DP', amount: formatMoney(invoice.dp_amount) },
            { label: 'Pelunasan', amount: pelunasanAmount(invoice) },
        ];
    }

    return [];
}

export function receiptStatusStamp(status: number): string {
    switch (status) {
        case 1:
            return 'STATUS: DP (BELUM LUNAS)';
        case 2:
            return 'STATUS: LUNAS';
        case 3:
            return 'STATUS: DIBATALKAN';
        default:
            return 'STATUS: BELUM DIBAYAR';
    }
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
