export type EditLockReason =
    | 'dibatalkan'
    | 'lunas'
    | 'sudah diproduksi'
    | 'desain sudah disetujui pelanggan'
    | 'tarif tidak tersedia'
    | 'harga manual';

export interface EditEligibilityInput {
    status: number;
    orders: Array<{
        status: number;
        product_id: string | null;
        is_manual_price?: boolean;
        requires_design?: boolean;
        design_mode?: 'file_ready' | 'design_service';
        design_status?: number;
        design_approved_at?: string | null;
    }> | null | undefined;
}

export interface EditEligibility {
    editable: boolean;
    reason: EditLockReason | null;
}

export function editEligibility(invoice: EditEligibilityInput): EditEligibility {
    const orders = invoice.orders ?? [];

    if (invoice.status === 3) {
        return { editable: false, reason: 'dibatalkan' };
    }

    if (invoice.status === 2) {
        return { editable: false, reason: 'lunas' };
    }

    if (orders.some((order) => order.status !== 0)) {
        return { editable: false, reason: 'sudah diproduksi' };
    }

    if (orders.some((order) => order.design_approved_at != null
        || (order.requires_design === true && order.design_status === 2))) {
        return { editable: false, reason: 'desain sudah disetujui pelanggan' };
    }

    if (orders.some((order) => order.product_id === null)) {
        return { editable: false, reason: 'tarif tidak tersedia' };
    }

    if (orders.some((order) => order.is_manual_price === true)) {
        return { editable: false, reason: 'harga manual' };
    }

    return { editable: true, reason: null };
}
