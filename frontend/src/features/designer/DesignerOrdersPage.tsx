import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';
import { Link, useNavigate } from 'react-router';

import { api } from '../../api/queries';
import type { Invoice } from '../../api/types';
import { ResourceTable, type ResourceColumn } from '../../components/ResourceTable';
import { InvoiceStatusBadge, OrderStatusBadge, PickupStatusBadge, PriorityBadge } from '../../components/StatusBadge';
import { Badge } from '../../components/ui/Badge';
import { Button } from '../../components/ui/Button';
import { EmptyState } from '../../components/ui/EmptyState';
import { Input } from '../../components/ui/Input';
import { Modal } from '../../components/ui/Modal';
import { Select } from '../../components/ui/Select';
import { Spinner } from '../../components/ui/Spinner';
import { Table, TableBody, TableCell, TableEmpty, TableHead, TableHeaderCell, TableRow } from '../../components/ui/Table';
import { formatDate } from '../../lib/dates';
import { paymentMethodLabel, paymentTypeLabel } from '../../lib/labels';
import { formatMoney, formatQuantity, quantityDiscountLabel } from '../../lib/money';
import { selectedAttributeNames } from './attributeOptions';
import { designSummary } from './designSummary';
import { editEligibility } from './editEligibility';

/**
 * Halaman daftar pesanan dan invoice cabang untuk peran desainer (FR8 / PB-02).
 *
 * Menyediakan pencarian berdasarkan nomor invoice/pelanggan, penyaringan status pembayaran,
 * pratinjau detail item pesanan beserta harga jual, serta tautan cetak tiket dan nota.
 */
