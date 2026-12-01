import type { Order } from '../../api/types';

export type DesignSummaryLabel =
    | 'Tanpa Desain'
    | 'Disetujui'
    | 'Menunggu Desain'
    | 'Sedang Desain';

/**
 * Invoice-level design state: the least advanced status among the lines that need design.
 */
export function designSummary(
    orders: ReadonlyArray<Pick<Order, 'requires_design' | 'design_status'>>
): DesignSummaryLabel {
    const required = orders.filter((order) => order.requires_design);

    if (required.length === 0) {
        return 'Tanpa Desain';
    }

    if (required.every((order) => order.design_status === 2)) {
        return 'Disetujui';
    }

    return required.some((order) => order.design_status === 0)
        ? 'Menunggu Desain'
        : 'Sedang Desain';
}
