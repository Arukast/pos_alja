export interface ReceiptSettings {
    paper_width: '80mm' | '58mm';
    header_note: string | null;
    payment_info: string | null;
    terms: string[];
    footer: string;
}

export const DEFAULT_RECEIPT_SETTINGS: ReceiptSettings = {
    paper_width: '80mm',
    header_note: null,
    payment_info: null,
    terms: [
        '1. Pesanan ACC & DP tidak dapat dibatalkan.',
        '2. Kesalahan desain/ketik pada file siap cetak di luar tanggung jawab kami.',
        '3. Toleransi perbedaan warna layar & cetak.',
        '4. Komplain maks. 1x24 jam setelah ambil.',
        '5. Batas simpan barang maks. 30 hari.',
        '6. Wajib tunjukkan nota saat pengambilan.',
    ],
    footer: 'Terima kasih atas pesanan Anda.',
};

export const RECEIPT_COLUMNS: Record<ReceiptSettings['paper_width'], number> = {
    '80mm': 44,
    '58mm': 32,
};

function optionalText(value: unknown): string | null {
    if (typeof value !== 'string') {
        return null;
    }

    const trimmed = value.trim();

    return trimmed === '' ? null : trimmed;
}

export function resolveReceiptSettings(
    settings?: Partial<ReceiptSettings> | null
): ReceiptSettings {
    const paperWidth = settings?.paper_width === '58mm' ? '58mm' : '80mm';
    const rawTerms = Array.isArray(settings?.terms)
        ? settings.terms
              .filter((term): term is string => typeof term === 'string')
              .map((term) => term.trim())
              .filter((term) => term !== '')
        : [];
    const footer = optionalText(settings?.footer);

    return {
        paper_width: paperWidth,
        header_note: optionalText(settings?.header_note),
        payment_info: optionalText(settings?.payment_info),
        terms: rawTerms.length > 0 ? rawTerms : [...DEFAULT_RECEIPT_SETTINGS.terms],
        footer: footer ?? DEFAULT_RECEIPT_SETTINGS.footer,
    };
}

export function parseTermsText(value: string): string[] {
    return value
        .split(/\r?\n/)
        .map((line) => line.trim())
        .filter((line) => line !== '');
}

export function formatTermsText(terms: string[]): string {
    return terms.join('\n');
}
