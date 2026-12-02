import type { DesignQueueItem } from '../../api/types';

/** The claimant may be a deactivated user, so the name is optional. */
export function releaseDescription(item: DesignQueueItem, designer?: { name: string } | null): string {
    const claimant = designer?.name ?? 'desainer lain';
    const invoice = item.invoice_number ?? 'invoice ini';
    const suffix = ` Desainer: ${claimant}.`;

    if (item.design_status === 2) {
        return (
            `Desain pada ${invoice} sudah disetujui; melepasnya membatalkan persetujuan dan ` +
            `mengembalikan pesanan ke antrean.${suffix}`
        );
    }

    const product = item.product_name ?? item.file_name ?? 'item pesanan';

    return (
        `Desain ${product} pada ${invoice} akan dilepas dan pesanan kembali ke antrean ` +
        `menunggu desain.${suffix}`
    );
}