export function DesignerOrdersPage() {
    const navigate = useNavigate();
    const [search, setSearch] = useState('');
    const [statusFilter, setStatusFilter] = useState('');
    const [selectedInvoiceId, setSelectedInvoiceId] = useState<string | null>(null);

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
                className="text-brand-fill-hover dark:text-brand-primary-light focus-visible:ring-brand-fill rounded-sm text-sm font-semibold hover:underline focus-visible:ring-2 focus-visible:outline-none"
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

    const renderActions = (invoice: Invoice) => (
        <>
            <button
                type="button"
                className="text-light-text dark:text-gray-200 focus-visible:ring-brand-fill rounded-sm text-sm font-semibold hover:underline focus-visible:ring-2 focus-visible:outline-none"
                onClick={() => setSelectedInvoiceId(invoice.id)}
            >
                Detail
            </button>
            <Link
                className="text-brand-fill-hover dark:text-brand-primary-light focus-visible:ring-brand-fill dark:focus-visible:ring-brand-primary-light rounded-sm text-sm font-semibold hover:underline focus-visible:ring-2 focus-visible:outline-none"
                to={`/orders/${invoice.id}/receipt`}
            >
                Nota
            </Link>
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
                        className="text-brand-fill-hover dark:text-brand-primary-light focus-visible:ring-brand-fill rounded-sm text-left font-medium whitespace-nowrap hover:underline focus-visible:ring-2 focus-visible:outline-none"
                        onClick={() => setSelectedInvoiceId(invoice.id)}
                    >
                        {invoice.invoice_number}
                    </button>
                    <span className="text-light-muted mt-1 block text-xs lg:hidden">
                        {invoice.customer?.name ?? '-'}
                    </span>
                    <span className="text-light-muted mt-1 block text-xs whitespace-nowrap lg:hidden">
                        Tenggat: {formatDate(invoice.deadline ?? '-')}
                    </span>
                    <span className="mt-1 flex flex-wrap items-center gap-2 lg:hidden">
                        <InvoiceStatusBadge status={invoice.status} />
                        {designBadge(invoice)}
                        <PickupStatusBadge status={invoice.pickup_status} />
                    </span>
                    <span className="mt-1 flex flex-wrap items-center gap-2 lg:hidden">
                        {priorityOf(invoice) === null ? (
                            <span className="text-light-muted text-xs">-</span>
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
                            <Input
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
                        <Button size="sm" onClick={() => navigate('/designer/new-order')}>
                            Pesanan Baru
                        </Button>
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
                                    className="border-light-muted bg-light-surface text-light-text hover:bg-light-surface-2 dark:bg-surface-600 dark:hover:bg-surface-500 inline-flex h-10 items-center rounded-xl border px-4 text-sm font-semibold dark:text-gray-100"
                                    to={`/orders/${detail.id}/receipt`}
                                >
                                    Cetak Nota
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
                        <Spinner className="text-brand-primary h-6 w-6" />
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
                        <dl className="border-light-border bg-light-surface-2 dark:border-surface-300 dark:bg-surface-600 grid gap-3 rounded-xl border px-4 py-3 text-sm sm:grid-cols-2">
                            <div>
                                <dt className="text-light-muted text-xs dark:text-gray-400">Pelanggan</dt>
                                <dd className="font-medium">
                                    {detail.customer?.name ?? '-'}{' '}
                                    {detail.customer?.phone ? `(${detail.customer.phone})` : ''}
                                </dd>
                            </div>
                            <div>
                                <dt className="text-light-muted text-xs dark:text-gray-400">Tanggal</dt>
                                <dd className="font-medium">
                                    {detail.created_date ? formatDate(detail.created_date) : '-'}
                                </dd>
                            </div>
                            <div>
                                <dt className="text-light-muted text-xs dark:text-gray-400">Desainer</dt>
                                <dd className="font-medium">{detail.designer?.name ?? '-'}</dd>
                            </div>
                            <div>
                                <dt className="text-light-muted text-xs dark:text-gray-400">Tenggat</dt>
                                <dd className="font-medium">{formatDate(detail.deadline ?? '-')}</dd>
                            </div>
                            <div>
                                <dt className="text-light-muted text-xs dark:text-gray-400">Sumber</dt>
                                <dd className="font-medium">
                                    {detail.source === 1 ? 'Online' : 'Offline'}
                                </dd>
                            </div>
                            <div>
                                <dt className="text-light-muted text-xs dark:text-gray-400">Status</dt>
                                <dd className="mt-0.5 flex flex-wrap gap-2">
                                    <InvoiceStatusBadge status={detail.status} />
                                    <PickupStatusBadge status={detail.pickup_status} />
                                </dd>
                            </div>
                        </dl>

                        {/* The shared Table sets min-w-full; the important flag lets the scroll region keep columns readable. */}
                        <Table ariaLabel="Item pesanan" className="min-w-[36rem]!">
                            <TableHead>
                                <TableRow>
                                    <TableHeaderCell>Item</TableHeaderCell>
                                    <TableHeaderCell>Status</TableHeaderCell>
                                    <TableHeaderCell className="text-right">Jml</TableHeaderCell>
                                    <TableHeaderCell className="text-right">Harga satuan</TableHeaderCell>
                                    <TableHeaderCell className="text-right">Subtotal</TableHeaderCell>
                                </TableRow>
                            </TableHead>
                            <TableBody>
                                {(detail.orders ?? []).length === 0 ? (
                                    <TableEmpty colSpan={5}>Belum ada item.</TableEmpty>
                                ) : (
                                    (detail.orders ?? []).map((order) => {
                                        const dimensions = order.length != null && order.width != null
                                            ? `${formatQuantity(order.length)} x ${formatQuantity(order.width)}`
                                            : formatQuantity(order.area);
                                        const attributeNames = selectedAttributeNames(
                                            optionsQuery.data?.attributes ?? [],
                                            order.selected_attributes ?? []
                                        );

                                        return (
                                            <TableRow key={order.id}>
                                                <TableCell className="[overflow-wrap:anywhere]">
                                                    <p className="font-medium">{order.file_name ?? 'Item'}</p>
                                                    {order.product || order.material ? (
                                                        <p className="text-light-muted-strong text-xs dark:text-gray-400">
                                                            {[order.product, order.material].filter(Boolean).join(' · ')}
                                                        </p>
                                                    ) : null}
                                                    {quantityDiscountLabel(order.quantity_discount_percent) ? (
                                                        <p className="text-light-muted-strong text-xs dark:text-gray-400">
                                                            {quantityDiscountLabel(order.quantity_discount_percent)}
                                                        </p>
                                                    ) : null}
                                                    <p className="text-light-muted-strong text-xs dark:text-gray-400">
                                                        {dimensions}
                                                    </p>
                                                    {attributeNames.length > 0 ? (
                                                        <p className="text-light-muted-strong text-xs dark:text-gray-400">
                                                            {attributeNames.join(', ')}
                                                        </p>
                                                    ) : null}
                                                    {order.notes ? (
                                                        <p className="text-light-muted-strong text-xs dark:text-gray-400">
                                                            {order.notes}
                                                        </p>
                                                    ) : null}
                                                </TableCell>
                                                <TableCell>
                                                    <OrderStatusBadge status={order.status} />
                                                </TableCell>
                                                <TableCell className="text-right whitespace-nowrap tabular-nums">
                                                    {formatQuantity(order.quantity)}
                                                </TableCell>
                                                <TableCell className="text-right whitespace-nowrap tabular-nums">
                                                    {order.unit_price != null ? formatMoney(order.unit_price) : '-'}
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

                        <Table ariaLabel="Pembayaran">
                            <TableHead>
                                <TableRow>
                                    <TableHeaderCell>Jumlah</TableHeaderCell>
                                    <TableHeaderCell>Metode</TableHeaderCell>
                                    <TableHeaderCell>Jenis</TableHeaderCell>
                                    <TableHeaderCell>Kasir</TableHeaderCell>
                                    <TableHeaderCell>Waktu</TableHeaderCell>
                                </TableRow>
                            </TableHead>
                            <TableBody>
                                {(detail.payments ?? []).length === 0 ? (
                                    <TableEmpty colSpan={5}>Belum ada pembayaran.</TableEmpty>
                                ) : (
                                    (detail.payments ?? []).map((payment) => (
                                        <TableRow key={payment.id}>
                                            <TableCell className="whitespace-nowrap tabular-nums">
                                                {formatMoney(payment.amount)}
                                            </TableCell>
                                            <TableCell>{paymentMethodLabel(payment.payment_method || '-')}</TableCell>
                                            <TableCell>{paymentTypeLabel(payment.type)}</TableCell>
                                            <TableCell>{payment.cashier_name || '-'}</TableCell>
                                            <TableCell className="whitespace-nowrap">
                                                {payment.created_at ? formatDate(payment.created_at) : '-'}
                                            </TableCell>
                                        </TableRow>
                                    ))
                                )}
                            </TableBody>
                        </Table>

                        <div className="border-light-border dark:border-surface-300 flex flex-wrap items-center justify-between gap-2 border-t pt-3 text-sm">
                            <div className="flex flex-wrap items-center gap-x-4 gap-y-1">
                                <span className="text-light-muted-strong dark:text-gray-400">
                                    Diskon: {formatMoney(detail.discount)}
                                </span>
                                <span className="text-light-muted-strong dark:text-gray-400">
                                    DP: {formatMoney(detail.dp_amount)}
                                </span>
                                <span className="text-light-muted-strong dark:text-gray-400">
                                    Sisa tagihan: {formatMoney(detail.accounts_receivable)}
                                </span>
                            </div>
                            <span className="text-base font-bold tabular-nums">
                                Total: {formatMoney(detail.grand_total)}
                            </span>
                        </div>
                    </div>
                )}
            </Modal>
        </div>
    );
}
