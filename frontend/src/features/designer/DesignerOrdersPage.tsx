import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';
import { Link, useNavigate } from 'react-router';

import { api } from '../../api/queries';
import type { Invoice } from '../../api/types';
import { useAuth } from '../../auth/useAuth';
import { FileProofCard } from '../../components/orders/FileProofCard';
import { PipelineStepper } from '../../components/orders/PipelineStepper';
import { ResourceTable, type ResourceColumn } from '../../components/ResourceTable';
import { InvoiceStatusBadge, OrderStatusBadge, PickupStatusBadge, PriorityBadge } from '../../components/StatusBadge';
import { Badge } from '../../components/ui/Badge';
import { Button } from '../../components/ui/Button';
import { EmptyState } from '../../components/ui/EmptyState';
import { Kbd } from '../../components/ui/Kbd';
import { SearchInput } from '../../components/ui/SearchInput';
import { Modal } from '../../components/ui/Modal';
import { Select } from '../../components/ui/Select';
import { Spinner } from '../../components/ui/Spinner';
import { Table, TableBody, TableCell, TableEmpty, TableHead, TableHeaderCell, TableRow } from '../../components/ui/Table';
import { formatDate, formatDateTime } from '../../lib/dates';
import { paymentMethodLabel, paymentTypeLabel } from '../../lib/labels';
import { formatMoney, formatQuantity, quantityDiscountLabel } from '../../lib/money';
import {
    attributeLabelsWithCounts,
    attributePriceRows,
    basePriceRow,
    designFeeRow,
    latestPayment,
    modalDimensionLabel,
    pelunasanAmount,
    receiptTotals,
    sortedPayments,
} from '../../lib/receipt';
import { selectedAttributeNames } from './attributeOptions';
import { designSummary } from './designSummary';
import { editEligibility } from './editEligibility';
import { CancelInvoiceDialog } from '../orders/CancelInvoiceDialog';

/**
 * Halaman daftar pesanan dan invoice cabang untuk peran desainer (FR8 / PB-02).
 *
 * Menyediakan pencarian berdasarkan nomor invoice/pelanggan, penyaringan status pembayaran,
 * pratinjau detail item pesanan beserta harga jual, serta tautan cetak tiket.
 */
