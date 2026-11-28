import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { Link } from 'react-router';

import { api } from '../../api/queries';
import type { Invoice } from '../../api/types';
import { ResourceTable, type ResourceColumn } from '../../components/ResourceTable';
import { PickupStatusBadge } from '../../components/StatusBadge';
import { Button } from '../../components/ui/Button';
import { Input } from '../../components/ui/Input';
import { Modal } from '../../components/ui/Modal';
import { Select } from '../../components/ui/Select';
import { Toast, type ToastTone } from '../../components/ui/Toast';
import { formatDate } from '../../lib/dates';
import { errorMessage } from '../../lib/errors';
import { formatMoney } from '../../lib/money';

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
export function CashierPickupPage() {
    const queryClient = useQueryClient();
    const [search, setSearch] = useState('');
    const [pickupStatus, setPickupStatus] = useState<0 | 1>(0);
    const [confirmTarget, setConfirmTarget] = useState<Invoice | null>(null);
    const [notice, setNotice] = useState<NoticeState | null>(null);

    const trimmedSearch = search.trim();

    const pickup = useMutation({
        mutationFn: (invoiceId: string) => api.pickup(invoiceId),
        onSuccess: (response) => {
            void queryClient.invalidateQueries({ queryKey: ['cashier', 'pickup'] });
            void queryClient.invalidateQueries({ queryKey: ['cashier', 'invoices'] });
            void queryClient.invalidateQueries({ queryKey: ['designer', 'invoices'] });
            void queryClient.invalidateQueries({ queryKey: ['invoices'] });
            void queryClient.invalidateQueries({ queryKey: ['dashboard'] });
            setConfirmTarget(null);
            setNotice({
                message: `Pesanan ${response.invoice.invoice_number} ditandai sudah diambil.`,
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
            className: 'font-medium',
            cell: (invoice) => invoice.invoice_number,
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
                formatDate(
                    pickupStatus === 1
                        ? (invoice.pickup_date ?? '-')
                        : (invoice.deadline ?? '-')
                ),
        },
        {
            header: 'Status',
            sortKey: 'pickup_status',
            cell: (invoice) => <PickupStatusBadge status={invoice.pickup_status} />,
        },
        {
            header: 'Dibayar',
            sortKey: 'grand_total',
            className: 'text-right whitespace-nowrap tabular-nums',
            cell: (invoice) => formatMoney(invoice.grand_total),
        },
        {
            header: 'Aksi',
            className:
                'bg-light-surface border-light-border dark:border-surface-300 dark:bg-surface-700 border-l lg:sticky lg:right-0',
            cell: (invoice) => (
                <div className="flex flex-wrap items-center gap-3">
                    {invoice.pickup_status === 0 ? (
                        <Button
                            size="sm"
                            loading={pickup.isPending && pickup.variables === invoice.id}
                            onClick={() => setConfirmTarget(invoice)}
                        >
                            Tandai diambil
                        </Button>
                    ) : null}
                    <Link
                        className="text-brand-fill-hover dark:text-brand-primary-light focus-visible:ring-brand-fill dark:focus-visible:ring-brand-primary-light rounded-sm text-sm font-semibold hover:underline focus-visible:ring-2 focus-visible:outline-none"
                        to={`/orders/${invoice.id}/receipt`}
                    >
                        Nota
                    </Link>
                </div>
            ),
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
                            onClick={() => {
                                if (confirmTarget) {
                                    pickup.mutate(confirmTarget.id);
                                }
                            }}
                        >
                            Konfirmasi Diambil
                        </Button>
                    </>
                }
            >
                {confirmTarget ? (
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
                        <div className="flex justify-between gap-4">
                            <dt className="text-light-muted-strong dark:text-gray-400">Total Lunas</dt>
                            <dd className="text-right font-semibold tabular-nums">
                                {formatMoney(confirmTarget.grand_total)}
                            </dd>
                        </div>
                    </dl>
                ) : null}
            </Modal>

            {notice ? (
                <Toast message={notice.message} tone={notice.tone} onClose={() => setNotice(null)} />
            ) : null}
        </div>
    );
}
