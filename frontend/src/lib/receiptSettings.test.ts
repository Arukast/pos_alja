import { describe, expect, it } from 'vitest';

import {
    DEFAULT_RECEIPT_SETTINGS,
    formatTermsText,
    parseTermsText,
    RECEIPT_COLUMNS,
    resolveReceiptSettings,
    type ReceiptSettings,
} from './receiptSettings';

const defaultTerms = [
    '1. Pesanan ACC & DP tidak dapat dibatalkan.',
    '2. Kesalahan desain/ketik pada file siap cetak di luar tanggung jawab kami.',
    '3. Toleransi perbedaan warna layar & cetak.',
    '4. Komplain maks. 1x24 jam setelah ambil.',
    '5. Batas simpan barang maks. 30 hari.',
    '6. Wajib tunjukkan nota saat pengambilan.',
];

describe('receiptSettings', () => {
    it('exposes the thermal character-column budgets per paper width', () => {
        expect(RECEIPT_COLUMNS).toEqual({ '80mm': 44, '58mm': 32 });
    });

    it('matches the backend receipt defaults verbatim', () => {
        expect(DEFAULT_RECEIPT_SETTINGS).toEqual({
            paper_width: '80mm',
            header_note: null,
            payment_info: null,
            terms: defaultTerms,
            footer: 'Terima kasih atas pesanan Anda.',
        });
    });

    it('resolves missing settings to safe defaults', () => {
        expect(resolveReceiptSettings()).toEqual(DEFAULT_RECEIPT_SETTINGS);
        expect(resolveReceiptSettings(null)).toEqual(DEFAULT_RECEIPT_SETTINGS);
        expect(resolveReceiptSettings({})).toEqual(DEFAULT_RECEIPT_SETTINGS);
    });

    it('keeps valid custom settings', () => {
        const custom: ReceiptSettings = {
            paper_width: '58mm',
            header_note: 'WA CS 0812',
            payment_info: 'Transfer BCA 123',
            terms: ['1. Baris pertama.', '2. Baris kedua.'],
            footer: 'Sampai jumpa.',
        };

        expect(resolveReceiptSettings(custom)).toEqual(custom);
    });

    it('falls back on invalid paper width, blank terms, and blank footer', () => {
        const invalidWidth = {
            paper_width: '100mm',
        } as unknown as Partial<ReceiptSettings>;

        expect(resolveReceiptSettings(invalidWidth)).toEqual(DEFAULT_RECEIPT_SETTINGS);
        expect(
            resolveReceiptSettings({
                terms: [],
                footer: '',
            })
        ).toEqual(DEFAULT_RECEIPT_SETTINGS);
        expect(
            resolveReceiptSettings({
                terms: ['   ', ''],
                footer: '   ',
            })
        ).toEqual(DEFAULT_RECEIPT_SETTINGS);
    });

    it('filters blank custom term lines and normalizes blank string fields', () => {
        const resolved = resolveReceiptSettings({
            paper_width: '58mm',
            header_note: '   ',
            payment_info: '',
            terms: ['  1. Pertama  ', '', '  ', '2. Kedua'],
            footer: '  Footer kustom  ',
        });

        expect(resolved).toEqual({
            paper_width: '58mm',
            header_note: null,
            payment_info: null,
            terms: ['1. Pertama', '2. Kedua'],
            footer: 'Footer kustom',
        });
    });
});

describe('parseTermsText and formatTermsText', () => {
    it('splits lines, trims, and drops blank lines', () => {
        expect(parseTermsText('  1. Pertama  \n\n 2. Kedua\r\n3. Ketiga  ')).toEqual([
            '1. Pertama',
            '2. Kedua',
            '3. Ketiga',
        ]);
        expect(parseTermsText('')).toEqual([]);
        expect(parseTermsText('  \n \n ')).toEqual([]);
    });

    it('formats terms as newline-separated text', () => {
        expect(formatTermsText(['1. Pertama', '2. Kedua'])).toBe('1. Pertama\n2. Kedua');
        expect(formatTermsText([])).toBe('');
        expect(formatTermsText(parseTermsText('a\n b '))).toBe('a\nb');
    });
});