export function DesignerOrdersPage() {
    const navigate = useNavigate();
    const { user } = useAuth();
    const [search, setSearch] = useState('');
    const [statusFilter, setStatusFilter] = useState('');
    const [selectedInvoiceId, setSelectedInvoiceId] = useState<string | null>(null);
    const [cancelTarget, setCancelTarget] = useState<Invoice | null>(null);

    const trimmedSearch = search.trim();
    const parsedStatus = statusFilter === '' ? undefined : Number(statusFilter);

    const designBadge = (invoice: Invoice) => {
        const summary = designSummary(invoice.orders ?? []);
        const tone = summary === 'Disetujui'
            ? 'success'
            : summary === 'Menunggu Desain'
                ? 'warning'
                : summary === 'Sedang Desain'
                    ? 'info'
                    : 'neutral';

        return <Badge tone={tone}>{summary}</Badge>;
    };

    const priorityOf = (invoice: Invoice): number | null => {
        const orders = invoice.orders ?? [];

        return orders.length === 0 ? null : Math.max(...orders.map((order) => order.priority));
    };

    const renderEdit = (invoice: Invoice) => {
        const eligibility = editEligibility({ status: invoice.status, orders: invoice.orders });

        return eligibility.editable ? (
            <Link
                className="text-primary focus-visible:ring-focus-ring focus-visible:ring-offset-surface rounded-sm text-sm font-semibold hover:underline focus-visible:ring-2 focus-visible:outline-none"
                to={`/designer/orders/${invoice.id}/edit`}
            >
                Edit
            </Link>
        ) : (
            <Badge
                tone="neutral"
                title={eligibility.reason ?? undefined}
                ariaLabel={`Terkunci: ${eligibility.reason ?? ''}`}
            >
                Terkunci
            </Badge>
        );
    };

    // Mirrors the server guard: the designer's own unpaid draft with no approved, claimed, or started line.
    const canCancel = (invoice: Invoice): boolean => {
        if (!user || invoice.status !== 0 || invoice.designer?.id !== user.id) {
            return false;
        }

        return (invoice.orders ?? []).every(
            (order) =>
                order.status === 0
                && order.design_approved_at == null
                && !(order.requires_design && order.design_status === 2)
                && (order.designer_id == null || order.designer_id === user.id)
        );
    };

    const renderActions = (invoice: Invoice) => (
        <>
            <button
                type="button"
                className="text-on-surface focus-visible:ring-focus-ring focus-visible:ring-offset-surface rounded-sm text-sm font-semibold hover:underline focus-visible:ring-2 focus-visible:outline-none"
                onClick={() => setSelectedInvoiceId(invoice.id)}
            >
                Detail
            </button>
            <Link
                className="text-primary focus-visible:ring-focus-ring focus-visible:ring-offset-surface rounded-sm text-sm font-semibold hover:underline focus-visible:ring-2 focus-visible:outline-none"
                to={`/orders/${invoice.id}/ticket`}
            >
                Tiket
            </Link>
            {canCancel(invoice) ? (
                <Button
                    size="sm"
                    variant="danger-outline"
                    aria-label={`Batalkan ${invoice.invoice_number}`}
                    onClick={() => setCancelTarget(invoice)}
                >
                    Batalkan
                </Button>
            ) : null}
        </>
    );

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
                    <span className="text-on-surface-variant mt-1 block text-xs whitespace-nowrap lg:hidden">
                        Tenggat: {formatDate(invoice.deadline ?? '-')}
                    </span>
                    <span className="mt-1 flex flex-wrap items-center gap-2 lg:hidden">
                        <InvoiceStatusBadge status={invoice.status} />
                        {designBadge(invoice)}
                        <PickupStatusBadge status={invoice.pickup_status} />
                    </span>
                    <span className="mt-1 flex flex-wrap items-center gap-2 lg:hidden">
                        {priorityOf(invoice) === null ? (
                            <span className="text-on-surface-variant text-xs">-</span>
                        ) : (
                            <PriorityBadge priority={priorityOf(invoice) ?? 0} />
                        )}
                    </span>
                    <span className="mt-1 block text-xs font-semibold tabular-nums lg:hidden">
                        {formatMoney(invoice.grand_total)}
                    </span>
                    <span className="mt-1 block text-xs lg:hidden">{renderEdit(invoice)}</span>
                </>
            ),
        },
        {
            header: 'Pelanggan',
            className: 'hidden xl:table-cell',
            cell: (invoice) => invoice.customer?.name ?? '-',
        },
        {
            header: 'Tenggat',
            sortKey: 'deadline',
            className: 'hidden xl:table-cell',
            cell: (invoice) => formatDate(invoice.deadline ?? '-'),
        },
        {
            header: 'Status',
            sortKey: 'status',
            className: 'hidden lg:table-cell',
            cell: (invoice) => <InvoiceStatusBadge status={invoice.status} />,
        },
        {
            header: 'Desain',
            className: 'hidden lg:table-cell',
            cell: (invoice) => designBadge(invoice),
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
            header: 'Ubah Item',
            className: 'hidden lg:table-cell',
            cell: (invoice) => renderEdit(invoice),
        },
        {
            header: 'Pengambilan',
            sortKey: 'pickup_status',
            className: 'hidden 2xl:table-cell',
            cell: (invoice) => <PickupStatusBadge status={invoice.pickup_status} />,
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

    // Shares the edit page's cache; inactive attributes must still resolve for saved orders.
    const optionsQuery = useQuery({
        queryKey: ['quote-options', 'edit'],
        queryFn: () => api.quoteOptions({ include_inactive_attributes: 1 }),
    });

    const handleSearchChange = (value: string) => setSearch(value);
    const handleStatusChange = (value: string) => setStatusFilter(value);

    const detail = detailQuery.data?.invoice;
    const totals = detail ? receiptTotals(detail) : null;
    const payments = detail ? sortedPayments(detail) : [];
    const payment = detail ? latestPayment(detail) : null;

    return (
        <div className="space-y-6">
            <ResourceTable
                eyebrow="Desainer"
                title="Daftar Pesanan"
                heading="Pesanan"
                description="Invoice yang dibuat oleh cabang Anda."
                queryKey={['designer', 'invoices', trimmedSearch, statusFilter]}
                queryFn={({ page, sort, direction }) =>
                    api.invoices({
                        page,
                        sort,
                        direction,
                        search: trimmedSearch === '' ? undefined : trimmedSearch,
                        status: parsedStatus,
                    })
                }
                columns={columns}
                actions={renderActions}
                cardBreakpoint="lg"
                initialSort={{ sort: 'priority', direction: 'desc' }}
                cardActions={
                    <>
                        <div className="grid w-full gap-3 sm:grid-cols-[minmax(0,1fr)_220px]">
                            <SearchInput
                                label="Cari invoice atau pelanggan"
                                placeholder="Nomor invoice, nama, atau telepon..."
                                value={search}
                                onChange={(event) => handleSearchChange(event.target.value)}
                            />
                            <Select
                                label="Status pembayaran"
                                value={statusFilter}
                                onChange={(event) => handleStatusChange(event.target.value)}
                            >
                                <option value="">Semua status</option>
                                <option value="0">Belum Dibayar</option>
                                <option value="1">DP</option>
                                <option value="2">Lunas</option>
                            </Select>
                        </div>
                        <span className="inline-flex items-center gap-2">
                            <Button size="sm" aria-keyshortcuts="F2" onClick={() => navigate('/designer/new-order')}>
                                Pesanan Baru
                            </Button>
                            <Kbd label="Pintasan F2">F2</Kbd>
                        </span>
                    </>
                }
                emptyMessage="Belum ada pesanan yang cocok."
            />
            <Modal
                open={selectedInvoiceId !== null}
                onClose={() => setSelectedInvoiceId(null)}
                size="lg"
                title={detail ? `Detail ${detail.invoice_number}` : 'Detail Pesanan'}
                description={detail?.customer?.name ?? undefined}
                footer={
                    <>
                        {detail ? (
                            <>
                                <Link
                                    className="border-control-border bg-surface text-on-surface hover:bg-surface-container inline-flex h-10 items-center rounded-xl border px-4 text-sm font-semibold"
                                    to={`/orders/${detail.id}/ticket`}
                                >
                                    Cetak Tiket
                                </Link>
                            </>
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
                        <dl className="border-outline-variant bg-surface-container grid gap-3 rounded-xl border px-4 py-3 text-sm sm:grid-cols-2">
                            <div>
                                <dt className="text-on-surface-variant text-xs">Pelanggan</dt>
                                <dd className="font-medium">
                                    {detail.customer?.name ?? '-'}{' '}
                                    {detail.customer?.phone ? `(${detail.customer.phone})` : ''}
                                </dd>
                            </div>
                            <div>
                                <dt className="text-on-surface-variant text-xs">Tanggal</dt>
                                <dd className="font-medium">
                                    {detail.created_date ? formatDate(detail.created_date) : '-'}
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
                                <dt className="text-on-surface-variant text-xs">Sumber</dt>
                                <dd className="font-medium">
                                    {detail.source === 1 ? 'Online' : 'Offline'}
                                </dd>
                            </div>
                        </dl>

                        <Table ariaLabel="Item pesanan">
                            <TableHead>
                                <TableRow>
                                    <TableHeaderCell>Item</TableHeaderCell>
                                    <TableHeaderCell className="text-right">Jml</TableHeaderCell>
                                    <TableHeaderCell className="text-right">Subtotal</TableHeaderCell>
                                </TableRow>
                            </TableHead>
                            <TableBody>
                                {(detail.orders ?? []).length === 0 ? (
                                    <TableEmpty colSpan={3}>Belum ada item.</TableEmpty>
                                ) : (
                                    (detail.orders ?? []).map((order) => {
                                        const primary = order.product ?? 'Item';
                                        const baseRow = basePriceRow(order);
                                        const attributeRows = attributePriceRows(order);
                                        const designFee = designFeeRow(order);
                                        const attributeNames = selectedAttributeNames(
                                            optionsQuery.data?.attributes ?? [],
                                            order.selected_attributes ?? []
                                        );
                                        const spec = [
                                            order.material,
                                            ...(attributeRows.length > 0
                                                ? []
                                                : attributeLabelsWithCounts(
                                                    attributeNames,
                                                    order.selected_attributes ?? [],
                                                    order.attribute_quantities ?? {}
                                                )),
                                        ]
                                            .filter(Boolean)
                                            .join(' | ');
                                        const dimensions = modalDimensionLabel(order);

                                        return (
                                            <TableRow key={order.id}>
                                                <TableCell className="[overflow-wrap:anywhere]">
                                                    <div className="flex flex-wrap items-center gap-2">
                                                        <span className="font-medium">{primary}</span>
                                                        <OrderStatusBadge status={order.status} />
                                                    </div>
                                                    {order.file_name ? (
                                                        <FileProofCard fileName={order.file_name} compact />
                                                    ) : null}
                                                    {order.unit_price != null ? (
                                                        <p className="text-on-surface-variant text-xs">
                                                            {`${formatQuantity(order.quantity)} x ${formatMoney(order.unit_price)}`}
                                                        </p>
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
                                                    {quantityDiscountLabel(order.quantity_discount_percent) ? (
                                                        <p className="text-on-surface-variant text-xs">
                                                            {quantityDiscountLabel(order.quantity_discount_percent)}
                                                        </p>
                                                    ) : null}
                                                    {order.notes ? (
                                                        <p className="text-on-surface-variant text-xs">
                                                            Catatan: {order.notes}
                                                        </p>
                                                    ) : null}
                                                    <PipelineStepper
                                                        order={order}
                                                        context={{ pickupAt: detail.pickup_date, invoiceStatus: detail.status, cancelReason: detail.cancel_reason }}
                                                        variant="compact"
                                                    />
                                                </TableCell>
                                                <TableCell className="text-right whitespace-nowrap tabular-nums">
                                                    {formatQuantity(order.quantity)}
                                                </TableCell>
                                                <TableCell className="text-right whitespace-nowrap tabular-nums">
                                                    {order.subtotal != null ? formatMoney(order.subtotal) : '-'}
                                                </TableCell>
                                            </TableRow>
                                        );
                                    })
                                )}
                            </TableBody>
                        </Table>

                        <div className="border-outline-variant space-y-0.5 border-t pt-3 text-sm">
                            {totals ? (
                                <>
                                    {([
                                        ['Harga Jual', totals.hargaJual],
                                        ...(totals.priorityFee !== null && totals.priorityLabel !== null
                                            ? [[totals.priorityLabel, totals.priorityFee] as [string, string]]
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
                                            <span className="text-right font-semibold whitespace-nowrap tabular-nums">{value}</span>
                                        </p>
                                    ))}
                                </>
                            ) : null}
                        </div>

                        <div className="border-outline-variant space-y-2 border-t pt-3 text-sm">
                            {payments.length === 0 ? (
                                <p>Belum ada pembayaran.</p>
                            ) : (
                                <>
                                    {payment ? (
                                        <p className="text-on-surface-variant">
                                            {`Pembayaran: ${paymentMethodLabel(payment.payment_method)} · ${paymentTypeLabel(payment.type)} · ${formatMoney(payment.amount)} · ${payment.cashier_name || '-'} · ${payment.created_at ? formatDateTime(payment.created_at) : '-'}`}
                                        </p>
                                    ) : null}
                                    {payments.length > 1 ? (
                                        <details className="border-outline-variant rounded-lg border px-3 py-2">
                                            <summary className="cursor-pointer font-medium">Riwayat pembayaran ({payments.length})</summary>
                                            <ul className="text-on-surface-variant mt-2 space-y-1">
                                                {payments.filter((item) => item.id !== payment?.id).map((item) => (
                                                    <li key={item.id}>
                                                        {`${paymentMethodLabel(item.payment_method)} · ${paymentTypeLabel(item.type)} · ${formatMoney(item.amount)} · ${item.cashier_name || '-'} · ${item.created_at ? formatDateTime(item.created_at) : '-'}`}
                                                    </li>
                                                ))}
                                            </ul>
                                        </details>
                                    ) : null}
                                </>
                            )}
                        </div>

                        <div className="border-outline-variant flex flex-wrap items-center gap-2 border-t pt-3">
                            <InvoiceStatusBadge status={detail.status} />
                            <PickupStatusBadge status={detail.pickup_status} />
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
        </div>
    );
}
