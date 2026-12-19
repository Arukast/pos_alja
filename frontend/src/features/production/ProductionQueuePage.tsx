import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Check, PackageX, Play, RotateCcw, XCircle } from 'lucide-react';
import { useState, type KeyboardEvent } from 'react';

import { api } from '../../api/queries';
import type { ProductionQueueItem } from '../../api/types';
import { FileProofCard } from '../../components/orders/FileProofCard';
import { PipelineStepper } from '../../components/orders/PipelineStepper';
import { ResourceTable, type ResourceColumn } from '../../components/ResourceTable';
import { OrderStatusBadge, PriorityBadge } from '../../components/StatusBadge';
import { Badge } from '../../components/ui/Badge';
import { Button } from '../../components/ui/Button';
import { EmptyState } from '../../components/ui/EmptyState';
import { FilterGrid } from '../../components/ui/FilterBar';
import { SearchInput } from '../../components/ui/SearchInput';
import { Select } from '../../components/ui/Select';
import type { RowAction } from '../../components/ui/RowActions';
import { StatCard } from '../../components/ui/StatCard';
import { TruncatedText } from '../../components/ui/TruncatedText';
import { Toast } from '../../components/ui/Toast';
import { apiFetch } from '../../lib/api';
import { errorMessage } from '../../lib/errors';
import { formatDate } from '../../lib/dates';
import { formatQuantity } from '../../lib/money';
import { FailProductionModal } from './FailProductionModal';
import { ProductionWasteModal } from './ProductionWasteModal';

interface ProductionSummary {
    queued: number;
    waiting_payment: number;
    waiting_design: number;
    processing: number;
    completed_today: number;
    failed: number;
}

export type ProductionQueueTab = 'ready' | 'waiting';

function orderDeadline(order: ProductionQueueItem): string {
    return order.effective_deadline ?? order.invoice?.deadline ?? '-';
}

export function productionQueueFilters(
    tab: ProductionQueueTab,
    status: string,
    search: string
): { status: string | undefined; search: string | undefined; blocked?: number } {
    return {
        status: status || undefined,
        search: search || undefined,
        blocked: tab === 'waiting' ? 1 : undefined,
    };
}

