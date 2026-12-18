import { useMutation, useQueryClient } from '@tanstack/react-query';
import { PackageCheck, ReceiptText } from 'lucide-react';
import { useState } from 'react';
import { useNavigate } from 'react-router';

import { api } from '../../api/queries';
import type { Invoice, Order } from '../../api/types';
import { ResourceTable, type ResourceColumn } from '../../components/ResourceTable';
import { PickupStatusBadge } from '../../components/StatusBadge';
import { whatsAppRowAction } from '../../components/WhatsAppButton';
import type { RowAction } from '../../components/ui/RowActions';
import { Badge } from '../../components/ui/Badge';
import { Button } from '../../components/ui/Button';
import { Checkbox } from '../../components/ui/Checkbox';
import { FilterGrid } from '../../components/ui/FilterBar';
import { Input } from '../../components/ui/Input';
import { SearchInput } from '../../components/ui/SearchInput';
import { Modal } from '../../components/ui/Modal';
import { Select } from '../../components/ui/Select';
import { Toast, type ToastTone } from '../../components/ui/Toast';
import { formatDate, formatDateTime } from '../../lib/dates';
import { errorMessage } from '../../lib/errors';
import { formatMoney } from '../../lib/money';
import { waOrderReadyMessage } from '../../lib/whatsapp';
import { DeliveryEditForm } from '../orders/OrdersPage';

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

/**
 * Pickup is allowed only for a fully paid invoice with at least one completed item
 * still waiting to be picked up. Partial pickup keeps the invoice open until the last item.
 */
export function pickupEligibility(invoice: Invoice): { allowed: boolean; hint: string | null } {
    if (invoice.status !== 2) {
        return {
            allowed: false,
            hint: 'Hanya invoice yang sudah lunas yang dapat diambil',
        };
    }

    if (invoice.pickup_status === 1) {
        return { allowed: false, hint: null };
    }

    const orders = invoice.orders ?? [];

    if (orders.some((order) => order.status === 2 && order.pickup_status === 0)) {
        return { allowed: true, hint: null };
    }

    return { allowed: false, hint: 'Menunggu produksi selesai' };
}

function orderItemLabel(order: Order): string {
    const product = order.product?.trim();
    const fileName = order.file_name?.trim();

    if (product && fileName && product !== fileName) {
        return `${product} (${fileName})`;
    }

    return product || fileName || 'Item';
}

