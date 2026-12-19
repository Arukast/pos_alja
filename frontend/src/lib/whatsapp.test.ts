import { describe, expect, it } from 'vitest';

import {
    buildWhatsAppUrl,
    normalizeWhatsAppPhone,
    waDesignAccMessage,
    waOrderReadyMessage,
    waPaymentReminderMessage,
} from './whatsapp';

describe('normalizeWhatsAppPhone', () => {
    it('converts leading 0 to 62 and strips separators', () => {
        expect(normalizeWhatsAppPhone('0812-3456-7890')).toBe('6281234567890');
    });

    it('accepts +62 numbers and keeps existing 62 numbers', () => {
        expect(normalizeWhatsAppPhone('+62 812 3456 7890')).toBe('6281234567890');
        expect(normalizeWhatsAppPhone('6281234567890')).toBe('6281234567890');
    });

    it('accepts the 9 to 15 digit boundary', () => {
        expect(normalizeWhatsAppPhone('621234567')).toBe('621234567');
        expect(normalizeWhatsAppPhone('628123456789012')).toBe('628123456789012');
        expect(normalizeWhatsAppPhone('6281234567890123')).toBeNull();
    });

    it('returns null for empty, letters, short, and non-62 numbers', () => {
        expect(normalizeWhatsAppPhone('')).toBeNull();
        expect(normalizeWhatsAppPhone('   ')).toBeNull();
        expect(normalizeWhatsAppPhone(null)).toBeNull();
        expect(normalizeWhatsAppPhone(undefined)).toBeNull();
        expect(normalizeWhatsAppPhone('abc-def')).toBeNull();
        expect(normalizeWhatsAppPhone('0812')).toBeNull();
        expect(normalizeWhatsAppPhone('123456789')).toBeNull();
    });
});

describe('buildWhatsAppUrl', () => {
    it('encodes the message text into a wa.me URL', () => {
        const message = 'Halo Budi, pesanan "INV-001" siap?\nSilakan ambil & cek.';

        expect(buildWhatsAppUrl('0812-3456-7890', message)).toBe(
            `https://wa.me/6281234567890?text=${encodeURIComponent(message)}`
        );
    });

    it('returns null for an invalid phone', () => {
        expect(buildWhatsAppUrl('abc', 'Halo')).toBeNull();
        expect(buildWhatsAppUrl(null, 'Halo')).toBeNull();
    });
});

describe('WhatsApp templates', () => {
    it('builds the design ACC message with customer and invoice fields', () => {
        const message = waDesignAccMessage({
            invoiceNumber: 'INV-2026-001',
            customerName: 'Budi',
            productName: 'Kartu Nama',
        });

        expect(message).toContain('Budi');
        expect(message).toContain('INV-2026-001');
        expect(message).toContain('Kartu Nama');

        const withoutProduct = waDesignAccMessage({
            invoiceNumber: 'INV-2026-002',
            customerName: 'Siti',
        });

        expect(withoutProduct).toContain('Siti');
        expect(withoutProduct).toContain('INV-2026-002');
        expect(withoutProduct).not.toContain('undefined');
        expect(withoutProduct).not.toContain('()');
    });

    it('builds the order ready message for pickup with the branch name', () => {
        const message = waOrderReadyMessage({
            invoiceNumber: 'INV-2026-001',
            customerName: 'Budi',
            deliveryMethod: 'pickup',
            branchName: 'Cabang Utama',
        });

        expect(message).toContain('Budi');
        expect(message).toContain('INV-2026-001');
        expect(message).toContain('Cabang Utama');
    });

    it('builds the order ready message for delivery with courier and tracking', () => {
        const message = waOrderReadyMessage({
            invoiceNumber: 'INV-2026-001',
            customerName: 'Budi',
            deliveryMethod: 'delivery',
            branchName: 'Cabang Utama',
            deliveryCourier: 'JNE',
            deliveryTrackingNumber: 'JNE-12345',
        });

        expect(message).toContain('Budi');
        expect(message).toContain('INV-2026-001');
        expect(message).toContain('JNE');
        expect(message).toContain('JNE-12345');
        expect(message).not.toContain('Cabang Utama');
    });

    it('builds the payment reminder with rupiah receivable and payment info paragraph', () => {
        const base = waPaymentReminderMessage({
            invoiceNumber: 'INV-2026-001',
            customerName: 'Budi',
            accountsReceivable: '75000.00',
        });

        expect(base).toContain('Budi');
        expect(base).toContain('INV-2026-001');
        expect(base).toContain('Rp 75.000');

        const withInfo = waPaymentReminderMessage({
            invoiceNumber: 'INV-2026-001',
            customerName: 'Budi',
            accountsReceivable: '75000.00',
            paymentInfo: '  Transfer BCA 123456 a.n. Alja  ',
        });

        expect(withInfo).toBe(`${base}\n\nTransfer BCA 123456 a.n. Alja`);

        for (const paymentInfo of [undefined, null, '', '   ']) {
            expect(
                waPaymentReminderMessage({
                    invoiceNumber: 'INV-2026-001',
                    customerName: 'Budi',
                    accountsReceivable: '75000.00',
                    paymentInfo,
                })
            ).toBe(base);
        }
    });
});
