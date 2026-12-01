import type { Quote } from '../../api/queries';

/** Representasi satu baris item pesanan yang sudah dihitung penawarannya di keranjang. */
export interface CartLine {
    quote: Quote;
    product_id: string;
    material_id: string;
    product_name: string;
    material_name: string;
    attribute_labels: string[];
    selected_attributes: string[];
    attribute_quantities: Record<string, number>;
    file_name: string;
    notes: string;
    width: number;
    length: number;
    quantity: number;
    priority: number;
}

/** State formulir draf item sebelum ditambahkan ke keranjang. */
export interface DraftItemState {
    product_id: string;
    material_id: string;
    selected_attributes: string[];
    attribute_quantities: Record<string, number>;
    quantity: number;
    width: number;
    length: number;
    file_name: string;
    notes: string;
    priority: number;
}

export const PRIORITY_OPTIONS = [0, 1, 2, 3, 4, 5];

export const emptyItem: DraftItemState = {
    product_id: '',
    material_id: '',
    selected_attributes: [],
    attribute_quantities: {},
    quantity: 1,
    width: 1,
    length: 1,
    file_name: '',
    notes: '',
    priority: 0,
};

/** Input number menghasilkan string; API menolak string numerik, jadi jumlah dinormalisasi ke integer 1..1000. */
export function normalizeAttributeCount(raw: string | number): number {
    const value = typeof raw === 'number' ? raw : Number(raw);

    return Number.isInteger(value) && value >= 1 && value <= 1000 ? value : 1;
}

function normalizeAttributeCounts(quantities: Record<string, number>): Record<string, number> {
    return Object.fromEntries(
        Object.entries(quantities).map(([id, count]) => [id, normalizeAttributeCount(count)])
    );
}

interface QuoteFlags {
    requiresMaterial: boolean;
    needsWidth: boolean;
    needsLength: boolean;
}

export function quoteRequestBody(item: DraftItemState, flags: QuoteFlags, customerType: string) {
    return {
        product_id: item.product_id,
        material_id: flags.requiresMaterial ? item.material_id : null,
        selected_attributes: item.selected_attributes,
        attribute_quantities: normalizeAttributeCounts(item.attribute_quantities),
        quantity: item.quantity,
        width: flags.needsWidth ? item.width : undefined,
        length: flags.needsLength ? item.length : undefined,
        customer_type: customerType,
    };
}

export function invoiceItemRequestBody(line: CartLine) {
    return {
        product_id: line.product_id,
        material_id: line.material_id || null,
        file_name: line.file_name.trim() || null,
        notes: line.notes.trim() || null,
        quantity: line.quantity,
        width: line.width > 0 ? line.width : undefined,
        length: line.length > 0 ? line.length : undefined,
        selected_attributes: line.selected_attributes,
        attribute_quantities: normalizeAttributeCounts(line.attribute_quantities),
        priority: line.priority,
        is_manual_price: false,
    };
}
