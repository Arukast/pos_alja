import { useQuery } from '@tanstack/react-query';
import { ReceiptText, Wallet } from 'lucide-react';
import { useState } from 'react';
import { Link, useNavigate } from 'react-router';

import { api } from '../../api/queries';
import type { Invoice } from '../../api/types';
import { ResourceTable, type ResourceColumn } from '../../components/ResourceTable';
import { InvoiceStatusBadge } from '../../components/StatusBadge';
import { whatsAppRowAction } from '../../components/WhatsAppButton';
import type { RowAction } from '../../components/ui/RowActions';
import { Badge } from '../../components/ui/Badge';
import { Button } from '../../components/ui/Button';
import { Card, CardBody, CardHeader } from '../../components/ui/Card';
import { EmptyState } from '../../components/ui/EmptyState';
import { Spinner } from '../../components/ui/Spinner';
import { StatCard } from '../../components/ui/StatCard';
import { Table, TableBody, TableCell, TableEmpty, TableHead, TableHeaderCell, TableRow } from '../../components/ui/Table';
import { formatDate } from '../../lib/dates';
import { formatMoney } from '../../lib/money';
import { resolveReceiptSettings } from '../../lib/receiptSettings';
import { waPaymentReminderMessage } from '../../lib/whatsapp';
import { CheckoutDialog } from './CheckoutDialog';

// The server totals expenses for Asia/Jakarta today, so the row filter must use the same calendar day.
const jakartaDate = new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Jakarta' });

/** Paid invoices are excluded server-side; the page never filters the response locally. */
export const paymentInvoiceFilters = { unpaid: 1 } as const;

function jakartaToday(): string {
    return jakartaDate.format(new Date());
}

