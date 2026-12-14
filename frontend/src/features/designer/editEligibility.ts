export type EditLockReason =
    | 'dibatalkan'
    | 'lunas'
    | 'tarif tidak tersedia'
    | 'harga manual';

export interface EditEligibilityInput {
    status: number;
    orders: Array<{
        product_id: string | null;
        is_manual_price?: boolean;
    }> | null | undefined;
}

export interface EditEligibility {
    editable: boolean;
    reason: EditLockReason | null;
}

/** Invoice-wide edit locks; individual lines are locked separately by `orderLockReason`. */
export function editEligibility(invoice: EditEligibilityInput): EditEligibility {
    const orders = invoice.orders ?? [];

    if (invoice.status === 3) {
        return { editable: false, reason: 'dibatalkan' };
    }

    if (invoice.status === 2) {
        return { editable: false, reason: 'lunas' };
    }

    if (orders.some((order) => order.product_id === null)) {
        return { editable: false, reason: 'tarif tidak tersedia' };
    }

    if (orders.some((order) => order.is_manual_price === true)) {
        return { editable: false, reason: 'harga manual' };
    }

    return { editable: true, reason: null };
}
