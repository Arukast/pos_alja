export type DeliveryMethod = 'pickup' | 'delivery';

export interface InvoiceDeliveryFormValues {
    deliveryMethod: DeliveryMethod;
    deliveryFee: string;
    deliveryAddress: string;
    deliveryCourier: string;
    deliveryTrackingNumber: string;
}

export interface InvoiceDeliveryPayload {
    delivery_method: DeliveryMethod;
    delivery_fee: number;
    delivery_address: string | null;
    delivery_courier: string | null;
    delivery_tracking_number: string | null;
}

/** Parses a non-negative delivery fee from the form; blank or invalid values become 0. */
export function normalizeDeliveryFee(value: string): number {
    const trimmed = value.trim();

    if (trimmed === '') {
        return 0;
    }

    const parsed = Number(trimmed);

    return Number.isFinite(parsed) && parsed > 0 ? parsed : 0;
}

/** Client-side estimate only; the server recomputes the authoritative delivery fee. */
export function deliveryFeeEstimate(method: DeliveryMethod, fee: string): number {
    return method === 'delivery' ? normalizeDeliveryFee(fee) : 0;
}

/** Builds the invoice delivery fields, clearing logistics data for pickup. */
export function buildInvoiceDeliveryPayload(
    values: InvoiceDeliveryFormValues
): InvoiceDeliveryPayload {
    if (values.deliveryMethod !== 'delivery') {
        return {
            delivery_method: 'pickup',
            delivery_fee: 0,
            delivery_address: null,
            delivery_courier: null,
            delivery_tracking_number: null,
        };
    }

    const optionalText = (value: string): string | null => {
        const trimmed = value.trim();

        return trimmed === '' ? null : trimmed;
    };

    return {
        delivery_method: 'delivery',
        delivery_fee: normalizeDeliveryFee(values.deliveryFee),
        delivery_address: optionalText(values.deliveryAddress),
        delivery_courier: optionalText(values.deliveryCourier),
        delivery_tracking_number: optionalText(values.deliveryTrackingNumber),
    };
}
