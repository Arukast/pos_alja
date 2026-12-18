import { useMutation, useQuery, useQueryClient, type QueryClient } from '@tanstack/react-query';
import { Ban, PackageCheck } from 'lucide-react';
import { useState } from 'react';

import { api, type ReceiveOutsourcePayload } from '../../api/queries';
import type { OutsourceQueueItem } from '../../api/types';
import { useAuth } from '../../auth/useAuth';
import { FileProofCard } from '../../components/orders/FileProofCard';
import { ResourceTable, type ResourceColumn } from '../../components/ResourceTable';
import { Badge, type BadgeTone } from '../../components/ui/Badge';
import { Button } from '../../components/ui/Button';
import { ConfirmDialog } from '../../components/ui/ConfirmDialog';
import { Input } from '../../components/ui/Input';
import { SearchInput } from '../../components/ui/SearchInput';
import { FilterGrid } from '../../components/ui/FilterBar';
import { Modal } from '../../components/ui/Modal';
import type { RowAction } from '../../components/ui/RowActions';
import { Select } from '../../components/ui/Select';
import { Textarea } from '../../components/ui/Textarea';
import { Toast, type ToastTone } from '../../components/ui/Toast';
import { useBranches } from '../../hooks/useBranches';
import { cn } from '../../lib/cn';
import { formatDateTime } from '../../lib/dates';
import { errorMessage, mapApiErrors } from '../../lib/errors';
import { formatMoney } from '../../lib/money';
import {
    buildReceiveOutsourcePayload,
    validateReceiveOutsourceForm,
} from '../orders/OutsourceDialogs';

export type OutsourceStatusFilter = 'at_vendor' | 'received' | 'all';

export interface OutsourceQueueFilterValues {
    outsourceStatus: OutsourceStatusFilter;
    search: string;
    supplierId: string;
    branchId?: string;
}

export interface OutsourceQueueTableParams {
    page: number;
    sort?: string;
    direction?: 'asc' | 'desc';
}

export function buildOutsourceQueueParams(
    filters: OutsourceQueueFilterValues,
    table: OutsourceQueueTableParams,
    isOwner = false
): Record<string, string | number> {
    const params: Record<string, string | number> = {
        page: table.page,
        outsource_status: filters.outsourceStatus,
    };

    if (table.sort) {
        params.sort = table.sort;
    }

    if (table.direction) {
        params.direction = table.direction;
    }

    const search = filters.search.trim();

    if (search !== '') {
        params.search = search;
    }

    const supplierId = filters.supplierId.trim();

    if (supplierId !== '') {
        params.supplier_id = supplierId;
    }

    const branchId = (filters.branchId ?? '').trim();

    if (isOwner && branchId !== '' && branchId !== 'all') {
        params.branch_id = branchId;
    }

    return params;
}

export function outsourceQueueEmptyMessage(status: OutsourceStatusFilter): string {
    if (status === 'received') {
        return 'Belum ada pesanan makloon yang sudah diterima dari vendor.';
    }

    if (status === 'all') {
        return 'Belum ada riwayat makloon.';
    }

    return 'Belum ada pesanan makloon yang menunggu vendor.';
}

const statusOptions: Array<{ value: OutsourceStatusFilter; label: string }> = [
    { value: 'at_vendor', label: 'Menunggu Vendor' },
    { value: 'received', label: 'Sudah Diterima' },
    { value: 'all', label: 'Semua' },
];

const statusBadges: Record<
    NonNullable<OutsourceQueueItem['outsource_status']>,
    { label: string; tone: BadgeTone }
> = {
    at_vendor: { label: 'Dikirim ke Makloon', tone: 'secondary' },
    received: { label: 'Diterima', tone: 'success' },
    cancelled: { label: 'Dibatalkan', tone: 'neutral' },
};

function OutsourceStatusBadge({ status }: { status: OutsourceQueueItem['outsource_status'] }) {
    const badge = status ? statusBadges[status] : null;

    return <Badge tone={badge?.tone ?? 'neutral'}>{badge?.label ?? '-'}</Badge>;
}

function itemLabel(item: OutsourceQueueItem): string {
    const product = item.product?.trim();
    const fileName = item.file_name?.trim();

    if (product && fileName && product !== fileName) {
        return `${product} (${fileName})`;
    }

    return product || fileName || 'Item';
}

