import type { Quote, QuoteOptions } from '../../api/queries';
import type { Invoice } from '../../api/types';
import { priorityLabel } from '../../lib/labels';
import { formatMoney } from '../../lib/money';

export type DimensionUnit = 'm' | 'cm';
export type DesignMode = 'design_service' | 'file_ready';

/** Representasi satu baris item pesanan yang sudah dihitung penawarannya di keranjang. */
export interface CartLine {
    quote: Quote;
    product_id: string;
    material_id: string;
    variant_id: string | null;
    sides: 1 | 2;
    page_count: number;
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
    design_mode: DesignMode;
    design_fee: number;
    deadline: string;
}

/** State formulir draf item sebelum ditambahkan ke keranjang. */
export interface DraftItemState {
    product_id: string;
    material_id: string;
    variant_id: string | null;
    sides: 1 | 2;
    page_count: number;
    selected_attributes: string[];
    attribute_quantities: Record<string, number>;
    quantity: number;
    width: number;
    length: number;
    file_name: string;
    notes: string;
    design_mode: DesignMode;
    design_fee: number;
    deadline: string;
}

export const PRIORITY_OPTIONS = [1, 2, 3];

/** Batas API untuk lebar/panjang dalam meter. */
export const DIMENSION_MAX_METERS = 999;

export const emptyItem: DraftItemState = {
    product_id: '',
    material_id: '',
    variant_id: null,
    sides: 1,
    page_count: 1,
    selected_attributes: [],
    attribute_quantities: {},
    quantity: 1,
    width: 1,
    length: 1,
    file_name: '',
    notes: '',
    design_mode: 'design_service',
    design_fee: 0,
    deadline: '',
};

type PrioritySurcharges = QuoteOptions['priority_surcharges'];

function surchargeFor(priority: number, surcharges: PrioritySurcharges | undefined) {
    return priority === 2 ? surcharges?.high : priority === 3 ? surcharges?.urgent : undefined;
}

/** Label opsi Prioritas invoice: "2 Tinggi (+10%)", polos saat biaya nol. */
export function prioritySurchargeHint(
    priority: number,
    surcharges: PrioritySurcharges | undefined
): string {
    const label = `${priority} ${priorityLabel(priority)}`;
    const surcharge = surchargeFor(priority, surcharges);
    const value = Number(surcharge?.value ?? 0);

    if (!surcharge || !Number.isFinite(value) || value <= 0) {
        return label;
    }

    // Number() trims stored decimals: "10.00" → "10", "12.50" → "12.5".
    const amount = surcharge.type === 'flat' ? formatMoney(value) : `${value}%`;

    return `${label} (+${amount})`;
}

/** Perkiraan biaya prioritas invoice; hanya tampilan, server tetap otoritatif. */
export function priorityFeeEstimate(
    subtotal: number,
    priority: number,
    surcharges: PrioritySurcharges | undefined
): number {
    const surcharge = surchargeFor(priority, surcharges);
    const value = Number(surcharge?.value ?? 0);

    if (!surcharge || !Number.isFinite(value) || value <= 0) {
        return 0;
    }

    const estimate = surcharge.type === 'flat' ? value : (subtotal * value) / 100;

    return Math.round(estimate * 100) / 100;
}

/**
 * Perkiraan biaya prioritas pada halaman ubah. Prioritas yang tidak berubah memakai snapshot
 * terkunci bila ada item terkunci, nol untuk invoice lama tanpa snapshot, dan tarif cabang
 * terkini bila belum ada item terkunci. Hanya tampilan; server tetap otoritatif.
 */
export function editPriorityFeeEstimate(
    subtotal: number,
    priority: number,
    invoice: Pick<Invoice, 'priority' | 'priority_fee_type' | 'priority_fee_value'>,
    hasLockedLines: boolean,
    surcharges: PrioritySurcharges | undefined
): number {
    if (priority !== (invoice.priority ?? 1)) {
        return priorityFeeEstimate(subtotal, priority, surcharges);
    }

    if (invoice.priority_fee_type === null) {
        return 0;
    }

    if (!hasLockedLines) {
        return priorityFeeEstimate(subtotal, priority, surcharges);
    }

    const value = Number(invoice.priority_fee_value);

    if (!Number.isFinite(value) || value <= 0) {
        return 0;
    }

    const pinned = invoice.priority_fee_type === 'flat' ? value : (subtotal * value) / 100;

    return Math.round(pinned * 100) / 100;
}

function round3(value: number): number {
    return Math.round(value * 1000) / 1000;
}

/** Nilai input tampilan (m atau cm) menjadi meter tersimpan. */
export function dimensionToMeters(value: number, unit: DimensionUnit): number {
    return round3(unit === 'cm' ? value / 100 : value);
}

/** Meter tersimpan menjadi nilai input tampilan pada satuan terpilih. */
export function dimensionDisplay(meters: number, unit: DimensionUnit): number {
    return round3(unit === 'cm' ? meters * 100 : meters);
}

/** Lebar/panjang harus positif dan tidak melewati batas API. */
export function isValidDimension(meters: number): boolean {
    return Number.isFinite(meters) && meters > 0 && meters <= DIMENSION_MAX_METERS;
}

