import type { Order } from '../../api/types';

export type OrderLockReason = 'desain disetujui' | 'sudah diproduksi';

/** Legacy orders without a linked product cannot be re-quoted safely. */
export function isOrderEditable(order: Order): boolean {
    return order.status === 0 && order.product_id !== null;
}

/**
 * Locked lines are submitted exactly as stored, including null dimensions, so the server's
 * immutability signature still matches. The editable draft's fallbacks would read as a change.
 */
export function lockedItemSubmission(order: Order) {
    return {
        id: order.id,
        product_id: order.product_id ?? '',
        material_id: order.material_id,
        variant_id: order.variant_id ?? null,
        sides: Number(order.sides ?? 1),
        page_count: Number(order.page_count ?? 1),
        file_name: order.file_name,
        notes: order.notes,
        deadline: order.deadline ?? null,
        quantity: order.quantity,
        width: order.width,
        length: order.length,
        selected_attributes: order.selected_attributes ?? [],
        design_mode: order.design_mode,
        design_fee: Number(order.design_fee ?? 0),
    };
}

/** A line is locked once production started or its design is approved by the customer. */
export function orderLockReason(order: Order): OrderLockReason | null {
    if (order.status !== 0) {
        return 'sudah diproduksi';
    }

    if (order.design_approved_at != null
        || (order.requires_design === true && order.design_status === 2)) {
        return 'desain disetujui';
    }

    return null;
}