function invalidateOutsourceQueries(queryClient: QueryClient): void {
    void queryClient.invalidateQueries({ queryKey: ['outsource'] });
    void queryClient.invalidateQueries({ queryKey: ['orders'] });
    void queryClient.invalidateQueries({ queryKey: ['invoice'] });
    void queryClient.invalidateQueries({ queryKey: ['dashboard'] });
}

function ReceiveOutsourceModal({
    item,
    onClose,
    onCompleted,
}: {
    item: OutsourceQueueItem;
    onClose: () => void;
    onCompleted: (message: string) => void;
}) {
    const queryClient = useQueryClient();
    const [actualCost, setActualCost] = useState('');
    const [notes, setNotes] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [notice, setNotice] = useState<string | null>(null);

    const mutation = useMutation({
        mutationFn: (payload: ReceiveOutsourcePayload) =>
            api.receiveOutsource(item.order_id, payload),
        onSuccess: () => {
            invalidateOutsourceQueries(queryClient);
            onCompleted('Pesanan makloon ditandai sudah diterima dari vendor.');
        },
        onError: (mutationError) => {
            setErrors(mapApiErrors(mutationError));
            setNotice(errorMessage(mutationError));
        },
    });

    const submit = () => {
        const validationErrors = validateReceiveOutsourceForm(actualCost);

        if (Object.keys(validationErrors).length > 0) {
            setErrors(validationErrors);
            setNotice(null);

            return;
        }

        setErrors({});
        setNotice(null);
        mutation.mutate(buildReceiveOutsourcePayload(actualCost, notes));
    };

    const description = item.outsource_vendor_name
        ? `${itemLabel(item)} — ${item.outsource_vendor_name}`
        : itemLabel(item);

    return (
        <Modal
            open
            onClose={onClose}
            title="Terima dari Vendor"
            description={description}
            footer={
                <>
                    <Button variant="secondary" onClick={onClose}>
                        Batal
                    </Button>
                    <Button loading={mutation.isPending} onClick={submit}>
                        Terima dari Vendor
                    </Button>
                </>
            }
        >
            <div className="space-y-4">
                {notice ? (
                    <p
                        role="alert"
                        className="rounded-button border border-error/20 bg-error-container px-3 py-2 text-body-sm text-on-error-container"
                    >
                        {notice}
                    </p>
                ) : null}

                <p className="text-on-surface-variant text-sm">
                    Tandai pesanan sudah diterima dari vendor dan selesai diproduksi.
                </p>

                <Input
                    label="Biaya aktual"
                    type="number"
                    min="0"
                    step="0.01"
                    inputMode="decimal"
                    className="text-right tabular-nums"
                    value={actualCost}
                    error={errors.actual_cost}
                    hint="Opsional. Kosongkan jika biaya makloon tidak berubah."
                    onChange={(event) => {
                        setActualCost(event.target.value);
                        setErrors((current) => ({ ...current, actual_cost: '' }));
                        setNotice(null);
                    }}
                />

                <Textarea
                    label="Catatan"
                    maxLength={500}
                    hint="Opsional."
                    value={notes}
                    error={errors.notes}
                    onChange={(event) => {
                        setNotes(event.target.value);
                        setErrors((current) => ({ ...current, notes: '' }));
                        setNotice(null);
                    }}
                />
            </div>
        </Modal>
    );
}

function CancelOutsourceDialog({
    item,
    onClose,
    onCompleted,
}: {
    item: OutsourceQueueItem;
    onClose: () => void;
    onCompleted: (message: string) => void;
}) {
    const queryClient = useQueryClient();
    const [notice, setNotice] = useState<string | null>(null);

    const mutation = useMutation({
        mutationFn: () => api.cancelOutsource(item.order_id),
        onSuccess: () => {
            invalidateOutsourceQueries(queryClient);
            onCompleted('Makloon dibatalkan dan dikembalikan ke antrean produksi internal.');
        },
        onError: (mutationError) => setNotice(errorMessage(mutationError)),
    });

    return (
        <ConfirmDialog
            open
            onClose={onClose}
            onConfirm={() => mutation.mutate()}
            title="Batalkan Makloon"
            description={`Kembalikan ${itemLabel(item)} ke antrean produksi internal?`}
            confirmLabel="Batalkan Makloon"
            loading={mutation.isPending}
        >
            {notice ? (
                <p
                    role="alert"
                    className="rounded-button border border-error/20 bg-error-container px-3 py-2 text-body-sm text-on-error-container"
                >
                    {notice}
                </p>
            ) : null}
        </ConfirmDialog>
    );
}