export function CashierPaymentsPage() {
    const navigate = useNavigate();
    const [selected, setSelected] = useState<Invoice | null>(null);

    const dashboard = useQuery({
        queryKey: ['dashboard', 'cashier'],
        queryFn: () => api.dashboard(),
    });

    const data = dashboard.data?.role === 'cashier' ? dashboard.data : null;
    const today = jakartaToday();
    const todaysExpenses = useQuery({
        queryKey: ['cashier', 'expenses', today],
        queryFn: () => api.expenses({ from: today, to: today, page: 1 }),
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
                        <InvoiceStatusBadge status={invoice.status} />
                    </span>
                    <span className="text-on-surface-variant mt-1 block text-xs whitespace-nowrap sm:hidden">
                        Sisa: {formatMoney(invoice.accounts_receivable)}
                    </span>
                </>
            ),
        },
        {
            header: 'Pelanggan',
            className: 'hidden sm:table-cell',
            cell: (invoice) => invoice.customer?.name ?? '-',
        },
        {
            header: 'Status',
            sortKey: 'status',
            className: 'hidden sm:table-cell',
            cell: (invoice) => <InvoiceStatusBadge status={invoice.status} />,
        },
        {
            header: 'Total',
            sortKey: 'grand_total',
            className: 'hidden text-right tabular-nums whitespace-nowrap sm:table-cell',
            cell: (invoice) => formatMoney(invoice.grand_total),
        },
        {
            header: 'DP',
            sortKey: 'dp_amount',
            className: 'hidden text-right tabular-nums whitespace-nowrap lg:table-cell',
            cell: (invoice) => formatMoney(invoice.dp_amount),
        },
        {
            header: 'Min DP',
            className: 'hidden text-right tabular-nums whitespace-nowrap md:table-cell',
            cell: (invoice) => (
                <>
                    {`${Number(invoice.effective_min_dp_percent ?? 70)}%`}
                    {invoice.min_dp_override_percent != null ? (
                        <Badge tone="warning" className="ml-2">
                            Diatur khusus
                        </Badge>
                    ) : null}
                </>
            ),
        },
        {
            header: 'Sisa Tagihan',
            sortKey: 'accounts_receivable',
            className: 'hidden text-right tabular-nums whitespace-nowrap sm:table-cell',
            cell: (invoice) => formatMoney(invoice.accounts_receivable),
        },
    ];

    return (
        <div className="space-y-6">
            <ResourceTable
                density="compact"
                eyebrow="Kasir"
                title="Antrean Pembayaran"
                heading="Antrean tagihan"
                description="Invoice belum dibayar dan DP yang menunggu pembayaran."
                queryKey={['cashier', 'invoices']}
                queryFn={({ page, sort, direction }) =>
                    api.invoices({ page, sort, direction, ...paymentInvoiceFilters })
                }
                columns={columns}
                actions={(invoice): RowAction[] => {
                    const canRemind =
                        Number(invoice.accounts_receivable) > 0 && invoice.status !== 3;
                    const phone = invoice.customer?.phone ?? null;
                    const reminderAction =
                        canRemind && phone
                            ? whatsAppRowAction({
                                  phone,
                                  label: 'Pengingat Pembayaran',
                                  key: 'pengingat-pembayaran',
                                  message: waPaymentReminderMessage({
                                      invoiceNumber: invoice.invoice_number,
                                      customerName: invoice.customer?.name ?? '',
                                      accountsReceivable: invoice.accounts_receivable,
                                      paymentInfo: resolveReceiptSettings(
                                          invoice.branch?.receipt_settings
                                      ).payment_info,
                                  }),
                              })
                            : null;

                    return [
                        {
                            key: 'bayar',
                            label: 'Bayar',
                            icon: Wallet,
                            onSelect: () => setSelected(invoice),
                        },
                        {
                            key: 'nota',
                            label: 'Nota',
                            icon: ReceiptText,
                            onSelect: () => navigate(`/orders/${invoice.id}/receipt`),
                        },
                        ...(reminderAction ? [reminderAction] : []),
                    ];
                }}
                rowLabel={(invoice) => invoice.invoice_number}
                showSummary={false}
                cardActions={data ? (
                    <div className="grid w-full gap-4 sm:grid-cols-2 xl:grid-cols-4">
                        <StatCard label="Menunggu Pembayaran" value={String(data.stats.awaiting_checkout)} />
                        <StatCard label="DP Diterima Hari Ini" value={formatMoney(data.stats.dp_collected_today)} />
                        <StatCard label="Pelunasan Hari Ini" value={formatMoney(data.stats.settlements_today)} />
                        <StatCard label="Pengeluaran Hari Ini" value={formatMoney(data.stats.expenses_today)} />
                    </div>
                ) : null}
                emptyMessage="Belum ada invoice menunggu pembayaran."
            />

            <div className="grid gap-6 xl:grid-cols-2">
                <Card className="min-w-0">
                    <CardHeader>
                        <h2 className="font-semibold">Siap diambil</h2>
                    </CardHeader>
                    <CardBody>
                        {dashboard.isLoading ? (
                            <div role="status" className="flex justify-center py-6">
                                <Spinner className="text-primary h-5 w-5" />
                            </div>
                        ) : dashboard.isError ? (
                            <EmptyState
                                title="Daftar siap diambil gagal dimuat"
                                description="Periksa koneksi lalu coba lagi."
                                action={
                                    <Button variant="secondary" onClick={() => dashboard.refetch()}>
                                        Coba lagi
                                    </Button>
                                }
                            />
                        ) : (
                            <Table>
                                <TableHead>
                                    <TableRow>
                                        <TableHeaderCell>Invoice</TableHeaderCell>
                                        <TableHeaderCell>Pelanggan</TableHeaderCell>
                                        <TableHeaderCell className="text-right">Total</TableHeaderCell>
                                    </TableRow>
                                </TableHead>
                                <TableBody>
                                    {data && data.pickup_queue.length > 0 ? (
                                        data.pickup_queue.map((invoice) => (
                                            <TableRow key={invoice.id}>
                                                <TableCell>
                                                    <Link
                                                        to={`/orders/${invoice.id}/receipt`}
                                                        className="text-primary focus-visible:ring-focus-ring focus-visible:ring-offset-surface rounded-sm text-left font-medium whitespace-nowrap hover:underline focus-visible:ring-2 focus-visible:outline-none"
                                                    >
                                                        {invoice.invoice_number}
                                                    </Link>
                                                </TableCell>
                                                <TableCell>{invoice.customer?.name ?? '-'}</TableCell>
                                                <TableCell className="text-right tabular-nums whitespace-nowrap">
                                                    {formatMoney(invoice.grand_total)}
                                                </TableCell>
                                            </TableRow>
                                        ))
                                    ) : (
                                        <TableEmpty colSpan={3}>Belum ada pesanan siap diambil.</TableEmpty>
                                    )}
                                </TableBody>
                            </Table>
                        )}
                    </CardBody>
                </Card>

                <Card className="min-w-0">
                    <CardHeader>
                        <div className="min-w-0">
                            <h2 className="font-semibold">Pengeluaran hari ini</h2>
                            <p className="text-on-surface-variant text-xs">Hanya hari ini</p>
                        </div>
                        {data ? (
                            <p className="text-on-surface-variant text-[10px] font-semibold uppercase tracking-wider tabular-nums">
                                Total {formatMoney(data.stats.expenses_today)}
                            </p>
                        ) : null}
                    </CardHeader>
                    <CardBody>
                        {todaysExpenses.isLoading ? (
                            <div role="status" className="flex justify-center py-6">
                                <Spinner className="text-primary h-5 w-5" />
                            </div>
                        ) : todaysExpenses.isError ? (
                            <EmptyState
                                title="Pengeluaran gagal dimuat"
                                description="Periksa koneksi lalu coba lagi."
                                action={
                                    <Button variant="secondary" onClick={() => todaysExpenses.refetch()}>
                                        Coba lagi
                                    </Button>
                                }
                            />
                        ) : (
                            <Table>
                                <TableHead>
                                    <TableRow>
                                        <TableHeaderCell>Tanggal</TableHeaderCell>
                                        <TableHeaderCell>Deskripsi</TableHeaderCell>
                                        <TableHeaderCell className="text-right">Jumlah</TableHeaderCell>
                                    </TableRow>
                                </TableHead>
                                <TableBody>
                                    {todaysExpenses.data && todaysExpenses.data.data.length > 0 ? (
                                        todaysExpenses.data.data.map((expense) => (
                                            <TableRow key={expense.id}>
                                                <TableCell>{formatDate(expense.incurred_at)}</TableCell>
                                                <TableCell>{expense.description ?? '-'}</TableCell>
                                                <TableCell className="text-right tabular-nums whitespace-nowrap">
                                                    {formatMoney(expense.amount)}
                                                </TableCell>
                                            </TableRow>
                                        ))
                                    ) : (
                                        <TableEmpty colSpan={3}>Belum ada pengeluaran hari ini.</TableEmpty>
                                    )}
                                </TableBody>
                            </Table>
                        )}
                    </CardBody>
                </Card>
            </div>

            {selected ? (
                <CheckoutDialog invoice={selected} onClose={() => setSelected(null)} />
            ) : null}
        </div>
    );
}