function hasReadyOrder(invoice: Invoice): boolean {
    return (invoice.orders ?? []).some(
        (order) => order.status === 2 && order.pickup_status === 0
    );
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
 * serta menandai item pesanan yang sudah selesai sebagai sudah diambil melalui
 * dialog konfirmasi tanpa mengubah item pesanan.
 */
export function CashierPickupPage({
    initialPickupStatus = 'pending',
}: {
    initialPickupStatus?: 'pending' | 0 | 1 | 2;
} = {}) {
    const navigate = useNavigate();
    const queryClient = useQueryClient();
    const [search, setSearch] = useState('');
    const [pickupStatus, setPickupStatus] = useState<'pending' | 0 | 1 | 2>(initialPickupStatus);
    const [confirmTarget, setConfirmTarget] = useState<Invoice | null>(null);
    const [pickupAt, setPickupAt] = useState(defaultPickupAt);
    const [selectedOrderIds, setSelectedOrderIds] = useState<string[]>([]);
    const [notice, setNotice] = useState<NoticeState | null>(null);

    const trimmedSearch = search.trim();
    const confirmEligibility = confirmTarget ? pickupEligibility(confirmTarget) : null;
    const confirmOrders = confirmTarget?.orders ?? [];
    const remainingOrders = confirmOrders.filter((order) => order.pickup_status === 0);
    const pickableOrderIds = remainingOrders
        .filter((order) => order.status === 2)
        .map((order) => order.id);
    const selectedIds = selectedOrderIds.filter((id) => pickableOrderIds.includes(id));
    const allRemainingCompleted =
        remainingOrders.length > 0 && remainingOrders.every((order) => order.status === 2);

    const closeConfirm = () => {
        setConfirmTarget(null);
        setSelectedOrderIds([]);
    };

    const openConfirm = (invoice: Invoice) => {
        setPickupAt(defaultPickupAt());
        setSelectedOrderIds([]);
        setConfirmTarget(invoice);
    };

    const toggleOrder = (orderId: string, checked: boolean) => {
        setSelectedOrderIds((current) => {
            if (!checked) {
                return current.filter((id) => id !== orderId);
            }

            return current.includes(orderId) ? current : [...current, orderId];
        });
    };

    const pickup = useMutation({
        mutationFn: ({
            id,
            pickupAt: value,
            orderIds,
        }: {
            id: string;
            pickupAt: string;
            orderIds?: string[];
        }) => {
            const payload = buildPickupPayload(value);

            return api.pickup(
                id,
                orderIds && orderIds.length > 0
                    ? { ...(payload ?? {}), order_ids: orderIds }
                    : payload
            );
        },
        onSuccess: (response) => {
            void queryClient.invalidateQueries({ queryKey: ['cashier', 'pickup'] });
            void queryClient.invalidateQueries({ queryKey: ['cashier', 'invoices'] });
            void queryClient.invalidateQueries({ queryKey: ['designer', 'invoices'] });
            void queryClient.invalidateQueries({ queryKey: ['invoices'] });
            void queryClient.invalidateQueries({ queryKey: ['dashboard'] });
            setConfirmTarget(null);
            setSelectedOrderIds([]);
            setNotice({
                message:
                    response.invoice.pickup_status === 2
                        ? `Pesanan ${response.invoice.invoice_number} ditandai diambil sebagian.`
                        : `Pesanan ${response.invoice.invoice_number} ditandai sudah diambil pada ${formatDateTime(
                              response.invoice.pickup_date ?? ''
                          )}.`,
                tone: 'success',
            });
        },
        onError: (error) => {
            setConfirmTarget(null);
            setSelectedOrderIds([]);
            setNotice({ message: errorMessage(error), tone: 'error' });
        },
    });

    const submitPickup = (orderIds?: string[]) => {
        if (!confirmTarget || !confirmEligibility?.allowed) {
            return;
        }

        if (isPickupInFuture(pickupAt)) {
            setNotice({
                message: 'Waktu pengambilan tidak boleh di masa depan.',
                tone: 'error',
            });

            return;
        }

        pickup.mutate({ id: confirmTarget.id, pickupAt, orderIds });
    };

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
                    <span className="text-on-surface-variant mt-1 block text-xs whitespace-nowrap sm:hidden">
                        {pickupStatus === 1
                            ? `Diambil: ${formatDateTime(invoice.pickup_date ?? '')}`
                            : `Tenggat: ${formatDate(invoice.deadline ?? '-')}`}
                    </span>
                    <span className="text-on-surface-variant mt-1 block text-xs whitespace-nowrap sm:hidden">
                        Dibayar: {formatMoney(invoice.grand_total)}
                    </span>
                    {!pickupEligibility(invoice).allowed && pickupEligibility(invoice).hint ? (
                        <span className="mt-1 block">
                            <Badge tone="warning">{pickupEligibility(invoice).hint}</Badge>
                        </span>
                    ) : null}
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
                        <p className="text-on-surface-variant text-xs">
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
                density="compact"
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
                actions={(invoice): RowAction[] => {
                    const eligibility = pickupEligibility(invoice);
                    const orderReady = hasReadyOrder(invoice);
                    const readyAction =
                        orderReady && invoice.customer?.phone
                            ? whatsAppRowAction({
                                  phone: invoice.customer.phone,
                                  label: 'Pesanan Selesai',
                                  key: 'pesanan-selesai',
                                  message: waOrderReadyMessage({
                                      invoiceNumber: invoice.invoice_number,
                                      customerName: invoice.customer.name,
                                      deliveryMethod: invoice.delivery_method,
                                      branchName: invoice.branch?.name,
                                      deliveryCourier: invoice.delivery_courier,
                                      deliveryTrackingNumber: invoice.delivery_tracking_number,
                                  }),
                              })
                            : null;

                    return [
                        ...(eligibility.allowed
                            ? [
                                  {
                                      key: 'tandai-diambil',
                                      label: 'Tandai diambil',
                                      icon: PackageCheck,
                                      loading:
                                          pickup.isPending && pickup.variables?.id === invoice.id,
                                      onSelect: () => openConfirm(invoice),
                                  },
                              ]
                            : eligibility.hint
                              ? [
                                    {
                                        key: 'tandai-diambil',
                                        label: 'Tandai diambil',
                                        tooltip: eligibility.hint,
                                        icon: PackageCheck,
                                        disabled: true,
                                    },
                                ]
                              : []),
                        ...(readyAction ? [readyAction] : []),
                        {
                            key: 'nota',
                            label: 'Nota',
                            icon: ReceiptText,
                            onSelect: () => navigate(`/orders/${invoice.id}/receipt`),
                        },
                    ];
                }}
                rowLabel={(invoice) => invoice.invoice_number}
                cardActions={
                    <FilterGrid className="sm:grid-cols-[minmax(0,1fr)_220px]">
                        <SearchInput
                            label="Cari invoice atau pelanggan"
                            placeholder="Nomor invoice, nama, atau telepon..."
                            value={search}
                            onChange={(event) => setSearch(event.target.value)}
                        />
                        <Select
                            label="Status pengambilan"
                            value={String(pickupStatus)}
                            onChange={(event) => {
                                const value = event.target.value;
                                const next: 'pending' | 0 | 1 | 2 =
                                    value === 'pending'
                                        ? 'pending'
                                        : value === '1'
                                          ? 1
                                          : value === '2'
                                            ? 2
                                            : 0;

                                setPickupStatus(next);
                            }}
                        >
                            <option value="pending">Belum Diambil / Diambil Sebagian</option>
                            <option value="0">Belum Diambil</option>
                            <option value="2">Diambil Sebagian</option>
                            <option value="1">Sudah Diambil</option>
                        </Select>
                    </FilterGrid>
                }
                emptyMessage={
                    pickupStatus === 1
                        ? 'Belum ada riwayat pesanan yang sudah diambil.'
                        : pickupStatus === 2
                          ? 'Belum ada pesanan yang diambil sebagian.'
                          : 'Belum ada pesanan menunggu pengambilan.'
                }
            />

            <Modal
                open={confirmTarget !== null}
                onClose={closeConfirm}
                size="md"
                title="Konfirmasi Pengambilan"
                description={confirmTarget?.invoice_number}
                footer={
                    <>
                        <Button variant="secondary" onClick={closeConfirm}>
                            Batal
                        </Button>
                        {allRemainingCompleted ? (
                            <Button
                                variant="secondary"
                                loading={pickup.isPending}
                                disabled={!confirmEligibility?.allowed}
                                onClick={() => submitPickup()}
                            >
                                Ambil Semua
                            </Button>
                        ) : null}
                        <Button
                            loading={pickup.isPending}
                            disabled={!confirmEligibility?.allowed || selectedIds.length === 0}
                            onClick={() => submitPickup(selectedIds)}
                        >
                            Ambil Item Terpilih
                        </Button>
                    </>
                }
            >
                {confirmTarget ? (
                    <div className="space-y-4">
                        <dl className="border-outline-variant bg-surface-container space-y-2 rounded-xl border px-4 py-3 text-sm">
                            <div className="flex justify-between gap-4">
                                <dt className="text-on-surface-variant">Pelanggan</dt>
                                <dd className="text-right font-medium">
                                    {confirmTarget.customer?.name ?? '-'}
                                </dd>
                            </div>
                            {confirmTarget.customer?.phone ? (
                                <div className="flex justify-between gap-4">
                                    <dt className="text-on-surface-variant">Telepon</dt>
                                    <dd className="text-right">{confirmTarget.customer.phone}</dd>
                                </div>
                            ) : null}
                            {Number(confirmTarget.priority_fee) > 0 ? (
                                <div className="flex justify-between gap-4">
                                    <dt className="text-on-surface-variant">Biaya prioritas</dt>
                                    <dd className="text-right font-semibold tabular-nums">
                                        {formatMoney(confirmTarget.priority_fee)}
                                    </dd>
                                </div>
                            ) : null}
                            <div className="flex justify-between gap-4">
                                <dt className="text-on-surface-variant">Total Lunas</dt>
                                <dd className="text-right font-semibold tabular-nums">
                                    {formatMoney(confirmTarget.grand_total)}
                                </dd>
                            </div>
                        </dl>
                        {confirmTarget.status !== 3 ? (
                            <DeliveryEditForm key={confirmTarget.id} invoice={confirmTarget} />
                        ) : null}
                        {confirmOrders.length > 0 ? (
                            <div className="space-y-2">
                                <p className="text-on-surface-variant text-[10px] font-semibold uppercase tracking-wider">
                                    Item pesanan
                                </p>
                                <ul className="space-y-2">
                                    {confirmOrders.map((order) => {
                                        const label = orderItemLabel(order);

                                        if (order.pickup_status === 1) {
                                            return (
                                                <li
                                                    key={order.id}
                                                    className="border-outline-variant flex items-center justify-between gap-3 rounded-xl border px-3 py-2 text-sm"
                                                >
                                                    <span className="min-w-0 break-words">{label}</span>
                                                    <Badge tone="success">Sudah diambil</Badge>
                                                </li>
                                            );
                                        }

                                        if (order.status === 2) {
                                            return (
                                                <li
                                                    key={order.id}
                                                    className="border-outline-variant rounded-xl border px-3 py-1"
                                                >
                                                    <Checkbox
                                                        label={label}
                                                        checked={selectedIds.includes(order.id)}
                                                        onChange={(event) =>
                                                            toggleOrder(order.id, event.target.checked)
                                                        }
                                                    />
                                                </li>
                                            );
                                        }

                                        return (
                                            <li
                                                key={order.id}
                                                className="border-outline-variant flex items-center justify-between gap-3 rounded-xl border px-3 py-2 text-sm"
                                            >
                                                <span className="min-w-0 break-words">{label}</span>
                                                <Badge tone="warning">Belum selesai</Badge>
                                            </li>
                                        );
                                    })}
                                </ul>
                            </div>
                        ) : null}
                        {confirmEligibility?.hint ? (
                            <p className="rounded-button border border-warning/20 bg-warning-container px-4 py-3 text-body-sm font-medium text-on-warning-container">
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
