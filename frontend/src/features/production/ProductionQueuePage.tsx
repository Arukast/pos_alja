import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';

import { api } from '../../api/queries';
import type { ProductionQueueItem } from '../../api/types';
import { ResourceTable, type ResourceColumn } from '../../components/ResourceTable';
import { OrderStatusBadge } from '../../components/StatusBadge';
import { Badge } from '../../components/ui/Badge';
import { Button } from '../../components/ui/Button';
import { EmptyState } from '../../components/ui/EmptyState';
import { Input } from '../../components/ui/Input';
import { Select } from '../../components/ui/Select';
import { StatCard } from '../../components/ui/StatCard';
import { Toast } from '../../components/ui/Toast';
import { apiFetch } from '../../lib/api';
import { errorMessage } from '../../lib/errors';
import { formatDate } from '../../lib/dates';
import { formatQuantity } from '../../lib/money';
import { FailProductionModal } from './FailProductionModal';
import { ProductionWasteModal } from './ProductionWasteModal';
import { needsWasteReminder } from './wasteReminder';

interface ProductionSummary {
    queued: number;
    processing: number;
    completed_today: number;
    failed: number;
}

const actionColumnClass =
    'bg-light-surface border-light-border max-lg:sticky max-lg:right-0 max-lg:shadow-[-8px_0_12px_-10px_rgb(0_0_0/0.35)] border-l dark:border-surface-300 dark:bg-surface-700';