function queueColumns(isOwner: boolean): Array<ResourceColumn<OutsourceQueueItem>> {
    return [
        {
            header: 'Invoice',
            className: 'font-medium [overflow-wrap:anywhere]',
            cell: (item) => (
                <>
                    <span className="font-medium">{item.invoice_number ?? '-'}</span>
                    <div className="text-on-surface-variant mt-1 space-y-1 text-xs lg:hidden">
                        <p className="min-w-0 break-words">{item.customer?.name ?? '-'}</p>
                        {isOwner ? (
                            <p className="min-w-0 break-words">Cabang: {item.branch?.name ?? '-'}</p>
                        ) : null}
                        <p className="min-w-0 break-words">{itemLabel(item)}</p>
                        <p className="min-w-0 break-words">{item.outsource_vendor_name ?? '-'}</p>
                        <p className="tabular-nums">
                            Biaya: {item.outsource_cost ? formatMoney(item.outsource_cost) : '-'}
                        </p>
                        <p>Dikirim: {formatDateTime(item.outsource_sent_at ?? '')}</p>
                        <p>Diterima: {formatDateTime(item.outsource_received_at ?? '')}</p>
                        <p>
                            <OutsourceStatusBadge status={item.outsource_status} />
                        </p>
                    </div>
                </>
            ),
        },
        {
            header: 'Pelanggan',
            className: 'hidden lg:table-cell',
            cell: (item) => item.customer?.name ?? '-',
        },
        ...(isOwner
            ? [{
                header: 'Cabang',
                className: 'hidden [overflow-wrap:anywhere] lg:table-cell',
                cell: (item: OutsourceQueueItem) => item.branch?.name ?? '-',
            }]
            : []),
        {
            header: 'Item',
            sortKey: 'file_name',
            className: 'hidden [overflow-wrap:anywhere] lg:table-cell',
            cell: (item) => (
                <>
                    <p>{item.product ?? 'Item'}</p>
                    {item.file_name ? (
                        <FileProofCard fileName={item.file_name} compact />
                    ) : null}
                </>
            ),
        },
        {
            header: 'Vendor',
            className: 'hidden [overflow-wrap:anywhere] lg:table-cell',
            cell: (item) => item.outsource_vendor_name ?? '-',
        },
        {
            header: 'Biaya',
            className: 'hidden text-right whitespace-nowrap tabular-nums lg:table-cell',
            cell: (item) => (item.outsource_cost ? formatMoney(item.outsource_cost) : '-'),
        },
        {
            header: 'Dikirim',
            sortKey: 'outsource_sent_at',
            className: 'hidden whitespace-nowrap lg:table-cell',
            cell: (item) => formatDateTime(item.outsource_sent_at ?? ''),
        },
        {
            header: 'Diterima',
            className: 'hidden whitespace-nowrap lg:table-cell',
            cell: (item) => formatDateTime(item.outsource_received_at ?? ''),
        },
        {
            header: 'Status',
            className: 'hidden lg:table-cell',
            cell: (item) => <OutsourceStatusBadge status={item.outsource_status} />,
        },
    ];
}

