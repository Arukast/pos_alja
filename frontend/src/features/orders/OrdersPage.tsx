import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { BadgePercent, Ban, Eye, Flag, Percent, ReceiptText } from 'lucide-react';
import { useState } from 'react';
import { Link, useNavigate } from 'react-router';

import { api, type UpdateInvoiceDeliveryPayload } from '../../api/queries';
import type { Invoice, Order } from '../../api/types';
import { FileProofCard } from '../../components/orders/FileProofCard';
import { PipelineStepper } from '../../components/orders/PipelineStepper';
import { ResourceTable, type ResourceColumn } from '../../components/ResourceTable';
import { InvoiceStatusBadge, OrderStatusBadge, PickupStatusBadge, PriorityBadge } from '../../components/StatusBadge';
import { WhatsAppButton, whatsAppRowAction } from '../../components/WhatsAppButton';
import type { RowAction } from '../../components/ui/RowActions';
import { Badge } from '../../components/ui/Badge';
import { Button } from '../../components/ui/Button';
import { Checkbox } from '../../components/ui/Checkbox';
import { EmptyState } from '../../components/ui/EmptyState';
import { FilterCheck, FilterGrid } from '../../components/ui/FilterBar';
import { Input } from '../../components/ui/Input';
import { SearchInput } from '../../components/ui/SearchInput';
import { Modal } from '../../components/ui/Modal';
import { Select } from '../../components/ui/Select';
import { Spinner } from '../../components/ui/Spinner';
import { Table, TableBody, TableCell, TableEmpty, TableHead, TableHeaderCell, TableRow } from '../../components/ui/Table';
import { formatDate } from '../../lib/dates';
import { errorMessage, mapApiErrors } from '../../lib/errors';
import { priorityLabel } from '../../lib/labels';
import { formatMoney, formatQuantity } from '../../lib/money';
import {
    attributePriceRows,
    basePriceRow,
    deliveryFeeRow,
    designFeeRow,
    modalDimensionLabel,
    pelunasanAmount,
    receiptTotals,
    specLine,
} from '../../lib/receipt';
import { resolveReceiptSettings } from '../../lib/receiptSettings';
import { waOrderReadyMessage, waPaymentReminderMessage } from '../../lib/whatsapp';
import { CancelInvoiceDialog } from './CancelInvoiceDialog';
import { DpOverrideDialog } from './DpOverrideDialog';
import { FollowUpDialog } from './FollowUpDialog';
import { InvoiceDiscountDialog } from './InvoiceDiscountDialog';
import {
    OutsourceAssignDialog,
    OutsourceCancelDialog,
    OutsourceReceiveDialog,
} from './OutsourceDialogs';

const priorityValues = [1, 2, 3];

const outsourceStatusLabels: Record<string, string> = {
    at_vendor: 'Di Vendor',
    received: 'Diterima',
    cancelled: 'Dibatalkan',
};

/**
 * The server accepts cancellation for owner/manager while the invoice and every order
 * have no picked-up items. Paid and DP invoices are allowed; only picked-up items block.
 */
export function cancelEligibility(invoice: Invoice): { allowed: boolean; reason: string | null } {
    if (invoice.status === 3) {
        return { allowed: false, reason: 'Invoice sudah dibatalkan.' };
    }

    if (
        invoice.pickup_status !== 0
        || (invoice.orders ?? []).some((order) => order.pickup_status !== 0)
    ) {
        return {
            allowed: false,
            reason: 'Invoice yang sudah diambil sebagian atau seluruhnya tidak dapat dibatalkan.',
        };
    }

    return { allowed: true, reason: null };
}

export function hasReadyOrder(invoice: Invoice): boolean {
    return (invoice.orders ?? []).some(
        (order) => order.status === 2 && order.pickup_status === 0
    );
}

export function canSendPaymentReminder(invoice: Invoice): boolean {
    return Number(invoice.accounts_receivable) > 0 && invoice.status !== 3;
}

export interface DeliveryFormValues {
    deliveryMethod: 'pickup' | 'delivery';
    deliveryAddress: string;
    deliveryCourier: string;
    deliveryTrackingNumber: string;
}