export function ProductionQueuePage() {
    const queryClient = useQueryClient();
    const [notice, setNotice] = useState<{
        message: string;
        tone: 'success' | 'error';
    } | null>(null);
    const [wasteOrder, setWasteOrder] = useState<ProductionQueueItem | null>(null);
    const [failOrder, setFailOrder] = useState<ProductionQueueItem | null>(null);
    const [statusFilter, setStatusFilter] = useState('');
    const [search, setSearch] = useState('');
    const trimmedSearch = search.trim();

    const summary = useQuery({
        queryKey: ['production', 'summary'],
        queryFn: () => apiFetch<ProductionSummary>('/production/summary'),
    });
    // Shares ResourceTable's default sort/page cache entry to show the list count in the card header.
    const list = useQuery({
        queryKey: ['production', 'queue', statusFilter, trimmedSearch, '', '', 1],
        queryFn: () =>
            api.productionQueue({
                page: 1,
                status: statusFilter || undefined,
                search: trimmedSearch || undefined,
            }),
    });

    const refresh = () => {
        void queryClient.invalidateQueries({ queryKey: ['production'] });
        void queryClient.invalidateQueries({ queryKey: ['dashboard'] });
    };

    const start = useMutation({
        mutationFn: (id: string) => api.startOrder(id),
        onSuccess: () => {
            refresh();
            setNotice({ message: 'Produksi dimulai dan stok telah dikurangi.', tone: 'success' });
        },
        onError: (error) => setNotice({ message: errorMessage(error), tone: 'error' }),
    });

    const complete = useMutation({
        mutationFn: (id: string) => api.completeOrder(id),
        onSuccess: () => {
            refresh();
            setNotice({ message: 'Pesanan ditandai selesai.', tone: 'success' });
        },
        onError: (error) => setNotice({ message: errorMessage(error), tone: 'error' }),
    });

    const reopen = useMutation({
        mutationFn: (id: string) => api.reopenOrder(id),
        onSuccess: () => {
            refresh();
            setNotice({ message: 'Pesanan dikembalikan ke antrean.', tone: 'success' });
        },
        onError: (error) => setNotice({ message: errorMessage(error), tone: 'error' }),
    });

    const columns: Array<ResourceColumn<ProductionQueueItem>> = [
        {
            header: 'Invoice',
            className: 'font-medium break-all sm:whitespace-nowrap',
            cell: (order) => (
                <>
                    {order.invoice?.invoice_number ?? '-'}
                    {needsWasteReminder(order) ? (
                        <span className="mt-1 block">
                            <Badge tone="warning">Belum ada bahan terbuang</Badge>
                        </span>
                    ) : null}
                    <span className="mt-1 block sm:hidden">
                        <OrderStatusBadge status={order.status} />
                    </span>
                    {order.file_name ? (
                        <span className="text-light-muted mt-1 block text-xs break-words sm:hidden">
                            {order.file_name}
                        </span>
                    ) : null}
                    <span className="text-light-muted mt-1 block text-xs whitespace-nowrap sm:hidden">
                        Tenggat:{' '}
                        {order.invoice?.deadline ? formatDate(order.invoice.deadline) : '-'}
                    </span>
                </>
            ),
        },
        {
            header: 'Pelanggan',
            className: 'hidden lg:table-cell',
            cell: (order) => order.invoice?.customer?.name ?? '-',
        },
        {
            header: 'Item',
            sortKey: 'file_name',
            className: 'hidden sm:table-cell',
            cell: (order) => (
                <span
                    className="block max-w-[8rem] truncate lg:max-w-none"
                    title={order.file_name ?? undefined}
                >
                    {order.file_name ?? '-'}
                </span>
            ),
        },
        {
            header: 'Jml',
            sortKey: 'quantity',
            className: 'text-right tabular-nums whitespace-nowrap',
            cell: (order) => order.quantity,
        },
        {
            header: 'Area',
            sortKey: 'area',
            className: 'hidden tabular-nums whitespace-nowrap lg:table-cell',
            cell: (order) => (Number(order.area) > 0 ? `${formatQuantity(order.area)} m²` : '-'),
        },
        {
            header: 'Operator',
            className: 'hidden lg:table-cell',
            cell: (order) => order.operator?.name ?? '-',
        },
        {
            header: 'Diterima',
            sortKey: 'ordered_at',
            className: 'hidden whitespace-nowrap xl:table-cell',
            cell: (order) => formatDate(order.ordered_at),
        },
        {
            header: 'Tenggat',
            className: 'hidden whitespace-nowrap sm:table-cell',
            cell: (order) => (order.invoice?.deadline ? formatDate(order.invoice.deadline) : '-'),
        },
        {
            header: 'Status',
            sortKey: 'status',
            className: 'hidden sm:table-cell',
            cell: (order) => <OrderStatusBadge status={order.status} />,
        },
        {
            header: 'Aksi',
            className: actionColumnClass,
            cell: (order) => {
                const invoiceNumber = order.invoice?.invoice_number ?? '-';
                const itemLabel = order.file_name ? `${invoiceNumber} ${order.file_name}` : invoiceNumber;

                return (
                    <div className="flex flex-col gap-1 sm:flex-row sm:flex-wrap sm:gap-2">
                        {order.status === 0 ? (
                            <Button
                                size="sm"
                                aria-label={`Mulai ${itemLabel}`}
                                loading={start.isPending && start.variables === order.id}
                                onClick={() => start.mutate(order.id)}
                            >
                                Mulai
                            </Button>
                        ) : null}
                        {order.status === 1 ? (
                            <Button
                                size="sm"
                                variant="secondary"
                                aria-label={`Selesaikan ${itemLabel}`}
                                loading={complete.isPending && complete.variables === order.id}
                                onClick={() => complete.mutate(order.id)}
                            >
                                Selesaikan
                            </Button>
                        ) : null}
                        {order.status === 1 ? (
                            <Button
                                size="sm"
                                variant="danger"
                                aria-label={`Gagal ${itemLabel}`}
                                onClick={() => setFailOrder(order)}
                            >
                                Gagal
                            </Button>
                        ) : null}
                        {order.status === 3 ? (
                            <Button
                                size="sm"
                                variant="secondary"
                                aria-label={`Proses Ulang ${itemLabel}`}
                                loading={reopen.isPending && reopen.variables === order.id}
                                onClick={() => reopen.mutate(order.id)}
                            >
                                Proses Ulang
                            </Button>
                        ) : null}
                        <Button
                            size="sm"
                            variant="secondary"
                            aria-label={`Bahan Terbuang ${itemLabel}`}
                            onClick={() => setWasteOrder(order)}
                        >
                            Bahan Terbuang
                        </Button>
                    </div>
                );
            },
        },
    ];

    return (
        <div className="space-y-6">
            <ResourceTable
                eyebrow="Produksi"
                title="Antrean Cetak"
                heading="Pekerjaan aktif"
                description="Antrean pekerjaan cetak diurutkan berdasarkan waktu masuk."
                queryKey={['production', 'queue', statusFilter, trimmedSearch]}
                queryFn={({ page, sort, direction }) =>
                    api.productionQueue({
                        page,
                        sort,
                        direction,
                        status: statusFilter || undefined,
                        search: trimmedSearch || undefined,
                    })
                }
                columns={columns}
                cardActions={
                    <>
                        <div className="grid w-full gap-3 sm:grid-cols-2">
                            <Select
                                label="Status antrean"
                                value={statusFilter}
                                onChange={(event) => setStatusFilter(event.target.value)}
                            >
                                <option value="">Semua status antrean</option>
                                <option value="0">Antre</option>
                                <option value="1">Diproses</option>
                                <option value="3">Gagal</option>
                            </Select>
                            <Input
                                label="Cari invoice atau pesanan"
                                placeholder="Nomor invoice, nama file, atau ID pesanan..."
                                value={search}
                                onChange={(event) => setSearch(event.target.value)}
                            />
                        </div>
                        {list.data ? (
                            <span className="bg-light-surface-2 text-light-muted-strong rounded-full px-2.5 py-1 text-[11px] font-semibold tabular-nums dark:bg-surface-600 dark:text-gray-300">
                                {list.data.meta.total} pekerjaan
                            </span>
                        ) : null}
                    </>
                }
                emptyMessage={
                    statusFilter !== '' || trimmedSearch !== ''
                        ? 'Belum ada pekerjaan yang cocok.'
                        : 'Belum ada pekerjaan dalam antrean.'
                }
            />

            {summary.isError ? (
                <EmptyState
                    title="Antrean cetak gagal dimuat"
                    description="Periksa koneksi lalu coba lagi."
                    action={
                        <Button variant="secondary" onClick={() => summary.refetch()}>
                            Coba lagi
                        </Button>
                    }
                />
            ) : (
                <div className="grid grid-cols-2 gap-4 xl:grid-cols-4">
                    <StatCard label="Antrean" value={summary.isSuccess ? String(summary.data.queued) : '—'} />
                    <StatCard label="Sedang Cetak" value={summary.isSuccess ? String(summary.data.processing) : '—'} />
                    <StatCard label="Selesai Hari Ini" value={summary.isSuccess ? String(summary.data.completed_today) : '—'} />
                    <StatCard label="Gagal" value={summary.isSuccess ? String(summary.data.failed) : '—'} />
                </div>
            )}

            {notice ? (
                <Toast message={notice.message} tone={notice.tone} onClose={() => setNotice(null)} />
            ) : null}
            {failOrder ? (
                <FailProductionModal
                    order={failOrder}
                    onClose={() => setFailOrder(null)}
                    onFailed={(failed) => {
                        setFailOrder(null);
                        setWasteOrder(failed);
                    }}
                />
            ) : null}
            {wasteOrder ? (
                <ProductionWasteModal order={wasteOrder} onClose={() => setWasteOrder(null)} />
            ) : null}
        </div>
    );
}
