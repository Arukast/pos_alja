import { useMutation, useQueryClient } from '@tanstack/react-query';
import { Ban, PackageCheck } from 'lucide-react';
import { useState } from 'react';

import { api } from '../../api/queries';
import type { StockTransfer } from '../../api/types';
import { useAuth } from '../../auth/useAuth';
import { ResourceTable, type ResourceColumn } from '../../components/ResourceTable';
import { Badge, type BadgeTone } from '../../components/ui/Badge';
import { Button } from '../../components/ui/Button';
import { FilterBar } from '../../components/ui/FilterBar';
import { ConfirmDialog } from '../../components/ui/ConfirmDialog';
import type { RowAction } from '../../components/ui/RowActions';
import { Select } from '../../components/ui/Select';
import { useBranches } from '../../hooks/useBranches';
import { formatDate } from '../../lib/dates';
import { errorMessage } from '../../lib/errors';
import { transferStatusLabel } from '../../lib/labels';
import { formatMoney } from '../../lib/money';
import { quantityWithUnit } from '../../lib/units';
import { CancelStockTransferDialog } from './CancelStockTransferDialog';
import { CreateStockTransferModal } from './CreateStockTransferModal';

export interface StockTransferFilterState {
    status: string;
    branch: string;
}

const initialFilters: StockTransferFilterState = {
    status: '',
    branch: 'all',
};

// oxlint-disable-next-line react/only-export-components
export function stockTransferFilterParams(
    filters: StockTransferFilterState,
    isOwner: boolean
): Record<string, string | undefined> {
    return {
        ...(filters.status ? { status: filters.status } : {}),
        ...(isOwner ? { branch_id: filters.branch || 'all' } : {}),
    };
}

function transferStatusTone(status: StockTransfer['status']): BadgeTone {
    if (status === 'received') {
        return 'success';
    }

    if (status === 'cancelled') {
        return 'danger';
    }

    return 'warning';
}

function invalidateStockTransferQueries(queryClient: ReturnType<typeof useQueryClient>) {
    void queryClient.invalidateQueries({ queryKey: ['stock-transfers'] });
    void queryClient.invalidateQueries({ queryKey: ['materials'] });
    void queryClient.invalidateQueries({ queryKey: ['owner', 'materials'] });
    void queryClient.invalidateQueries({ queryKey: ['manager', 'materials'] });
    void queryClient.invalidateQueries({ queryKey: ['owner', 'ledgers'] });
    void queryClient.invalidateQueries({ queryKey: ['manager', 'ledgers'] });
    void queryClient.invalidateQueries({ queryKey: ['dashboard'] });
    void queryClient.invalidateQueries({ queryKey: ['inventory-valuation'] });
}