export function buildDeliveryPayload(values: DeliveryFormValues): UpdateInvoiceDeliveryPayload {
    const method = values.deliveryMethod === 'delivery' ? 'delivery' : 'pickup';
    const optionalText = (value: string): string | null => {
        const trimmed = value.trim();

        return trimmed === '' ? null : trimmed;
    };

    if (method === 'pickup') {
        return {
            delivery_method: 'pickup',
            delivery_address: null,
            delivery_courier: null,
            delivery_tracking_number: null,
        };
    }

    return {
        delivery_method: 'delivery',
        delivery_address: optionalText(values.deliveryAddress),
        delivery_courier: optionalText(values.deliveryCourier),
        delivery_tracking_number: optionalText(values.deliveryTrackingNumber),
    };
}

export function DeliveryEditForm({ invoice }: { invoice: Invoice }) {
    const queryClient = useQueryClient();
    const [method, setMethod] = useState<'pickup' | 'delivery'>(
        invoice.delivery_method === 'delivery' ? 'delivery' : 'pickup'
    );
    const [address, setAddress] = useState(invoice.delivery_address ?? '');
    const [courier, setCourier] = useState(invoice.delivery_courier ?? '');
    const [tracking, setTracking] = useState(invoice.delivery_tracking_number ?? '');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [notice, setNotice] = useState<{ tone: 'success' | 'error'; message: string } | null>(
        null
    );

    const mutation = useMutation({
        mutationFn: (payload: UpdateInvoiceDeliveryPayload) =>
            api.updateInvoiceDelivery(invoice.id, payload),
        onSuccess: () => {
            void queryClient.invalidateQueries({ queryKey: ['invoice'] });
            void queryClient.invalidateQueries({ queryKey: ['invoices'] });
            void queryClient.invalidateQueries({ queryKey: ['orders'] });
            void queryClient.invalidateQueries({ queryKey: ['cashier', 'pickup'] });
            void queryClient.invalidateQueries({ queryKey: ['dashboard'] });
            setErrors({});
            setNotice({ tone: 'success', message: 'Pengiriman disimpan.' });
        },
        onError: (mutationError) => {
            setErrors(mapApiErrors(mutationError));
            setNotice({ tone: 'error', message: errorMessage(mutationError) });
        },
    });

    const submit = () => {
        setErrors({});
        setNotice(null);
        mutation.mutate(
            buildDeliveryPayload({
                deliveryMethod: method,
                deliveryAddress: address,
                deliveryCourier: courier,
                deliveryTrackingNumber: tracking,
            })
        );
    };

    const clearError = (field: string) => {
        setErrors((current) => ({ ...current, [field]: '' }));
        setNotice(null);
    };

    return (
        <section className="border-outline-variant space-y-3 rounded-xl border px-4 py-3">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <h3 className="text-sm font-semibold">Pengiriman</h3>
                <span className="text-on-surface-variant text-xs">
                    {method === 'delivery' ? 'Dikirim ke pelanggan' : 'Ambil di tempat'}
                </span>
            </div>

            {notice ? (
                <p
                    role={notice.tone === 'error' ? 'alert' : 'status'}
                    className={
                        notice.tone === 'error'
                            ? 'rounded-button border border-error/20 bg-error-container px-3 py-2 text-body-sm text-on-error-container'
                            : 'rounded-button border border-success/20 bg-success-container px-3 py-2 text-body-sm text-on-success-container'
                    }
                >
                    {notice.message}
                </p>
            ) : null}

            <div className="grid gap-3 sm:grid-cols-2">
                <Select
                    label="Metode pengiriman"
                    value={method}
                    onChange={(event) => {
                        setMethod(event.target.value === 'delivery' ? 'delivery' : 'pickup');
                        setNotice(null);
                    }}
                >
                    <option value="pickup">Ambil di tempat</option>
                    <option value="delivery">Kirim ke alamat</option>
                </Select>

                <Input
                    label="Alamat pengiriman"
                    type="text"
                    maxLength={500}
                    value={address}
                    error={errors.delivery_address}
                    disabled={method === 'pickup'}
                    onChange={(event) => {
                        setAddress(event.target.value);
                        clearError('delivery_address');
                    }}
                />

                <Input
                    label="Kurir"
                    type="text"
                    maxLength={100}
                    value={courier}
                    error={errors.delivery_courier}
                    hint="Untuk metode kirim."
                    disabled={method === 'pickup'}
                    onChange={(event) => {
                        setCourier(event.target.value);
                        clearError('delivery_courier');
                    }}
                />

                <Input
                    label="Nomor resi"
                    type="text"
                    maxLength={100}
                    value={tracking}
                    error={errors.delivery_tracking_number}
                    hint="Untuk metode kirim."
                    disabled={method === 'pickup'}
                    onChange={(event) => {
                        setTracking(event.target.value);
                        clearError('delivery_tracking_number');
                    }}
                />
            </div>

            <div className="flex justify-end">
                <Button size="sm" loading={mutation.isPending} onClick={submit}>
                    Simpan Pengiriman
                </Button>
            </div>
        </section>
    );
}