export function ProductionQueuePage({ initialTab = 'ready' }: { initialTab?: ProductionQueueTab } = {}) {
    const queryClient = useQueryClient();
    const [notice, setNotice] = useState<{
        message: string;
        tone: 'success' | 'error';
    } | null>(null);
    const [wasteOrder, setWasteOrder] = useState<ProductionQueueItem | null>(null);
    const [failOrder, setFailOrder] = useState<ProductionQueueItem | null>(null);
    const [tab, setTab] = useState<ProductionQueueTab>(initialTab);
    const [statusFilter, setStatusFilter] = useState('');
    const [search, setSearch] = useState('');
    const trimmedSearch = search.trim();
    const filters = productionQueueFilters(tab, statusFilter, trimmedSearch);
    const queueKey = ['production', 'queue', tab, statusFilter, trimmedSearch];
    const panelId = 'production-queue-panel';
    const tabIds: Record<ProductionQueueTab, string> = {
        ready: 'production-tab-ready',
        waiting: 'production-tab-waiting',
    };

    const handleTabKeyDown = (
        event: KeyboardEvent<HTMLButtonElement>,
        current: ProductionQueueTab
    ) => {
        if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) {
            return;
        }

        event.preventDefault();
        const next =
            event.key === 'Home'
                ? 'ready'
                : event.key === 'End'
                  ? 'waiting'
                  : current === 'ready'
                    ? 'waiting'
                    : 'ready';
        setTab(next);
        document.getElementById(tabIds[next])?.focus();
    };

    const summary = useQuery({
        queryKey: ['production', 'summary'],
        queryFn: () => apiFetch<ProductionSummary>('/production/summary'),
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

    const renderActions = (order: ProductionQueueItem): RowAction[] => {
        if (!order.is_actionable) {
            return [];
        }

        const invoiceNumber = order.invoice?.invoice_number ?? '-';
        const itemLabel = order.file_name ? `${invoiceNumber} ${order.file_name}` : invoiceNumber;

        return [
            ...(order.status === 0
                ? [
                      {
                          key: 'mulai',
                          label: 'Mulai',
                          ariaLabel: `Mulai ${itemLabel}`,
                          icon: Play,
                          coarseSize: 'lg' as const,
                          loading: start.isPending && start.variables === order.id,
                          onSelect: () => start.mutate(order.id),
                      },
                  ]
                : []),
            ...(order.status === 1
                ? [
                      {
                          key: 'selesaikan',
                          label: 'Selesaikan',
                          ariaLabel: `Selesaikan ${itemLabel}`,
                          icon: Check,
                          coarseSize: 'lg' as const,
                          loading: complete.isPending && complete.variables === order.id,
                          onSelect: () => complete.mutate(order.id),
                      },
                      {
                          key: 'gagal',
                          label: 'Gagal',
                          ariaLabel: `Gagal ${itemLabel}`,
                          icon: XCircle,
                          coarseSize: 'lg' as const,
                          destructive: true,
                          onSelect: () => setFailOrder(order),
                      },
                  ]
                : []),
            ...(order.status === 3
                ? [
                      {
                          key: 'proses-ulang',
                          label: 'Proses Ulang',
                          ariaLabel: `Proses Ulang ${itemLabel}`,
                          icon: RotateCcw,
                          coarseSize: 'lg' as const,
                          loading: reopen.isPending && reopen.variables === order.id,
                          onSelect: () => reopen.mutate(order.id),
                      },
                  ]
                : []),
            {
                key: 'bahan-terbuang',
                label: 'Bahan Terbuang',
                ariaLabel: `Bahan Terbuang ${itemLabel}`,
                icon: PackageX,
                onSelect: () => setWasteOrder(order),
            },
        ];
    };

    const columns: Array<ResourceColumn<ProductionQueueItem>> = [
        {
            header: 'Invoice',
            className: 'font-medium break-all sm:whitespace-nowrap',
            cell: (order) => (
                <>
                    {order.invoice?.invoice_number ?? '-'}
                    {order.blocked_reasons.includes('payment') ? (
                        <span className="mt-1 block">
                            <Badge tone="warning">Menunggu pembayaran</Badge>
                        </span>
                    ) : null}
                    {order.blocked_reasons.includes('design') ? (
                        <span className="mt-1 block">
                            <Badge tone="info">Menunggu desain</Badge>
                        </span>
                    ) : null}
                    <span className="text-on-surface-variant mt-1 block text-xs">
                        {order.invoice?.customer?.name ?? '-'}
                    </span>
                    <span className="mt-1 block lg:hidden">
                        <OrderStatusBadge status={order.status} />
                    </span>
                    {order.file_name ? (
                        <div className="mt-1 block lg:hidden">
                            <FileProofCard fileName={order.file_name} compact />
                        </div>
                    ) : null}
                    <span className="mt-1 flex flex-wrap items-center gap-2 lg:hidden">
                        <PriorityBadge priority={order.priority} />
                    </span>
                    <span className="text-on-surface-variant mt-1 block text-xs whitespace-nowrap lg:hidden">
                        Tenggat: {formatDate(orderDeadline(order))}
                    </span>
                </>
            ),
        },
        {
            header: 'Item',
            sortKey: 'file_name',
            className: 'hidden xl:table-cell',
            cell: (order) => (
                <>
                    {order.file_name ? <FileProofCard fileName={order.file_name} compact /> : null}
                    {order.operator?.name ? (
                        <TruncatedText
                            text={order.operator.name}
                            className="text-on-surface-variant mt-1 max-w-[10rem] text-xs"
                        />
                    ) : null}
                    {!order.file_name && !order.operator?.name ? '-' : null}
                </>
            ),
        },
        {
            header: 'Jml',
            sortKey: 'quantity',
            subHeader: { label: 'Area', sortKey: 'area' },
            className: 'text-right tabular-nums whitespace-nowrap',
            cell: (order) => (
                <>
                    {order.quantity}
                    <span className="text-on-surface-variant block text-xs whitespace-nowrap">
                        {Number(order.area) > 0 ? `${formatQuantity(order.area)} m²` : '-'}
                    </span>
                </>
            ),
        },
        {
            header: 'Prioritas',
            sortKey: 'priority',
            className: 'hidden whitespace-nowrap lg:table-cell',
            cell: (order) => <PriorityBadge priority={order.priority} />,
        },
        {
            header: 'Tenggat',
            subHeader: { label: 'Diterima', sortKey: 'ordered_at' },
            className: 'hidden whitespace-nowrap lg:table-cell',
            cell: (order) => (
                <>
                    {formatDate(orderDeadline(order))}
                    <span className="text-on-surface-variant block text-xs whitespace-nowrap">
                        Diterima: {formatDate(order.ordered_at)}
                    </span>
                </>
            ),
        },
        {
            header: 'Status',
            sortKey: 'status',
            className: 'hidden lg:table-cell',
            cell: (order) => <OrderStatusBadge status={order.status} />,
        },
    ];

    return (
        <div className="space-y-6">
            <ResourceTable
                density="compact"
                eyebrow="Produksi"
                title="Antrean Cetak"
                heading="Pekerjaan aktif"
                description="Antrean pekerjaan cetak diurutkan berdasarkan prioritas, lalu tenggat, lalu waktu pembuatan."
                queryKey={queueKey}
                queryFn={({ page, sort, direction }) =>
                    api.productionQueue({
                        page,
                        sort,
                        direction,
                        ...filters,
                    })
                }
                columns={columns}
                actions={renderActions}
                rowLabel={(order) => {
                    const invoiceNumber = order.invoice?.invoice_number ?? '-';

                    return order.file_name ? `${invoiceNumber} ${order.file_name}` : invoiceNumber;
                }}
                cardBreakpoint="lg"
                panelId={panelId}
                panelLabelledBy={tabIds[tab]}
                rowClassName={(order) => (order.is_actionable ? undefined : 'opacity-60')}
                expandedRow={(order) => <PipelineStepper order={order} variant="full" />}
                cardActions={
                    <>
                        <div className="flex w-full flex-wrap gap-2" role="tablist" aria-label="Antrean produksi">
                            <Button
                                id={tabIds.ready}
                                role="tab"
                                size="sm"
                                aria-selected={tab === 'ready'}
                                aria-controls={panelId}
                                tabIndex={tab === 'ready' ? 0 : -1}
                                variant={tab === 'ready' ? 'primary' : 'secondary'}
                                onKeyDown={(event) => handleTabKeyDown(event, 'ready')}
                                onClick={() => setTab('ready')}
                            >
                                Siap Produksi{summary.isSuccess ? ` (${summary.data.queued})` : ''}
                            </Button>
                            <Button
                                id={tabIds.waiting}
                                role="tab"
                                size="sm"
                                aria-selected={tab === 'waiting'}
                                aria-controls={panelId}
                                tabIndex={tab === 'waiting' ? 0 : -1}
                                variant={tab === 'waiting' ? 'primary' : 'secondary'}
                                onKeyDown={(event) => handleTabKeyDown(event, 'waiting')}
                                onClick={() => setTab('waiting')}
                            >
                                Menunggu
                                {summary.isSuccess
                                    ? ` (${summary.data.waiting_payment + summary.data.waiting_design})`
                                    : ''}
                            </Button>
                        </div>
                        <FilterGrid className="sm:grid-cols-2">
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
                            <SearchInput
                                label="Cari invoice atau pesanan"
                                placeholder="Nomor invoice, nama file, atau ID pesanan..."
                                value={search}
                                onChange={(event) => setSearch(event.target.value)}
                            />
                        </FilterGrid>
                    </>
                }
                emptyMessage={
                    statusFilter !== '' || trimmedSearch !== ''
                        ? 'Belum ada pekerjaan yang cocok.'
                        : tab === 'waiting'
                          ? 'Belum ada pekerjaan yang menunggu.'
                          : 'Belum ada pekerjaan dalam antrean.'
                }
            />

            {summary.isError || (summary.isPaused && summary.data === undefined) ? (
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
                <div className="grid grid-cols-2 gap-4 xl:grid-cols-3">
                    <StatCard label="Antrean" value={summary.isSuccess ? String(summary.data.queued) : '—'} />
                    <StatCard label="Sedang Cetak" value={summary.isSuccess ? String(summary.data.processing) : '—'} />
                    <StatCard label="Selesai Hari Ini" value={summary.isSuccess ? String(summary.data.completed_today) : '—'} />
                    <StatCard label="Gagal" value={summary.isSuccess ? String(summary.data.failed) : '—'} />
                    <StatCard label="Menunggu Pembayaran" value={summary.isSuccess ? String(summary.data.waiting_payment) : '—'} />
                    <StatCard label="Menunggu Desain" value={summary.isSuccess ? String(summary.data.waiting_design) : '—'} />
                </div>
            )}

            {notice ? (
                <Toast message={notice.message} tone={notice.tone} onClose={() => setNotice(null)} />
            ) : null}
            {failOrder ? (
                <FailProductionModal
                    order={failOrder}
                    onClose={() => setFailOrder(null)}
                    onFailed={() => setFailOrder(null)}
                />
            ) : null}
            {wasteOrder ? (
                <ProductionWasteModal order={wasteOrder} onClose={() => setWasteOrder(null)} />
            ) : null}
        </div>
    );
}