export function StockTransfersPage() {
    const { user } = useAuth();
    const isOwner = user?.role === 'owner';
    const isManager = user?.role === 'manager';
    const queryClient = useQueryClient();
    const [filters, setFilters] = useState<StockTransferFilterState>(initialFilters);
    const [createOpen, setCreateOpen] = useState(false);
    const [receiving, setReceiving] = useState<StockTransfer | null>(null);
    const [cancelling, setCancelling] = useState<StockTransfer | null>(null);
    const [receiveError, setReceiveError] = useState<string | null>(null);
    const branchesQuery = useBranches(isOwner);

    const filterParams = stockTransferFilterParams(filters, isOwner);
    const filtersSignature = JSON.stringify(filterParams);

    const receive = useMutation({
        mutationFn: (id: string) => api.receiveStockTransfer(id),
        onSuccess: () => {
            invalidateStockTransferQueries(queryClient);
            setReceiving(null);
            setReceiveError(null);
        },
        onError: (error) => {
            setReceiveError(errorMessage(error));
        },
    });

    const updateFilter = (patch: Partial<StockTransferFilterState>) => {
        setFilters((current) => ({ ...current, ...patch }));
    };

    const canReceive = (transfer: StockTransfer) =>
        transfer.status === 'in_transit' &&
        (isOwner ||
            (isManager &&
                user?.branch?.id !== undefined &&
                user.branch.id === transfer.destination_branch?.id));

    const canCancel = (transfer: StockTransfer) =>
        transfer.status === 'in_transit' &&
        (isOwner ||
            (isManager &&
                user?.branch?.id !== undefined &&
                user.branch.id === transfer.source_branch?.id));

    const columns: Array<ResourceColumn<StockTransfer>> = [
        {
            header: 'No. Transfer',
            sortKey: 'transfer_number',
            className: 'whitespace-nowrap',
            cell: (transfer) => transfer.transfer_number,
        },
        {
            header: 'Tanggal Kirim',
            sortKey: 'sent_at',
            className: 'whitespace-nowrap',
            cell: (transfer) => formatDate(transfer.sent_at),
        },
        {
            header: 'Asal',
            cell: (transfer) => transfer.source_branch?.name ?? '-',
        },
        {
            header: 'Tujuan',
            cell: (transfer) => transfer.destination_branch?.name ?? '-',
        },
        {
            header: 'Status',
            sortKey: 'status',
            cell: (transfer) => (
                <Badge tone={transferStatusTone(transfer.status)}>
                    {transferStatusLabel(transfer.status)}
                </Badge>
            ),
        },
        {
            header: 'Item',
            className: 'text-right tabular-nums whitespace-nowrap',
            cell: (transfer) => `${transfer.items.length} item`,
        },
    ];

    return (
        <>
            <ResourceTable
                eyebrow="Inventaris"
                title="Mutasi Stok"
                description="Kirim dan terima stok antar cabang."
                queryKey={['stock-transfers', filtersSignature]}
                queryFn={({ page, sort, direction }) =>
                    api.stockTransfers({ ...filterParams, page, sort, direction })
                }
                columns={columns}
                actions={(transfer): RowAction[] => [
                    ...(canReceive(transfer)
                        ? [
                              {
                                  key: 'terima',
                                  label: 'Terima',
                                  icon: PackageCheck,
                                  onSelect: () => {
                                      setReceiveError(null);
                                      setReceiving(transfer);
                                  },
                              },
                          ]
                        : []),
                    ...(canCancel(transfer)
                        ? [
                              {
                                  key: 'batalkan',
                                  label: 'Batalkan',
                                  icon: Ban,
                                  destructive: true,
                                  onSelect: () => setCancelling(transfer),
                              },
                          ]
                        : []),
                ]}
                cardActions={
                    <FilterBar
                        actions={
                            <Button size="sm" onClick={() => setCreateOpen(true)}>
                                Buat Mutasi
                            </Button>
                        }
                    >
                        <div className="w-full sm:w-48">
                            <Select
                                label="Status"
                                value={filters.status}
                                onChange={(event) =>
                                    updateFilter({ status: event.target.value })
                                }
                            >
                                <option value="">Semua</option>
                                <option value="in_transit">Dikirim</option>
                                <option value="received">Diterima</option>
                                <option value="cancelled">Dibatalkan</option>
                            </Select>
                        </div>
                        {isOwner ? (
                            <div className="w-full sm:w-48">
                                <Select
                                    label="Cabang"
                                    value={filters.branch}
                                    onChange={(event) =>
                                        updateFilter({ branch: event.target.value })
                                    }
                                >
                                    <option value="all">Semua cabang</option>
                                    {(branchesQuery.data?.data ?? []).map((branch) => (
                                        <option key={branch.id} value={branch.id}>
                                            {branch.name}
                                        </option>
                                    ))}
                                </Select>
                            </div>
                        ) : null}
                    </FilterBar>
                }
                emptyMessage="Belum ada mutasi stok yang cocok."
                expandedRow={(transfer) => (
                    <div className="max-sm:max-w-[18rem] space-y-2 py-1">
                        {transfer.items.length === 0 ? (
                            <p className="text-on-surface-variant break-words">
                                Tidak ada rincian item.
                            </p>
                        ) : (
                            <ul className="space-y-1">
                                {transfer.items.map((item) => (
                                    <li
                                        key={item.id}
                                        className="flex flex-col gap-0.5 sm:flex-row sm:flex-wrap sm:items-baseline sm:justify-between sm:gap-x-4"
                                    >
                                        <span className="font-medium break-words">
                                            {item.material?.name ?? '-'}
                                        </span>
                                        <span className="text-on-surface-variant text-xs tabular-nums break-words sm:text-right">
                                            {`${quantityWithUnit(item.quantity, item.material?.unit)} × ${formatMoney(item.unit_cost)}`}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        )}
                        <p className="text-on-surface-variant text-xs break-words">
                            {`Catatan: ${transfer.notes ?? '-'} · Dikirim oleh ${transfer.created_by?.name ?? '-'}`}
                        </p>
                        {transfer.received_at !== null ? (
                            <p className="text-on-surface-variant text-xs break-words">
                                {`Diterima: ${formatDate(transfer.received_at)}${transfer.received_by ? ` oleh ${transfer.received_by.name}` : ''}`}
                            </p>
                        ) : null}
                        {transfer.cancelled_at !== null ? (
                            <p className="text-xs break-words text-error">
                                {`Dibatalkan: ${formatDate(transfer.cancelled_at)}${transfer.cancelled_by ? ` oleh ${transfer.cancelled_by.name}` : ''} · Alasan pembatalan: ${transfer.cancel_reason ?? '-'}`}
                            </p>
                        ) : null}
                    </div>
                )}
            />

            {createOpen ? (
                <CreateStockTransferModal onClose={() => setCreateOpen(false)} />
            ) : null}

            {receiving ? (
                <ConfirmDialog
                    open
                    onClose={() => {
                        if (!receive.isPending) {
                            setReceiving(null);
                            setReceiveError(null);
                        }
                    }}
                    onConfirm={() => receive.mutate(receiving.id)}
                    title="Terima Mutasi Stok"
                    description={`Terima ${receiving.transfer_number} dari ${receiving.source_branch?.name ?? '-'}?`}
                    confirmLabel="Terima Stok"
                    confirmVariant="primary"
                    loading={receive.isPending}
                >
                    <div className="space-y-3">
                        <p className="text-on-surface-variant text-sm break-words">
                            Stok akan ditambahkan ke cabang tujuan dan biaya rata-rata
                            diperbarui.
                        </p>
                        {receiveError ? (
                            <p
                                role="alert"
                                className="rounded-button border border-error/20 bg-error-container px-3 py-2 text-body-sm text-on-error-container"
                            >
                                {receiveError}
                            </p>
                        ) : null}
                    </div>
                </ConfirmDialog>
            ) : null}

            {cancelling ? (
                <CancelStockTransferDialog
                    transfer={cancelling}
                    onClose={() => setCancelling(null)}
                />
            ) : null}
        </>
    );
}
