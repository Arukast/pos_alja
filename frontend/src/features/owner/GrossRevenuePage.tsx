import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';

import { api } from '../../api/queries';
import { useAuth } from '../../auth/useAuth';
import { PageBanner } from '../../components/PageBanner';
import { ReportFilterBar, type ReportDraft } from '../../components/ReportFilterBar';
import { Button } from '../../components/ui/Button';
import { Card, CardBody, CardHeader } from '../../components/ui/Card';
import { EmptyState } from '../../components/ui/EmptyState';
import { Pagination } from '../../components/ui/Pagination';
import { Spinner } from '../../components/ui/Spinner';
import { StatCard } from '../../components/ui/StatCard';
import { Table, TableBody, TableCell, TableEmpty, TableHead, TableHeaderCell, TableRow } from '../../components/ui/Table';
import { Toast } from '../../components/ui/Toast';
import { useBranches } from '../../hooks/useBranches';
import { useReportExport } from '../../hooks/useReportExport';
import { formatDate, todayIso } from '../../lib/dates';
import { paymentMethodLabel } from '../../lib/labels';
import { formatMoney } from '../../lib/money';

export function GrossRevenuePage() {
    const today = todayIso();
    const { user } = useAuth();
    const isOwner = user?.role === 'owner';
    const branchesQuery = useBranches(isOwner);
    const { exporting, notice, clearNotice, exportReport } = useReportExport('gross-revenue');
    const [draft, setDraft] = useState<ReportDraft>({
        period: 'daily',
        start: today,
        end: today,
        branch: isOwner ? 'all' : '',
    });
    const [applied, setApplied] = useState(draft);
    const [paymentsPage, setPaymentsPage] = useState(1);
    const [refundsPage, setRefundsPage] = useState(1);

    const reportParams = {
        period: applied.period,
        ...(isOwner ? { branch_id: applied.branch } : {}),
        start_date: applied.start,
        end_date: applied.end,
    };

    const query = useQuery({
        queryKey: [
            'report',
            'gross-revenue',
            isOwner ? 'owner' : 'manager',
            applied,
            paymentsPage,
            refundsPage,
        ],
        queryFn: () =>
            api.report.grossRevenue({
                ...reportParams,
                payments_page: paymentsPage,
                refunds_page: refundsPage,
            }),
    });

    const refundsTotal = query.data?.refunds_total;
    const refunds = query.data?.refunds?.data ?? [];
    const showRefundsCard = (query.data?.refunds?.meta.total ?? 0) > 0;
    const showBranchColumn = isOwner && applied.branch === 'all';

    return (
        <div className="space-y-6">
            <PageBanner
                eyebrow={isOwner ? 'Analitik Pemilik' : 'Analitik Cabang'}
                title="Rincian Kas Diterima"
                description="Pembayaran yang diterima (Kas Diterima) berdasarkan metode, cabang, dan periode; terpisah dari pendapatan akrual."
            />
            <ReportFilterBar
                draft={draft}
                branches={branchesQuery.data?.data ?? []}
                loading={query.isFetching}
                showBranch={isOwner}
                exporting={exporting}
                onChange={setDraft}
                onApply={(next) => {
                    setApplied(next ?? draft);
                    setPaymentsPage(1);
                    setRefundsPage(1);
                }}
                onExport={(format) => void exportReport(format, reportParams)}
            />

            {query.isLoading ? (
                <Card>
                    <div role="status" className="flex items-center justify-center px-5 py-16">
                        <Spinner className="text-primary h-6 w-6" />
                    </div>
                </Card>
            ) : null}

            {query.isError || (query.isPaused && query.data === undefined) ? (
                <EmptyState
                    title="Kas diterima gagal dimuat"
                    description="Periksa koneksi lalu coba lagi."
                    action={
                        <Button variant="secondary" onClick={() => query.refetch()}>
                            Coba lagi
                        </Button>
                    }
                />
            ) : null}

            {query.data ? (
                <>
                    <div
                        className={`grid gap-4 sm:grid-cols-2 ${refundsTotal !== undefined ? 'xl:grid-cols-5' : 'xl:grid-cols-4'}`}
                    >
                        <StatCard label="Total Diterima" value={formatMoney(query.data.grand_total)} />
                        <StatCard label="Tunai" value={formatMoney(query.data.cash_total)} />
                        <StatCard label="Transfer" value={formatMoney(query.data.transfer_total)} />
                        <StatCard label="QRIS" value={formatMoney(query.data.qris_total)} />
                        {refundsTotal !== undefined ? (
                            <StatCard
                                label="Pengembalian Dana"
                                value={formatMoney(refundsTotal)}
                                hint="Total dana dikembalikan pada periode ini"
                            />
                        ) : null}
                    </div>

                    <Card>
                        <CardHeader>
                            <h2 className="font-semibold">Catatan Pembayaran</h2>
                        </CardHeader>
                        <CardBody>
                            <Table>
                                <TableHead>
                                    <TableRow>
                                        <TableHeaderCell>Tanggal</TableHeaderCell>
                                        <TableHeaderCell>Invoice</TableHeaderCell>
                                        <TableHeaderCell>Pelanggan</TableHeaderCell>
                                        {showBranchColumn ? (
                                            <TableHeaderCell>Cabang</TableHeaderCell>
                                        ) : null}
                                        <TableHeaderCell>Metode</TableHeaderCell>
                                        <TableHeaderCell className="text-right">Jumlah</TableHeaderCell>
                                    </TableRow>
                                </TableHead>
                                <TableBody>
                                    {query.data.payments.data.length === 0 ? (
                                        <TableEmpty colSpan={showBranchColumn ? 6 : 5}>
                                            Belum ada pembayaran pada periode ini.
                                        </TableEmpty>
                                    ) : (
                                        query.data.payments.data.map((payment) => (
                                            <TableRow key={payment.id}>
                                                <TableCell>{formatDate(payment.created_at)}</TableCell>
                                                <TableCell>{payment.invoice_number ?? '-'}</TableCell>
                                                <TableCell>{payment.customer_name ?? '-'}</TableCell>
                                                {showBranchColumn ? (
                                                    <TableCell>{payment.branch_name ?? '-'}</TableCell>
                                                ) : null}
                                                <TableCell>{paymentMethodLabel(payment.payment_method)}</TableCell>
                                                <TableCell className="text-right tabular-nums whitespace-nowrap">
                                                    {formatMoney(payment.amount)}
                                                </TableCell>
                                            </TableRow>
                                        ))
                                    )}
                                </TableBody>
                            </Table>
                            <Pagination
                                page={query.data.payments.meta.current_page}
                                lastPage={query.data.payments.meta.last_page}
                                total={query.data.payments.meta.total}
                                perPage={query.data.payments.meta.per_page}
                                onPageChange={setPaymentsPage}
                            />
                        </CardBody>
                    </Card>

                    {showRefundsCard ? (
                        <Card>
                            <CardHeader>
                                <h2 className="font-semibold">Catatan Pengembalian Dana</h2>
                            </CardHeader>
                            <CardBody>
                                <Table ariaLabel="Catatan Pengembalian Dana">
                                    <TableHead>
                                        <TableRow>
                                            <TableHeaderCell>Tanggal</TableHeaderCell>
                                            <TableHeaderCell>Invoice</TableHeaderCell>
                                            <TableHeaderCell>Pelanggan</TableHeaderCell>
                                            {showBranchColumn ? (
                                                <TableHeaderCell>Cabang</TableHeaderCell>
                                            ) : null}
                                            <TableHeaderCell>Metode</TableHeaderCell>
                                            <TableHeaderCell className="text-right">Jumlah</TableHeaderCell>
                                            <TableHeaderCell>Alasan</TableHeaderCell>
                                        </TableRow>
                                    </TableHead>
                                    <TableBody>
                                        {refunds.map((refund) => (
                                            <TableRow key={refund.id}>
                                                <TableCell className="whitespace-nowrap">
                                                    {formatDate(refund.refunded_at)}
                                                </TableCell>
                                                <TableCell>{refund.invoice_number ?? '-'}</TableCell>
                                                <TableCell>{refund.customer_name ?? '-'}</TableCell>
                                                {showBranchColumn ? (
                                                    <TableCell>{refund.branch_name ?? '-'}</TableCell>
                                                ) : null}
                                                <TableCell>{paymentMethodLabel(refund.refund_method)}</TableCell>
                                                <TableCell className="text-right tabular-nums whitespace-nowrap">
                                                    {formatMoney(refund.amount)}
                                                </TableCell>
                                                <TableCell>{refund.reason || '-'}</TableCell>
                                            </TableRow>
                                        ))}
                                    </TableBody>
                                </Table>
                                <Pagination
                                    page={query.data.refunds.meta.current_page}
                                    lastPage={query.data.refunds.meta.last_page}
                                    total={query.data.refunds.meta.total}
                                    perPage={query.data.refunds.meta.per_page}
                                    onPageChange={setRefundsPage}
                                />
                            </CardBody>
                        </Card>
                    ) : null}
                </>
            ) : null}

            {notice ? (
                <Toast message={notice.message} tone={notice.tone} onClose={clearNotice} />
            ) : null}
        </div>
    );
}
