import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';

import { api } from '../../api/queries';
import type { Invoice } from '../../api/types';
import { ResourceTable, type ResourceColumn } from '../../components/ResourceTable';
import { InvoiceStatusBadge } from '../../components/StatusBadge';
import { Button } from '../../components/ui/Button';
import { Card, CardBody, CardHeader } from '../../components/ui/Card';
import { EmptyState } from '../../components/ui/EmptyState';
import { Spinner } from '../../components/ui/Spinner';
import { StatCard } from '../../components/ui/StatCard';
import { Table, TableBody, TableCell, TableEmpty, TableHead, TableHeaderCell, TableRow } from '../../components/ui/Table';
import { formatDate } from '../../lib/dates';
import { formatMoney } from '../../lib/money';
import { CheckoutDialog } from './CheckoutDialog';

// The server totals expenses for Asia/Jakarta today, so the row filter must use the same calendar day.
const jakartaDate = new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Jakarta' });
const hasOffset = /(?:Z|[+-]\d{2}(?::?\d{2})?)$/;

function toJakartaDate(value: string | Date): string {
    if (value instanceof Date) {
        return jakartaDate.format(value);
    }

    if (/^\d{4}-\d{2}-\d{2}$/.test(value)) {
        return value;
    }

    // The API sends either ISO timestamps with an offset or raw Jakarta wall-clock values without one.
    const zoned = hasOffset.test(value) ? value : `${value.replace(' ', 'T')}+07:00`;

    return jakartaDate.format(new Date(zoned));
}

function jakartaToday(): string {
    return toJakartaDate(new Date());
}

export function CashierPaymentsPage() {
    const [selected, setSelected] = useState<Invoice | null>(null);

    const dashboard = useQuery({
        queryKey: ['dashboard', 'cashier'],
        queryFn: () => api.dashboard(),
    });

    const data = dashboard.data?.role === 'cashier' ? dashboard.data : null;
    const today = jakartaToday();
    // Server sends the latest expenses of any date; the panel and its total claim "today".
    const todaysExpenses = (data?.expenses ?? []).filter(
        (expense) => toJakartaDate(expense.incurred_at) === today,
    );

    const columns: Array<ResourceColumn<Invoice>> = [
        {
            header: 'Invoice',
            sortKey: 'invoice_number',
            cell: (invoice) => invoice.invoice_number,
        },
        {
            header: 'Pelanggan',
            className: 'hidden sm:table-cell',
            cell: (invoice) => invoice.customer?.name ?? '-',
        },
        {
            header: 'Status',
            sortKey: 'status',
            cell: (invoice) => <InvoiceStatusBadge status={invoice.status} />,
        },
        {
            header: 'Total',
            sortKey: 'grand_total',
            className: 'hidden text-right tabular-nums whitespace-nowrap sm:table-cell',
            cell: (invoice) => formatMoney(invoice.grand_total),
        },
        {
            header: 'Sisa Tagihan',
            sortKey: 'accounts_receivable',
            className: 'text-right tabular-nums whitespace-nowrap',
            cell: (invoice) => formatMoney(invoice.accounts_receivable),
        },
        {
            header: 'Aksi',
            className:
                'bg-light-surface border-light-border lg:sticky lg:right-0 border-l dark:border-surface-300 dark:bg-surface-700',
            cell: (invoice) => (
                <Button size="sm" onClick={() => setSelected(invoice)}>
                    Bayar
                </Button>
            ),
        },
    ];

    return (
        <div className="space-y-6">
            <ResourceTable
                eyebrow="Kasir"
                title="Antrean Pembayaran"
                heading="Antrean tagihan"
                description="Invoice belum dibayar dan DP yang menunggu pembayaran."
                queryKey={['cashier', 'invoices']}
                // shortcut: the endpoint has no "not paid" filter, so this drops paid rows from the fetched page; meta still counts them
                queryFn={async ({ page, sort, direction }) => {
                    const response = await api.invoices({ page, sort, direction });

                    return {
                        ...response,
                        data: response.data.filter((invoice) => invoice.status !== 2),
                    };
                }}
                columns={columns}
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
                                <Spinner className="text-brand-primary h-5 w-5" />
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
                                                <TableCell>{invoice.invoice_number}</TableCell>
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
                            <p className="text-light-muted text-xs dark:text-gray-400">10 entri terbaru</p>
                        </div>
                        {data ? (
                            <p className="text-light-muted text-[10px] font-semibold uppercase tracking-wider tabular-nums dark:text-gray-400">
                                Total {formatMoney(data.stats.expenses_today)}
                            </p>
                        ) : null}
                    </CardHeader>
                    <CardBody>
                        {dashboard.isLoading ? (
                            <div role="status" className="flex justify-center py-6">
                                <Spinner className="text-brand-primary h-5 w-5" />
                            </div>
                        ) : dashboard.isError ? (
                            <EmptyState
                                title="Pengeluaran gagal dimuat"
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
                                        <TableHeaderCell>Tanggal</TableHeaderCell>
                                        <TableHeaderCell>Deskripsi</TableHeaderCell>
                                        <TableHeaderCell className="text-right">Jumlah</TableHeaderCell>
                                    </TableRow>
                                </TableHead>
                                <TableBody>
                                    {todaysExpenses.length > 0 ? (
                                        todaysExpenses.map((expense) => (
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
