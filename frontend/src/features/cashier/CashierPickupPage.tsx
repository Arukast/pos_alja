import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { Link } from 'react-router';

import { api } from '../../api/queries';
import type { Invoice } from '../../api/types';
import { ResourceTable, type ResourceColumn } from '../../components/ResourceTable';
import { PickupStatusBadge } from '../../components/StatusBadge';
import { Badge } from '../../components/ui/Badge';
import { Button } from '../../components/ui/Button';
import { Input } from '../../components/ui/Input';
import { Modal } from '../../components/ui/Modal';
import { Select } from '../../components/ui/Select';
import { Toast, type ToastTone } from '../../components/ui/Toast';
import { formatDate, formatDateTime } from '../../lib/dates';
import { errorMessage } from '../../lib/errors';
import { formatMoney } from '../../lib/money';

function toDateTimeLocal(date: Date): string {
    const pad = (value: number) => String(value).padStart(2, '0');

    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(
        date.getHours()
    )}:${pad(date.getMinutes())}`;
}

/** Value for a datetime-local input, defaulting the pickup moment to now. */
export function defaultPickupAt(): string {
    return toDateTimeLocal(new Date());
}

/** Empty means "let the server stamp now"; otherwise send a naive Jakarta wall-clock timestamp. */
export function buildPickupPayload(value: string): { pickup_date: string } | undefined {
    const trimmed = value.trim();

    if (trimmed === '') {
        return undefined;
    }

    const normalized = trimmed.replace('T', ' ');

    return {
        pickup_date: /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/.test(normalized)
            ? `${normalized}:00`
            : normalized,
    };
}

export function isPickupInFuture(value: string): boolean {
    if (value.trim() === '') {
        return false;
    }

    return new Date(value).getTime() > Date.now();
}

/** Pickup is allowed only for an unpicked invoice whose orders all finished production. */
export function pickupEligibility(invoice: Invoice): { allowed: boolean; hint: string | null } {
    if (invoice.pickup_status !== 0) {
        return { allowed: false, hint: null };
    }

    const orders = invoice.orders ?? [];

    if (orders.length > 0 && orders.every((order) => order.status === 2)) {
        return { allowed: true, hint: null };
    }

    return { allowed: false, hint: 'Menunggu produksi selesai' };
}

/**
 * State notifikasi toast beserta tingkat nadanya.
 */
interface NoticeState {
    message: string;
    tone: ToastTone;
}

/**
 * Halaman antrean pengambilan pesanan lunas untuk peran kasir (FR21).
 *
 * Kasir dapat mencari invoice lunas, memeriksa status pengambilan, mencetak nota,
 * serta menandai pesanan sebagai sudah diambil melalui dialog konfirmasi tanpa mengubah item pesanan.
 */
export function CashierPickupPage({
    initialPickupStatus = 0,
}: {
    initialPickupStatus?: 0 | 1;
} = {}) {
    const queryClient = useQueryClient();
    const [search, setSearch] = useState('');
    const [pickupStatus, setPickupStatus] = useState<0 | 1>(initialPickupStatus);
    const [confirmTarget, setConfirmTarget] = useState<Invoice | null>(null);
    const [pickupAt, setPickupAt] = useState(defaultPickupAt);
    const [notice, setNotice] = useState<NoticeState | null>(null);

    const trimmedSearch = search.trim();
    const confirmEligibility = confirmTarget ? pickupEligibility(confirmTarget) : null;

    const openConfirm = (invoice: Invoice) => {
        setPickupAt(defaultPickupAt());
        setConfirmTarget(invoice);
    };

    const pickup = useMutation({
        mutationFn: ({ id, pickupAt: value }: { id: string; pickupAt: string }) =>
            api.pickup(id, buildPickupPayload(value)),
        onSuccess: (response) => {
            void queryClient.invalidateQueries({ queryKey: ['cashier', 'pickup'] });
            void queryClient.invalidateQueries({ queryKey: ['cashier', 'invoices'] });
            void queryClient.invalidateQueries({ queryKey: ['designer', 'invoices'] });
            void queryClient.invalidateQueries({ queryKey: ['invoices'] });
            void queryClient.invalidateQueries({ queryKey: ['dashboard'] });
            setConfirmTarget(null);
            setNotice({
                message: `Pesanan ${response.invoice.invoice_number} ditandai sudah diambil pada ${formatDateTime(
                    response.invoice.pickup_date ?? ''
                )}.`,
                tone: 'success',
            });
        },
        onError: (error) => {
            setConfirmTarget(null);
            setNotice({ message: errorMessage(error), tone: 'error' });
        },
    });

    const columns: Array<ResourceColumn<Invoice>> = [
        {
            header: 'Invoice',
            sortKey: 'invoice_number',
            className: 'font-medium whitespace-nowrap',
            cell: (invoice) => (
                <>
                    {invoice.invoice_number}
                    <span className="mt-1 block sm:hidden">
                        <PickupStatusBadge status={invoice.pickup_status} />
                    </span>
                    <span className="text-light-muted mt-1 block text-xs whitespace-nowrap sm:hidden">
                        {pickupStatus === 1
                            ? `Diambil: ${formatDateTime(invoice.pickup_date ?? '')}`
                            : `Tenggat: ${formatDate(invoice.deadline ?? '-')}`}
                    </span>
                    <span className="text-light-muted mt-1 block text-xs whitespace-nowrap sm:hidden">
                        Dibayar: {formatMoney(invoice.grand_total)}
                    </span>
                </>
            ),
        },
        {
            header: 'Pelanggan',
            className: 'hidden sm:table-cell',
            cell: (invoice) => (
                <>
                    <p>{invoice.customer?.name ?? '-'}</p>
                    {invoice.customer?.phone ? (
                        <p className="text-light-muted-strong text-xs dark:text-gray-400">
                            {invoice.customer.phone}
                        </p>
                    ) : null}
                </>
            ),
        },
        {
            header: pickupStatus === 1 ? 'Diambil' : 'Tenggat',
            sortKey: pickupStatus === 1 ? 'pickup_date' : 'deadline',
            className: 'hidden md:table-cell',
            cell: (invoice) =>
                pickupStatus === 1
                    ? formatDateTime(invoice.pickup_date ?? '')
                    : formatDate(invoice.deadline ?? '-'),
        },
        {
            header: 'Status',
            sortKey: 'pickup_status',
            className: 'hidden sm:table-cell',
            cell: (invoice) => <PickupStatusBadge status={invoice.pickup_status} />,
        },
        {
            header: 'Dibayar',
            sortKey: 'grand_total',
            className: 'hidden text-right whitespace-nowrap tabular-nums xl:table-cell',
            cell: (invoice) => formatMoney(invoice.grand_total),
        },
    ];

    return (
        <div className="space-y-6">
            <ResourceTable
                eyebrow="Kasir"
                title="Antrean Pengambilan"
                description="Pesanan lunas yang menunggu pengambilan atau sudah diambil pelanggan."
                queryKey={['cashier', 'pickup', pickupStatus, trimmedSearch]}
                queryFn={({ page, sort, direction }) =>
                    api.invoices({
                        page,
                        sort,
                        direction,
                        status: 2,
                        pickup_status: pickupStatus,
                        search: trimmedSearch === '' ? undefined : trimmedSearch,
                    })
                }
                columns={columns}
                actions={(invoice) => {
                    const eligibility = pickupEligibility(invoice);

                    return (
                        <>
                            {eligibility.allowed ? (
                                <Button
                                    size="sm"
                                    loading={pickup.isPending && pickup.variables?.id === invoice.id}
                                    onClick={() => openConfirm(invoice)}
                                >
                                    Tandai diambil
                                </Button>
                            ) : eligibility.hint ? (
                                <>
                                    <Button size="sm" disabled>
                                        Tandai diambil
                                    </Button>
                                    <Badge tone="warning">{eligibility.hint}</Badge>
                                </>
                            ) : null}
                            <Link
                                className="text-brand-fill-hover dark:text-brand-primary-light focus-visible:ring-brand-fill dark:focus-visible:ring-brand-primary-light rounded-sm text-sm font-semibold hover:underline focus-visible:ring-2 focus-visible:outline-none"
                                to={`/orders/${invoice.id}/receipt`}
                            >
                                Nota
                            </Link>
                        </>
                    );
                }}
                cardActions={
                    <div className="grid w-full gap-3 sm:grid-cols-[minmax(0,1fr)_220px]">
                        <Input
                            label="Cari invoice atau pelanggan"
                            placeholder="Nomor invoice, nama, atau telepon..."
                            value={search}
                            onChange={(event) => setSearch(event.target.value)}
                        />
                        <Select
                            label="Status pengambilan"
                            value={String(pickupStatus)}
                            onChange={(event) => setPickupStatus(event.target.value === '1' ? 1 : 0)}
                        >
                            <option value="0">Belum Diambil</option>
                            <option value="1">Sudah Diambil</option>
                        </Select>
                    </div>
                }
                emptyMessage={
                    pickupStatus === 1
                        ? 'Belum ada riwayat pesanan yang sudah diambil.'
                        : 'Belum ada pesanan menunggu pengambilan.'
                }
            />

            <Modal
                open={confirmTarget !== null}
                onClose={() => setConfirmTarget(null)}
                size="sm"
                title="Konfirmasi Pengambilan"
                description={confirmTarget?.invoice_number}
                footer={
                    <>
                        <Button variant="secondary" onClick={() => setConfirmTarget(null)}>
                            Batal
                        </Button>
                        <Button
                            loading={pickup.isPending}
                            disabled={!confirmEligibility?.allowed}
                            onClick={() => {
                                if (!confirmTarget) {
                                    return;
                                }

                                if (isPickupInFuture(pickupAt)) {
                                    setNotice({
                                        message: 'Waktu pengambilan tidak boleh di masa depan.',
                                        tone: 'error',
                                    });

                                    return;
                                }

                                pickup.mutate({ id: confirmTarget.id, pickupAt });
                            }}
                        >
                            Konfirmasi Diambil
                        </Button>
                    </>
                }
            >
                {confirmTarget ? (
                    <div className="space-y-4">
                        <dl className="border-light-border bg-light-surface-2 dark:border-surface-300 dark:bg-surface-600 space-y-2 rounded-xl border px-4 py-3 text-sm">
                            <div className="flex justify-between gap-4">
                                <dt className="text-light-muted-strong dark:text-gray-400">Pelanggan</dt>
                                <dd className="text-right font-medium">
                                    {confirmTarget.customer?.name ?? '-'}
                                </dd>
                            </div>
                            {confirmTarget.customer?.phone ? (
                                <div className="flex justify-between gap-4">
                                    <dt className="text-light-muted-strong dark:text-gray-400">Telepon</dt>
                                    <dd className="text-right">{confirmTarget.customer.phone}</dd>
                                </div>
                            ) : null}
                            {Number(confirmTarget.priority_fee) > 0 ? (
                                <div className="flex justify-between gap-4">
                                    <dt className="text-light-muted-strong dark:text-gray-400">Biaya prioritas</dt>
                                    <dd className="text-right font-semibold tabular-nums">
                                        {formatMoney(confirmTarget.priority_fee)}
                                    </dd>
                                </div>
                            ) : null}
                            <div className="flex justify-between gap-4">
                                <dt className="text-light-muted-strong dark:text-gray-400">Total Lunas</dt>
                                <dd className="text-right font-semibold tabular-nums">
                                    {formatMoney(confirmTarget.grand_total)}
                                </dd>
                            </div>
                        </dl>
                        {confirmEligibility?.hint ? (
                            <p className="rounded-xl bg-amber-100 px-4 py-3 text-sm font-medium text-amber-700 dark:bg-amber-500/15 dark:text-amber-300">
                                {confirmEligibility.hint}
                            </p>
                        ) : null}
                        <Input
                            label="Waktu pengambilan"
                            type="datetime-local"
                            max={defaultPickupAt()}
                            hint="Kosongkan untuk memakai waktu saat ini."
                            value={pickupAt}
                            onChange={(event) => setPickupAt(event.target.value)}
                        />
                    </div>
                ) : null}
            </Modal>

            {notice ? (
                <Toast message={notice.message} tone={notice.tone} onClose={() => setNotice(null)} />
            ) : null}
        </div>
    );
}
