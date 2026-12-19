import { priorityLabel, priorityTone } from '../lib/labels';
import { Badge, type BadgeTone } from './ui/Badge';

export function PriorityBadge({ priority }: { priority: number }) {
    return (
        <Badge
            tone={priorityTone(priority)}
            title={`Prioritas ${priority}`}
            ariaLabel={`Prioritas ${priority}`}
        >
            {priorityLabel(priority)}
        </Badge>
    );
}

export function InvoiceStatusBadge({ status }: { status: number }) {
    const map: Record<number, { label: string; tone: BadgeTone }> = {
        0: { label: 'Belum Dibayar', tone: 'warning' },
        1: { label: 'DP', tone: 'info' },
        2: { label: 'Lunas', tone: 'success' },
        3: { label: 'Dibatalkan', tone: 'danger' },
    };
    const value = map[status] ?? { label: 'Tidak Diketahui', tone: 'neutral' as BadgeTone };

    return <Badge tone={value.tone}>{value.label}</Badge>;
}

export function PickupStatusBadge({ status }: { status: number }) {
    const map: Record<number, { label: string; tone: BadgeTone }> = {
        0: { label: 'Belum Diambil', tone: 'warning' },
        1: { label: 'Sudah Diambil', tone: 'success' },
        2: { label: 'Diambil Sebagian', tone: 'info' },
    };
    const value = map[status] ?? { label: 'Belum Diambil', tone: 'warning' as BadgeTone };

    return <Badge tone={value.tone}>{value.label}</Badge>;
}

export function OrderStatusBadge({ status }: { status: number }) {
    const map: Record<number, { label: string; tone: BadgeTone }> = {
        0: { label: 'Antrean', tone: 'warning' },
        1: { label: 'Diproses', tone: 'info' },
        2: { label: 'Selesai', tone: 'success' },
        3: { label: 'Gagal', tone: 'danger' },
        4: { label: 'Dibatalkan', tone: 'danger' },
    };
    const value = map[status] ?? { label: 'Tidak Diketahui', tone: 'neutral' as BadgeTone };

    return <Badge tone={value.tone}>{value.label}</Badge>;
}

export function DesignStatusBadge({ status }: { status: number }) {
    const map: Record<number, { label: string; tone: BadgeTone }> = {
        0: { label: 'Menunggu Desain', tone: 'warning' },
        1: { label: 'Sedang Desain', tone: 'info' },
        2: { label: 'Disetujui', tone: 'success' },
    };
    const value = map[status] ?? { label: 'Tidak Diketahui', tone: 'neutral' as BadgeTone };

    return <Badge tone={value.tone}>{value.label}</Badge>;
}
