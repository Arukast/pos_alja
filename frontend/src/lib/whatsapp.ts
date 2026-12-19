import { formatMoney } from './money';

export function normalizeWhatsAppPhone(phone: string | null | undefined): string | null {
    if (!phone) {
        return null;
    }

    let digits = phone.replace(/\D/g, '');

    if (digits === '') {
        return null;
    }

    if (digits.startsWith('0')) {
        digits = `62${digits.slice(1)}`;
    } else if (!digits.startsWith('62')) {
        return null;
    }

    if (digits.length < 9 || digits.length > 15) {
        return null;
    }

    return digits;
}

export function buildWhatsAppUrl(
    phone: string | null | undefined,
    message: string
): string | null {
    const normalized = normalizeWhatsAppPhone(phone);

    if (normalized === null) {
        return null;
    }

    return `https://wa.me/${normalized}?text=${encodeURIComponent(message)}`;
}

export interface WaDesignAccInput {
    invoiceNumber: string;
    customerName: string;
    productName?: string | null;
}

export function waDesignAccMessage({
    invoiceNumber,
    customerName,
    productName,
}: WaDesignAccInput): string {
    const product = productName?.trim();
    const subject = product ? ` untuk ${product}` : '';

    return [
        `Halo ${customerName},`,
        '',
        `Desain pesanan ${invoiceNumber}${subject} sudah siap untuk diperiksa.`,
        'Silakan cek dan beri konfirmasi ACC jika sudah sesuai.',
        '',
        'Terima kasih.',
    ].join('\n');
}

export interface WaOrderReadyInput {
    invoiceNumber: string;
    customerName: string;
    deliveryMethod?: 'pickup' | 'delivery' | null;
    branchName?: string | null;
    deliveryCourier?: string | null;
    deliveryTrackingNumber?: string | null;
}

export function waOrderReadyMessage({
    invoiceNumber,
    customerName,
    deliveryMethod,
    branchName,
    deliveryCourier,
    deliveryTrackingNumber,
}: WaOrderReadyInput): string {
    const lines = [`Halo ${customerName},`, ''];

    if (deliveryMethod === 'delivery') {
        lines.push(`Pesanan ${invoiceNumber} sudah selesai dan siap dikirim.`);

        const courier = deliveryCourier?.trim();
        const tracking = deliveryTrackingNumber?.trim();

        if (courier) {
            lines.push(`Kurir: ${courier}`);
        }

        if (tracking) {
            lines.push(`No. Resi: ${tracking}`);
        }
    } else {
        lines.push(`Pesanan ${invoiceNumber} sudah selesai dan siap diambil.`);

        const branch = branchName?.trim();

        if (branch) {
            lines.push(`Silakan ambil di ${branch}.`);
        }
    }

    lines.push('', 'Terima kasih.');

    return lines.join('\n');
}

export interface WaPaymentReminderInput {
    invoiceNumber: string;
    customerName: string;
    accountsReceivable: number | string;
    paymentInfo?: string | null;
}

export function waPaymentReminderMessage({
    invoiceNumber,
    customerName,
    accountsReceivable,
    paymentInfo,
}: WaPaymentReminderInput): string {
    const lines = [
        `Halo ${customerName},`,
        '',
        `Pengingat pembayaran untuk invoice ${invoiceNumber}. Sisa tagihan: ${formatMoney(accountsReceivable)}.`,
    ];
    const info = paymentInfo?.trim();

    if (info) {
        lines.push('', info);
    }

    return lines.join('\n');
}
