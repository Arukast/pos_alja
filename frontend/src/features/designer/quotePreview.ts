import { useEffect, useState } from 'react';

import { createDebouncer, type QuoteRequest } from './attributeQuantities';

/** Nilai yang baru berubah setelah jeda; timer lama selalu dibatalkan. */
export function useDebouncedValue<T>(value: T, delay: number): T {
    const [debounced, setDebounced] = useState(value);

    useEffect(() => {
        const debouncer = createDebouncer<T>(delay, setDebounced);
        debouncer.push(value);

        return () => debouncer.cancel();
    }, [value, delay]);

    return debounced;
}

/** Satu baris draf invoice yang dapat dikirim sebagai pratinjau penawaran. */
export interface PreviewLine {
    product_id: string;
    material_id: string | null;
    selected_attributes: string[];
    quantity: string;
    width: string;
    length: string;
    design_mode?: 'file_ready' | 'design_service';
    design_fee?: string;
    variant_id?: string | null;
    sides?: number;
    page_count?: number;
}

export type PreviewQuoteRequest = Omit<QuoteRequest, 'variant_id' | 'sides' | 'page_count'> & {
    variant_id?: string | null;
    sides?: number;
    page_count?: number;
};

/** Permintaan /quotes untuk satu baris draf; biaya desain tidak ikut karena dihitung sekali per baris. */
export function invoiceItemPreviewRequest(
    line: PreviewLine,
    attributeQuantities: Record<string, number>,
    customerType: string
): PreviewQuoteRequest {
    const selectedIds = new Set(line.selected_attributes.map((id) => id.toLowerCase()));
    const request: PreviewQuoteRequest = {
        product_id: line.product_id,
        material_id: line.material_id,
        selected_attributes: line.selected_attributes,
        attribute_quantities: Object.fromEntries(
            Object.entries(attributeQuantities).filter(([id]) => selectedIds.has(id.toLowerCase()))
        ),
        quantity: Number(line.quantity),
        width: Number(line.width) > 0 ? Number(line.width) : undefined,
        length: Number(line.length) > 0 ? Number(line.length) : undefined,
        customer_type: customerType,
    };

    if (line.variant_id !== undefined && line.variant_id !== null && line.variant_id !== '') {
        request.variant_id = line.variant_id;
    }

    if (line.sides !== undefined) {
        request.sides = line.sides;
    }

    if (line.page_count !== undefined) {
        request.page_count = line.page_count;
    }

    return request;
}