export function OutsourceQueuePage() {
    const { user } = useAuth();
    const isOwner = user?.role === 'owner';
    const branchesQuery = useBranches(isOwner);
    const branches = (branchesQuery.data?.data ?? []).filter(
        (branch) => branch.is_active !== false
    );
    const [search, setSearch] = useState('');
    const [outsourceStatus, setOutsourceStatus] = useState<OutsourceStatusFilter>('at_vendor');
    const [supplierId, setSupplierId] = useState('');
    const [branchId, setBranchId] = useState('all');
    const [receiveTarget, setReceiveTarget] = useState<OutsourceQueueItem | null>(null);
    const [cancelTarget, setCancelTarget] = useState<OutsourceQueueItem | null>(null);
    const [notice, setNotice] = useState<{ message: string; tone: ToastTone } | null>(null);

    const trimmedSearch = search.trim();
    const activeBranchId = isOwner ? branchId : '';
    const columns = queueColumns(isOwner);

    const suppliersQuery = useQuery({
        queryKey: ['suppliers', 'outsource-filter'],
        queryFn: () => api.suppliers({ is_active: 1, per_page: 100 }),
    });
    const suppliers = (suppliersQuery.data?.data ?? []).filter(
        (supplier) => supplier.is_active !== false
    );

    return (
        <div className="min-w-0 space-y-6">
            <ResourceTable
                density="compact"
                eyebrow="Manajemen"
                title="Makloon / Vendor Luar"
                description="Pesanan yang dikirim ke vendor luar dan status penerimaannya."
                queryKey={isOwner
                    ? ['outsource', 'queue', outsourceStatus, trimmedSearch, supplierId, activeBranchId]
                    : ['outsource', 'queue', outsourceStatus, trimmedSearch, supplierId]}
                queryFn={({ page, sort, direction }) =>
                    api.outsourceQueue(
                        buildOutsourceQueueParams(
                            {
                                outsourceStatus,
                                search: trimmedSearch,
                                supplierId,
                                branchId: activeBranchId,
                            },
                            { page, sort, direction },
                            isOwner
                        )
                    )
                }
                columns={columns}
                actions={(item): RowAction[] => {
                    if (item.outsource_status !== 'at_vendor') {
                        return [];
                    }

                    return [
                        {
                            key: 'terima-dari-vendor',
                            label: 'Terima dari Vendor',
                            icon: PackageCheck,
                            onSelect: () => setReceiveTarget(item),
                        },
                        {
                            key: 'batalkan-makloon',
                            label: 'Batalkan Makloon',
                            icon: Ban,
                            destructive: true,
                            onSelect: () => setCancelTarget(item),
                        },
                    ];
                }}
                rowLabel={(item) => item.invoice_number ?? '-'}
                cardBreakpoint="lg"
                cardActions={
                    <FilterGrid
                        className={cn(
                            'sm:grid-cols-2',
                            isOwner
                                ? 'lg:grid-cols-[minmax(0,1fr)_160px_180px_180px]'
                                : 'lg:grid-cols-[minmax(0,1fr)_180px_200px]'
                        )}
                    >
                        <SearchInput
                            label="Cari invoice, pelanggan, atau vendor"
                            placeholder="Nomor invoice, nama, atau vendor..."
                            value={search}
                            onChange={(event) => setSearch(event.target.value)}
                        />
                        <Select
                            label="Status makloon"
                            value={outsourceStatus}
                            onChange={(event) => {
                                const value = event.target.value;

                                setOutsourceStatus(
                                    value === 'received' || value === 'all'
                                        ? value
                                        : 'at_vendor'
                                );
                            }}
                        >
                            {statusOptions.map((option) => (
                                <option key={option.value} value={option.value}>
                                    {option.label}
                                </option>
                            ))}
                        </Select>
                        <Select
                            label="Pemasok"
                            value={supplierId}
                            onChange={(event) => setSupplierId(event.target.value)}
                        >
                            <option value="">Semua pemasok</option>
                            {suppliers.map((supplier) => (
                                <option key={supplier.id} value={supplier.id}>
                                    {supplier.name}
                                </option>
                            ))}
                        </Select>
                        {isOwner ? (
                            <Select
                                label="Cabang"
                                value={branchId}
                                onChange={(event) => setBranchId(event.target.value)}
                            >
                                <option value="all">Semua Cabang</option>
                                {branches.map((branch) => (
                                    <option key={branch.id} value={branch.id}>
                                        {branch.name}
                                    </option>
                                ))}
                            </Select>
                        ) : null}
                    </FilterGrid>
                }
                emptyMessage={outsourceQueueEmptyMessage(outsourceStatus)}
            />

            {receiveTarget ? (
                <ReceiveOutsourceModal
                    key={receiveTarget.id}
                    item={receiveTarget}
                    onClose={() => setReceiveTarget(null)}
                    onCompleted={(message) => {
                        setReceiveTarget(null);
                        setNotice({ message, tone: 'success' });
                    }}
                />
            ) : null}

            {cancelTarget ? (
                <CancelOutsourceDialog
                    key={cancelTarget.id}
                    item={cancelTarget}
                    onClose={() => setCancelTarget(null)}
                    onCompleted={(message) => {
                        setCancelTarget(null);
                        setNotice({ message, tone: 'success' });
                    }}
                />
            ) : null}

            {notice ? (
                <Toast
                    message={notice.message}
                    tone={notice.tone}
                    onClose={() => setNotice(null)}
                />
            ) : null}
        </div>
    );
}