/**
 * The server accepts an override only while the invoice is unpaid and has no payment.
 */
export function dpOverrideEligible(invoice: Invoice): boolean {
    return invoice.status === 0 && (invoice.payments ?? []).length === 0;
}

export function OrdersPage({ initialDetailInvoiceId }: { initialDetailInvoiceId?: string }) {
    const queryClient = useQueryClient();
    const navigate = useNavigate();
    const [search, setSearch] = useState('');
    const [statusFilter, setStatusFilter] = useState('');
    const [unpaidOnly, setUnpaidOnly] = useState(false);
    const [followUpOnly, setFollowUpOnly] = useState(false);
    const [selectedInvoiceId, setSelectedInvoiceId] = useState<string | null>(
        initialDetailInvoiceId ?? null
    );
    const [cancelTarget, setCancelTarget] = useState<Invoice | null>(null);
    const [dpTarget, setDpTarget] = useState<Invoice | null>(null);
    const [discountTarget, setDiscountTarget] = useState<Invoice | null>(null);
    const [followUpTarget, setFollowUpTarget] = useState<Invoice | null>(null);
    const [priorityNotice, setPriorityNotice] = useState<string | null>(null);
    const [outsourceAssignTarget, setOutsourceAssignTarget] = useState<Order | null>(null);
    const [outsourceReceiveTarget, setOutsourceReceiveTarget] = useState<Order | null>(null);
    const [outsourceCancelTarget, setOutsourceCancelTarget] = useState<Order | null>(null);

    const trimmedSearch = search.trim();
    const parsedStatus = statusFilter === '' ? undefined : Number(statusFilter);

    const refresh = () => {
        void queryClient.invalidateQueries({ queryKey: ['invoices'] });
        void queryClient.invalidateQueries({ queryKey: ['invoice'] });
        void queryClient.invalidateQueries({ queryKey: ['orders'] });
        void queryClient.invalidateQueries({ queryKey: ['dashboard'] });
    };

    const updatePriority = useMutation({
        mutationFn: ({ orderId, priority }: { orderId: string; priority: number }) =>
            api.updateOrderPriority(orderId, { priority }),
        onSuccess: () => {
            setPriorityNotice(null);
            refresh();
        },
        onError: (error) => setPriorityNotice(errorMessage(error)),
    });

    const priorityOf = (invoice: Invoice): number | null => {
        const orders = invoice.orders ?? [];

        return orders.length === 0 ? null : Math.max(...orders.map((order) => order.priority));
    };

    const renderActions = (invoice: Invoice): RowAction[] => {
        const eligibility = cancelEligibility(invoice);
        const readyAction =
            hasReadyOrder(invoice) && invoice.customer?.phone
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
        const reminderAction =
            canSendPaymentReminder(invoice) && invoice.customer?.phone
                ? whatsAppRowAction({
                      phone: invoice.customer.phone,
                      label: 'Pengingat Pembayaran',
                      key: 'pengingat-pembayaran',
                      message: waPaymentReminderMessage({
                          invoiceNumber: invoice.invoice_number,
                          customerName: invoice.customer.name,
                          accountsReceivable: invoice.accounts_receivable,
                          paymentInfo: resolveReceiptSettings(invoice.branch?.receipt_settings)
                              .payment_info,
                      }),
                  })
                : null;

        return [
            {
                key: 'detail',
                label: 'Detail',
                icon: Eye,
                onSelect: () => setSelectedInvoiceId(invoice.id),
            },
            {
                key: 'nota',
                label: 'Nota',
                icon: ReceiptText,
                onSelect: () => navigate(`/orders/${invoice.id}/receipt`),
            },
            {
                key: 'tindak-lanjut',
                label: 'Tindak Lanjut',
                icon: Flag,
                onSelect: () => setFollowUpTarget(invoice),
            },
            ...(dpOverrideEligible(invoice)
                ? [
                      {
                          key: 'atur-minimal-dp',
                          label: 'Atur Minimal DP',
                          icon: Percent,
                          onSelect: () => setDpTarget(invoice),
                      },
                  ]
                : []),
            ...(invoice.status !== 2 && invoice.status !== 3
                ? [
                      {
                          key: 'atur-diskon',
                          label: 'Atur Diskon',
                          icon: BadgePercent,
                          onSelect: () => setDiscountTarget(invoice),
                      },
                  ]
                : []),
            ...(eligibility.allowed
                ? [
                      {
                          key: 'batalkan',
                          label: 'Batalkan',
                          icon: Ban,
                          destructive: true,
                          onSelect: () => setCancelTarget(invoice),
                      },
                  ]
                : []),
            ...(readyAction ? [readyAction] : []),
            ...(reminderAction ? [reminderAction] : []),
        ];
    };

    const columns: Array<ResourceColumn<Invoice>> = [
        {
            header: 'Invoice',
            sortKey: 'invoice_number',
            cell: (invoice) => (
                <>
                    <button
                        type="button"
                        className="text-primary focus-visible:ring-focus-ring focus-visible:ring-offset-surface rounded-sm text-left font-medium whitespace-nowrap hover:underline focus-visible:ring-2 focus-visible:outline-none"
                        onClick={() => setSelectedInvoiceId(invoice.id)}
                    >
                        {invoice.invoice_number}
                    </button>
                    <span className="text-on-surface-variant mt-1 block text-xs lg:hidden">
                        {invoice.customer?.name ?? '-'}
                    </span>
                    {invoice.designer?.name ? (
                        <span className="text-on-surface-variant mt-1 block text-xs">
                            Diinput oleh: {invoice.designer.name}
                        </span>
                    ) : null}
                    <span className="mt-1 flex flex-wrap items-center gap-2 lg:hidden">
                        <InvoiceStatusBadge status={invoice.status} />
                        <PickupStatusBadge status={invoice.pickup_status} />
                        {priorityOf(invoice) === null ? null : (
                            <PriorityBadge priority={priorityOf(invoice) ?? 0} />
                        )}
                    </span>
                    <span className="text-on-surface-variant mt-1 block text-xs whitespace-nowrap lg:hidden">
                        Total: {formatMoney(invoice.grand_total)}
                    </span>
                    <span className="text-on-surface-variant mt-1 block text-xs lg:hidden">
                        Tindak lanjut: {invoice.follow_up ? 'Ya' : 'Tidak'}
                    </span>
                    {!cancelEligibility(invoice).allowed ? (
                        <span className="mt-1 block">
                            <Badge
                                tone="neutral"
                                title={cancelEligibility(invoice).reason ?? undefined}
                                ariaLabel={`Terkunci: ${cancelEligibility(invoice).reason ?? ''}`}
                            >
                                Terkunci
                            </Badge>
                        </span>
                    ) : null}
                </>
            ),
        },
        {
            header: 'Pelanggan',
            className: 'hidden lg:table-cell',
            cell: (invoice) => invoice.customer?.name ?? '-',
        },
        {
            header: 'Status',
            sortKey: 'status',
            className: 'hidden lg:table-cell',
            cell: (invoice) => <InvoiceStatusBadge status={invoice.status} />,
        },
        {
            header: 'Prioritas',
            sortKey: 'priority',
            className: 'hidden whitespace-nowrap lg:table-cell',
            cell: (invoice) => {
                const priority = priorityOf(invoice);

                return priority === null ? '-' : <PriorityBadge priority={priority} />;
            },
        },
        {
            header: 'Pengambilan',
            sortKey: 'pickup_status',
            className: 'hidden lg:table-cell',
            cell: (invoice) => <PickupStatusBadge status={invoice.pickup_status} />,
        },
        {
            header: 'Tindak Lanjut',
            className: 'hidden lg:table-cell',
            cell: (invoice) =>
                invoice.follow_up ? (
                    <Badge tone="warning">Ya</Badge>
                ) : (
                    <span className="text-on-surface-variant">Tidak</span>
                ),
        },
        {
            header: 'Total',
            sortKey: 'grand_total',
            className: 'hidden text-right whitespace-nowrap tabular-nums lg:table-cell',
            cell: (invoice) => formatMoney(invoice.grand_total),
        },
    ];

    const detailQuery = useQuery({
        queryKey: ['invoice', 'detail', selectedInvoiceId],
        queryFn: () => api.invoice(selectedInvoiceId ?? ''),
        enabled: selectedInvoiceId !== null,
    });

    const detail = detailQuery.data?.invoice;
    const totals = detail ? receiptTotals(detail) : null;
    const deliveryFee = detail ? deliveryFeeRow(detail) : null;
    const detailReady = detail ? hasReadyOrder(detail) : false;
    const detailCanRemind = detail ? canSendPaymentReminder(detail) : false;

    return (
        <div className="space-y-6">
            <ResourceTable
                eyebrow="Manajemen"
                title="Pesanan"
                heading="Daftar pesanan"
                description="Semua invoice cabang dengan pembatalan, tindak lanjut, dan prioritas."
                queryKey={[
                    'orders',
                    'list',
                    trimmedSearch,
                    statusFilter,
                    unpaidOnly ? '1' : '0',
                    followUpOnly ? '1' : '0',
                ]}
                queryFn={({ page, sort, direction }) =>
                    api.invoices({
                        page,
                        sort,
                        direction,
                        search: trimmedSearch === '' ? undefined : trimmedSearch,
                        status: parsedStatus,
                        unpaid: unpaidOnly ? 1 : undefined,
                        follow_up: followUpOnly ? 1 : undefined,
                    })
                }
                columns={columns}
                actions={renderActions}
                rowLabel={(invoice) => invoice.invoice_number}
                cardBreakpoint="lg"
                initialSort={{ sort: 'priority', direction: 'desc' }}
                cardActions={
                    <div className="w-full space-y-3">
                        <FilterGrid className="sm:grid-cols-[minmax(0,1fr)_220px]">
                            <SearchInput
                                label="Cari invoice atau pelanggan"
                                placeholder="Nomor invoice, nama, atau telepon..."
                                value={search}
                                onChange={(event) => setSearch(event.target.value)}
                            />
                            <Select
                                label="Status pembayaran"
                                value={statusFilter}
                                onChange={(event) => setStatusFilter(event.target.value)}
                            >
                                <option value="">Semua status</option>
                                <option value="0">Belum Dibayar</option>
                                <option value="1">DP</option>
                                <option value="2">Lunas</option>
                                <option value="3">Dibatalkan</option>
                            </Select>
                        </FilterGrid>
                        <div className="flex flex-wrap gap-x-6">
                            <FilterCheck>
                                <Checkbox
                                    label="Belum lunas"
                                    checked={unpaidOnly}
                                    onChange={(event) => setUnpaidOnly(event.target.checked)}
                                />
                            </FilterCheck>
                            <FilterCheck>
                                <Checkbox
                                    label="Tindak lanjut saja"
                                    checked={followUpOnly}
                                    onChange={(event) => setFollowUpOnly(event.target.checked)}
                                />
                            </FilterCheck>
                        </div>
                    </div>
                }
                emptyMessage="Belum ada pesanan yang cocok."
            />

            <Modal
                open={selectedInvoiceId !== null}
                onClose={() => setSelectedInvoiceId(null)}
                size="xl"
                title={detail ? `Detail ${detail.invoice_number}` : 'Detail Pesanan'}
                description={detail?.customer?.name ?? undefined}
                footer={
                    <>
                        {detail ? (
                            <Link
                                className="border-control-border bg-surface text-on-surface hover:bg-surface-container inline-flex h-10 items-center gap-2 rounded-xl border px-4 text-sm font-semibold"
                                to={`/orders/${detail.id}/receipt`}
                            >
                                Cetak Nota
                            </Link>
                        ) : null}
                        <Button variant="secondary" onClick={() => setSelectedInvoiceId(null)}>
                            Tutup
                        </Button>
                    </>
                }
            >
                {detailQuery.isLoading ? (
                    <div role="status" className="flex justify-center py-8">
                        <Spinner className="text-primary h-6 w-6" />
                    </div>
                ) : detailQuery.isError || !detail ? (
                    <EmptyState
                        title="Detail invoice gagal dimuat"
                        description="Periksa koneksi lalu coba lagi."
                        action={
                            <Button variant="secondary" size="sm" onClick={() => detailQuery.refetch()}>
                                Coba lagi
                            </Button>
                        }
                    />
                ) : (
                    <div className="space-y-4">
                        {priorityNotice ? (
                            <p
                                role="alert"
                                className="rounded-button border border-error/20 bg-error-container px-3 py-2 text-body-sm text-on-error-container"
                            >
                                {priorityNotice}
                            </p>
                        ) : null}

                        <dl className="border-outline-variant bg-surface-container grid gap-3 rounded-xl border px-4 py-3 text-sm sm:grid-cols-2">
                            <div>
                                <dt className="text-on-surface-variant text-xs">Pelanggan</dt>
                                <dd className="font-medium">
                                    {detail.customer?.name ?? '-'}{' '}
                                    {detail.customer?.phone ? `(${detail.customer.phone})` : ''}
                                </dd>
                            </div>
                            {detail.designer?.name ? (
                                <div>
                                    <dt className="text-on-surface-variant text-xs">Diinput oleh</dt>
                                    <dd className="font-medium">{detail.designer.name}</dd>
                                </div>
                            ) : null}
                            <div>
                                <dt className="text-on-surface-variant text-xs">Tenggat</dt>
                                <dd className="font-medium">{formatDate(detail.deadline ?? '-')}</dd>
                            </div>
                            <div>
                                <dt className="text-on-surface-variant text-xs">Status</dt>
                                <dd className="mt-0.5 flex flex-wrap gap-2">
                                    <InvoiceStatusBadge status={detail.status} />
                                    <PickupStatusBadge status={detail.pickup_status} />
                                </dd>
                            </div>
                            <div>
                                <dt className="text-on-surface-variant text-xs">
                                    Tindak lanjut
                                </dt>
                                <dd className="font-medium">
                                    {detail.follow_up ? 'Ya' : 'Tidak'}
                                    {detail.follow_up_note ? ` — ${detail.follow_up_note}` : ''}
                                </dd>
                            </div>
                            <div>
                                <dt className="text-on-surface-variant text-xs">
                                    Minimal DP
                                </dt>
                                <dd className="font-medium">
                                    {`${Number(detail.effective_min_dp_percent ?? 70)}%`}
                                    {detail.min_dp_override_reason ? (
                                        <span className="text-on-surface-variant block text-xs">
                                            Alasan: {detail.min_dp_override_reason}
                                        </span>
                                    ) : null}
                                    {dpOverrideEligible(detail) ? (
                                        <Button
                                            size="sm"
                                            variant="secondary"
                                            className="mt-2"
                                            onClick={() => setDpTarget(detail)}
                                        >
                                            Atur Minimal DP
                                        </Button>
                                    ) : null}
                                </dd>
                            </div>
                        </dl>

                        {(detailReady || detailCanRemind) && detail.customer?.phone ? (
                            <div className="flex flex-wrap gap-2">
                                {detailReady ? (
                                    <WhatsAppButton
                                        phone={detail.customer.phone}
                                        label="Pesanan Selesai"
                                        message={waOrderReadyMessage({
                                            invoiceNumber: detail.invoice_number,
                                            customerName: detail.customer.name,
                                            deliveryMethod: detail.delivery_method,
                                            branchName: detail.branch?.name,
                                            deliveryCourier: detail.delivery_courier,
                                            deliveryTrackingNumber: detail.delivery_tracking_number,
                                        })}
                                    />
                                ) : null}
                                {detailCanRemind ? (
                                    <WhatsAppButton
                                        phone={detail.customer.phone}
                                        label="Pengingat Pembayaran"
                                        message={waPaymentReminderMessage({
                                            invoiceNumber: detail.invoice_number,
                                            customerName: detail.customer.name,
                                            accountsReceivable: detail.accounts_receivable,
                                            paymentInfo: resolveReceiptSettings(
                                                detail.branch?.receipt_settings
                                            ).payment_info,
                                        })}
                                    />
                                ) : null}
                            </div>
                        ) : null}

                        <Table ariaLabel="Item pesanan">
                            <TableHead>
                                <TableRow>
                                    <TableHeaderCell>Item</TableHeaderCell>
                                    <TableHeaderCell>Status</TableHeaderCell>
                                    <TableHeaderCell>Prioritas</TableHeaderCell>
                                    <TableHeaderCell className="text-right">Jml</TableHeaderCell>
                                    <TableHeaderCell className="text-right">Harga satuan</TableHeaderCell>
                                    <TableHeaderCell className="text-right">Subtotal</TableHeaderCell>
                                </TableRow>
                            </TableHead>
                            <TableBody>
                                {(detail.orders ?? []).length === 0 ? (
                                    <TableEmpty colSpan={6}>Belum ada item.</TableEmpty>
                                ) : (
                                    (detail.orders ?? []).map((order) => {
                                        const baseRow = basePriceRow(order);
                                        const attributeRows = attributePriceRows(order);
                                        const designFee = designFeeRow(order);
                                        const spec = attributeRows.length > 0
                                            ? (order.material ?? '')
                                            : specLine(order, false);
                                        const dimensions = modalDimensionLabel(order);

                                        return (
                                            <TableRow key={order.id}>
                                                <TableCell className="[overflow-wrap:anywhere]">
                                                    <p className="font-medium">{order.product ?? 'Item'}</p>
                                                    {order.is_outsourced ? (
                                                        <p className="mt-1">
                                                            <Badge tone="secondary">Makloon</Badge>
                                                        </p>
                                                    ) : null}
                                                    {order.file_name ? (
                                                        <FileProofCard fileName={order.file_name} compact />
                                                    ) : null}
                                                    {spec ? (
                                                        <p className="text-on-surface-variant text-xs">
                                                            {spec}
                                                        </p>
                                                    ) : null}
                                                    {dimensions ? (
                                                        <p className="text-on-surface-variant text-xs">
                                                            {dimensions}
                                                        </p>
                                                    ) : null}
                                                    {baseRow ? (
                                                        <p className="text-on-surface-variant flex justify-between gap-2 text-xs tabular-nums">
                                                            <span>{baseRow.label}</span>
                                                            <span className="text-right whitespace-nowrap">{baseRow.amount}</span>
                                                        </p>
                                                    ) : null}
                                                    {attributeRows.map((row, index) => (
                                                        <p
                                                            key={`${row.label}-${index}`}
                                                            className="text-on-surface-variant flex justify-between gap-2 text-xs tabular-nums"
                                                        >
                                                            <span>{row.label}</span>
                                                            <span className="text-right whitespace-nowrap">{row.amount}</span>
                                                        </p>
                                                    ))}
                                                    {designFee ? (
                                                        <p className="text-on-surface-variant flex justify-between gap-2 text-xs tabular-nums">
                                                            <span>{designFee.label}</span>
                                                            <span className="text-right whitespace-nowrap">{designFee.amount}</span>
                                                        </p>
                                                    ) : null}
                                                    {order.requires_design && order.designer?.name ? (
                                                        <p className="text-on-surface-variant text-xs">
                                                            Desainer: {order.designer.name}
                                                        </p>
                                                    ) : null}
                                                    {order.notes ? (
                                                        <p className="text-on-surface-variant text-xs">
                                                            Catatan: {order.notes}
                                                        </p>
                                                    ) : null}
                                                    {order.is_outsourced ? (
                                                        <>
                                                            {order.outsource_vendor_name ? (
                                                                <p className="text-on-surface-variant text-xs">
                                                                    Vendor: {order.outsource_vendor_name}
                                                                </p>
                                                            ) : null}
                                                            {order.outsource_status ? (
                                                                <p className="text-on-surface-variant text-xs">
                                                                    Status makloon:{' '}
                                                                    {outsourceStatusLabels[order.outsource_status]
                                                                        ?? order.outsource_status}
                                                                </p>
                                                            ) : null}
                                                        </>
                                                    ) : null}
                                                    {order.outsource_notes ? (
                                                        <p className="text-on-surface-variant text-xs">
                                                            Catatan makloon: {order.outsource_notes}
                                                        </p>
                                                    ) : null}
                                                    {order.outsource_cost ? (
                                                        <p className="text-on-surface-variant text-xs tabular-nums">
                                                            Biaya makloon: {formatMoney(order.outsource_cost)}
                                                        </p>
                                                    ) : null}
                                                    <PipelineStepper
                                                        order={order}
                                                        context={{ pickupAt: detail.pickup_date, invoiceStatus: detail.status, cancelReason: detail.cancel_reason }}
                                                        variant="compact"
                                                    />
                                                    {order.status === 0 && !order.is_outsourced ? (
                                                        <div className="mt-2 flex flex-wrap gap-2">
                                                            <Button
                                                                size="xs"
                                                                variant="secondary"
                                                                onClick={() => setOutsourceAssignTarget(order)}
                                                            >
                                                                Kirim ke Makloon
                                                            </Button>
                                                        </div>
                                                    ) : null}
                                                    {order.is_outsourced
                                                    && order.outsource_status === 'at_vendor' ? (
                                                        <div className="mt-2 flex flex-wrap gap-2">
                                                            <Button
                                                                size="xs"
                                                                variant="secondary"
                                                                onClick={() => setOutsourceReceiveTarget(order)}
                                                            >
                                                                Terima dari Vendor
                                                            </Button>
                                                            <Button
                                                                size="xs"
                                                                variant="danger-outline"
                                                                onClick={() => setOutsourceCancelTarget(order)}
                                                            >
                                                                Batalkan Makloon
                                                            </Button>
                                                        </div>
                                                    ) : null}
                                                </TableCell>
                                                <TableCell>
                                                    <OrderStatusBadge status={order.status} />
                                                </TableCell>
                                                <TableCell className="min-w-[10rem]">
                                                    <Select
                                                        label="Prioritas"
                                                        value={String(order.priority)}
                                                        onChange={(event) =>
                                                            updatePriority.mutate({
                                                                orderId: order.id,
                                                                priority: Number(event.target.value),
                                                            })
                                                        }
                                                    >
                                                        {priorityValues.map((value) => (
                                                            <option key={value} value={value}>
                                                                {value} {priorityLabel(value)}
                                                            </option>
                                                        ))}
                                                    </Select>
                                                </TableCell>
                                                <TableCell className="text-right whitespace-nowrap tabular-nums">
                                                    {formatQuantity(order.quantity)}
                                                </TableCell>
                                                <TableCell className="text-right whitespace-nowrap tabular-nums">
                                                    {order.unit_price != null
                                                        ? formatMoney(order.unit_price)
                                                        : '-'}
                                                </TableCell>
                                                <TableCell className="text-right whitespace-nowrap tabular-nums">
                                                    {order.subtotal != null
                                                        ? formatMoney(order.subtotal)
                                                        : '-'}
                                                </TableCell>
                                            </TableRow>
                                        );
                                    })
                                )}
                            </TableBody>
                        </Table>

                        {detail.status !== 3 ? (
                            <DeliveryEditForm key={detail.id} invoice={detail} />
                        ) : null}

                        <div className="border-outline-variant space-y-0.5 border-t pt-3 text-sm">
                            {totals ? (
                                ([
                                    ['Harga Jual', totals.hargaJual],
                                    ...(totals.priorityFee !== null && totals.priorityLabel !== null
                                        ? [[totals.priorityLabel, totals.priorityFee] as [string, string]]
                                        : []),
                                    ...(deliveryFee !== null
                                        ? [[deliveryFee.label, deliveryFee.amount] as [string, string]]
                                        : []),
                                    ['Diskon', totals.diskon],
                                    ['Total', totals.total],
                                    ['DP', totals.dp],
                                    ...(Number(detail.dp_amount) > 0
                                        && Number(detail.accounts_receivable) === 0
                                        ? [['Pelunasan', pelunasanAmount(detail)] as [string, string]]
                                        : []),
                                    ['Sisa', totals.sisa],
                                ] as Array<[string, string]>).map(([label, value]) => (
                                    <p key={label} className="flex justify-between gap-2">
                                        <span>{label}</span>
                                        <span className="text-right font-semibold whitespace-nowrap tabular-nums">
                                            {value}
                                        </span>
                                    </p>
                                ))
                            ) : null}
                        </div>
                    </div>
                )}
            </Modal>

            {cancelTarget ? (
                <CancelInvoiceDialog
                    invoice={cancelTarget}
                    onClose={() => setCancelTarget(null)}
                />
            ) : null}

            {dpTarget ? (
                <DpOverrideDialog invoice={dpTarget} onClose={() => setDpTarget(null)} />
            ) : null}

            {discountTarget ? (
                <InvoiceDiscountDialog
                    invoice={discountTarget}
                    onClose={() => setDiscountTarget(null)}
                />
            ) : null}

            {followUpTarget ? (
                <FollowUpDialog
                    invoice={followUpTarget}
                    onClose={() => setFollowUpTarget(null)}
                />
            ) : null}

            {outsourceAssignTarget ? (
                <OutsourceAssignDialog
                    order={outsourceAssignTarget}
                    onClose={() => setOutsourceAssignTarget(null)}
                />
            ) : null}

            {outsourceReceiveTarget ? (
                <OutsourceReceiveDialog
                    order={outsourceReceiveTarget}
                    onClose={() => setOutsourceReceiveTarget(null)}
                />
            ) : null}

            {outsourceCancelTarget ? (
                <OutsourceCancelDialog
                    order={outsourceCancelTarget}
                    onClose={() => setOutsourceCancelTarget(null)}
                />
            ) : null}
        </div>
    );
}
