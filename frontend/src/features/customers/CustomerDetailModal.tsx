import { useQuery } from '@tanstack/react-query';
import { useEffect, useState } from 'react';

import { api } from '../../api/queries';
import type { Customer } from '../../api/types';
import { useAuth } from '../../auth/useAuth';
import { InvoiceStatusBadge } from '../../components/StatusBadge';
import { whatsAppRowAction } from '../../components/WhatsAppButton';
import { RowActions } from '../../components/ui/RowActions';
import { Button } from '../../components/ui/Button';
import { EmptyState } from '../../components/ui/EmptyState';
import { Modal } from '../../components/ui/Modal';
import { Pagination } from '../../components/ui/Pagination';
import { Spinner } from '../../components/ui/Spinner';
import { StatCard } from '../../components/ui/StatCard';
import {
    Table,
    TableBody,
    TableCell,
    TableEmpty,
    TableHead,
    TableHeaderCell,
    TableRow,
} from '../../components/ui/Table';
import { formatDate } from '../../lib/dates';
import { formatMoney } from '../../lib/money';
import { resolveReceiptSettings } from '../../lib/receiptSettings';
import { normalizeWhatsAppPhone, waPaymentReminderMessage } from '../../lib/whatsapp';

export function CustomerDetailModal({
    customer,
    open,
    onClose,
}: {
    customer: Customer | null;
    open: boolean;
    onClose: () => void;
}) {
    const { user } = useAuth();
    const isOwner = user?.role === 'owner';
    const branchFilter = isOwner ? 'all' : (user?.branch?.id ?? 'own-branch');
    const [page, setPage] = useState(1);
    const customerId = customer?.id ?? null;

    useEffect(() => {
        // oxlint-disable-next-line react/set-state-in-effect
        setPage(1);
    }, [customerId]);

    const query = useQuery({
        queryKey: ['customer-summary', customerId, page, branchFilter],
        queryFn: () =>
            api.customerSummary(customer?.id ?? '', {
                page,
                ...(isOwner ? { branch_id: 'all' } : {}),
            }),
        enabled: open && customer !== null,
    });

    const summary = query.data?.summary;
    const recentInvoices = query.data?.recent_invoices;

    return (
        <Modal
            open={open && customer !== null}
            onClose={onClose}
            title={customer ? `Detail Pelanggan: ${customer.name}` : 'Detail Pelanggan'}
            size="xl"
            footer={
                <Button variant="secondary" onClick={onClose}>
                    Tutup
                </Button>
            }
        >
            {customer ? (
                query.isLoading ? (
                    <div
                        role="status"
                        aria-busy="true"
                        className="flex items-center justify-center py-10"
                    >
                        <Spinner className="text-primary h-6 w-6" />
                    </div>
                ) : query.isError ? (
                    <EmptyState
                        title="Detail pelanggan gagal dimuat"
                        description="Periksa koneksi lalu coba lagi."
                        action={
                            <Button variant="secondary" onClick={() => query.refetch()}>
                                Coba lagi
                            </Button>
                        }
                    />
                ) : summary && recentInvoices ? (
                    <div className="space-y-5">
                        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                            <StatCard
                                label="Total Pesanan"
                                value={String(summary.invoice_count)}
                            />
                            <StatCard
                                label="Total Belanja"
                                value={formatMoney(summary.total_spent)}
                            />
                            <StatCard
                                label="Sudah Dibayar"
                                value={formatMoney(summary.total_paid)}
                            />
                            <StatCard
                                label="Sisa Piutang"
                                value={formatMoney(summary.outstanding_receivable)}
                            />
                        </div>

                        <section className="space-y-3">
                            <h3 className="text-sm font-semibold">Invoice Terbaru</h3>
                            <Table ariaLabel="Invoice terbaru pelanggan">
                                <TableHead>
                                    <TableRow>
                                        <TableHeaderCell>Invoice</TableHeaderCell>
                                        <TableHeaderCell>Tanggal</TableHeaderCell>
                                        <TableHeaderCell>Status</TableHeaderCell>
                                        <TableHeaderCell className="text-right">Total</TableHeaderCell>
                                        <TableHeaderCell className="text-right whitespace-nowrap">
                                            Sisa Piutang
                                        </TableHeaderCell>
                                        <TableHeaderCell className="w-px whitespace-nowrap text-right">Aksi</TableHeaderCell>
                                    </TableRow>
                                </TableHead>
                                <TableBody>
                                    {recentInvoices.data.length === 0 ? (
                                        <TableEmpty colSpan={6}>
                                            Belum ada invoice untuk pelanggan ini.
                                        </TableEmpty>
                                    ) : (
                                        recentInvoices.data.map((invoice) => {
                                            const invoicePhone =
                                                invoice.customer?.phone ?? null;
                                            const phone =
                                                normalizeWhatsAppPhone(invoicePhone) !== null
                                                    ? invoicePhone
                                                    : customer.phone;
                                            const hasValidPhone =
                                                normalizeWhatsAppPhone(phone) !== null;
                                            const canSendReminder =
                                                hasValidPhone &&
                                                invoice.status !== 3 &&
                                                Number(invoice.accounts_receivable) > 0;
                                            const reminderAction = canSendReminder
                                                ? whatsAppRowAction({
                                                      phone,
                                                      label: 'Pengingat Pembayaran',
                                                      key: 'pengingat-pembayaran',
                                                      message: waPaymentReminderMessage({
                                                          invoiceNumber: invoice.invoice_number,
                                                          customerName:
                                                              invoice.customer?.name ??
                                                              customer.name,
                                                          accountsReceivable:
                                                              invoice.accounts_receivable,
                                                          paymentInfo: resolveReceiptSettings(
                                                              invoice.branch?.receipt_settings
                                                          ).payment_info,
                                                      }),
                                                  })
                                                : null;

                                            return (
                                                <TableRow key={invoice.id}>
                                                    <TableCell className="font-medium whitespace-nowrap">
                                                        {invoice.invoice_number}
                                                    </TableCell>
                                                    <TableCell className="whitespace-nowrap">
                                                        {formatDate(invoice.created_date)}
                                                    </TableCell>
                                                    <TableCell>
                                                        <InvoiceStatusBadge status={invoice.status} />
                                                    </TableCell>
                                                    <TableCell className="text-right tabular-nums whitespace-nowrap">
                                                        {formatMoney(invoice.grand_total)}
                                                    </TableCell>
                                                    <TableCell className="text-right tabular-nums whitespace-nowrap">
                                                        {formatMoney(invoice.accounts_receivable)}
                                                    </TableCell>
                                                    <TableCell className="w-px whitespace-nowrap text-right">
                                                        {reminderAction ? (
                                                            <RowActions
                                                                actions={[reminderAction]}
                                                                rowLabel={invoice.invoice_number}
                                                            />
                                                        ) : (
                                                            '-'
                                                        )}
                                                    </TableCell>
                                                </TableRow>
                                            );
                                        })
                                    )}
                                </TableBody>
                            </Table>
                            <Pagination
                                page={recentInvoices.meta.current_page}
                                lastPage={recentInvoices.meta.last_page}
                                total={recentInvoices.meta.total}
                                perPage={recentInvoices.meta.per_page}
                                onPageChange={setPage}
                            />
                        </section>
                    </div>
                ) : null
            ) : null}
        </Modal>
    );
}