/** Pesan batas dimensi memakai satuan input aktif, bukan selalu meter. */
export function dimensionLimitMessage(side: 'Lebar' | 'Panjang', unit: DimensionUnit): string {
    const limit = unit === 'cm'
        ? `${new Intl.NumberFormat('id-ID').format(DIMENSION_MAX_METERS * 100)} cm`
        : `${DIMENSION_MAX_METERS} meter`;

    return `${side} harus lebih dari 0 dan paling besar ${limit}.`;
}

/** Luas geometris langsung dari input; null saat salah satu sisi belum diisi. */
export function geometricArea(width: number, length: number): number | null {
    return width > 0 && length > 0 ? round3(width * length) : null;
}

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

export interface QuoteFlags {
    requiresMaterial: boolean;
    needsWidth: boolean;
    needsLength: boolean;
    sellingUnit?: string;
    requiresVariant?: boolean;
    supportsDoubleSided?: boolean;
    supportsPages?: boolean;
}

export function quoteRequestBody(item: DraftItemState, flags: QuoteFlags, customerType: string) {
    return {
        product_id: item.product_id,
        material_id: flags.requiresMaterial ? item.material_id : null,
        variant_id: item.variant_id ?? null,
        sides: flags.supportsDoubleSided ? item.sides : 1,
        page_count: flags.supportsPages ? item.page_count : 1,
        selected_attributes: item.selected_attributes,
        attribute_quantities: normalizeAttributeCounts(item.attribute_quantities),
        quantity: item.quantity,
        ...(flags.needsWidth ? { width: item.width } : {}),
        ...(flags.needsLength ? { length: item.length } : {}),
        customer_type: customerType,
    };
}

export type QuoteRequest = ReturnType<typeof quoteRequestBody>;

export const QUOTE_DEBOUNCE_MS = 350;

/** Menunda pemanggilan terakhir; perubahan cepat hanya menghasilkan satu permintaan. */
export function createDebouncer<T>(delay: number, run: (value: T) => void) {
    let timer: ReturnType<typeof setTimeout> | undefined;

    return {
        push(value: T) {
            if (timer !== undefined) {
                clearTimeout(timer);
            }
            timer = setTimeout(() => {
                timer = undefined;
                run(value);
            }, delay);
        },
        cancel() {
            if (timer !== undefined) {
                clearTimeout(timer);
            }
            timer = undefined;
        },
    };
}

/** Permintaan harus identik agar penawaran dianggap milik draf saat ini. */
export function sameQuoteRequest(a: QuoteRequest | null, b: QuoteRequest | null): boolean {
    return a !== null && b !== null && JSON.stringify(a) === JSON.stringify(b);
}

/** Tombol manual memakai permintaan saat ini, bukan kunci debounce yang mungkin stale. */
export function activeQuoteRequest(
    manual: QuoteRequest | null,
    debounced: QuoteRequest | null,
    current: QuoteRequest | null
): QuoteRequest | null {
    return sameQuoteRequest(manual, current) ? manual : debounced;
}

/** Validasi bersama untuk pratinjau otomatis dan tombol Hitung penawaran. */
export function draftValidationError(
    item: DraftItemState,
    flags: QuoteFlags,
    dimensionUnit: DimensionUnit = 'm'
): string | null {
    if (!item.product_id || (flags.requiresMaterial && !item.material_id)) {
        return 'Pilih produk dan bahan terlebih dahulu.';
    }

    if (!Number.isFinite(item.quantity) || item.quantity <= 0) {
        return 'Jumlah pesanan harus lebih besar dari nol.';
    }

    if (flags.requiresVariant && !item.variant_id) {
        return 'Pilih varian terlebih dahulu.';
    }

    if (flags.supportsPages && (!Number.isInteger(item.page_count) || item.page_count < 1)) {
        return 'Jumlah halaman harus lebih besar dari nol.';
    }

    if (flags.needsWidth && flags.sellingUnit !== 'meter_lari' && !isValidDimension(item.width)) {
        return dimensionLimitMessage('Lebar', dimensionUnit);
    }

    if (flags.needsLength && !isValidDimension(item.length)) {
        return dimensionLimitMessage('Panjang', dimensionUnit);
    }

    return null;
}

export function invoiceItemRequestBody(line: CartLine) {
    return {
        product_id: line.product_id,
        material_id: line.material_id || null,
        variant_id: line.variant_id ?? null,
        sides: line.sides,
        page_count: line.page_count,
        file_name: line.file_name.trim() || null,
        notes: line.notes.trim() || null,
        deadline: line.deadline.trim() || null,
        quantity: line.quantity,
        width: line.width > 0 ? line.width : undefined,
        length: line.length > 0 ? line.length : undefined,
        selected_attributes: line.selected_attributes,
        attribute_quantities: normalizeAttributeCounts(line.attribute_quantities),
        is_manual_price: false,
        design_mode: line.design_mode,
        design_fee: line.design_mode === 'design_service' ? line.design_fee : 0,
    };
}

/** Total baris keranjang: subtotal server ditambah biaya desain sekali per baris. */
export function cartLineTotal(line: CartLine): number {
    return Number(line.quote.subtotal) + (line.design_mode === 'design_service' ? line.design_fee : 0);
}
