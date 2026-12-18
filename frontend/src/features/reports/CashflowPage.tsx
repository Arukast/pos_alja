import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';

import { api } from '../../api/queries';
import type { CashflowByMethod } from '../../api/types';
import { useAuth } from '../../auth/useAuth';
import { PageBanner } from '../../components/PageBanner';
import { ReportFilterBar, type ReportDraft } from '../../components/ReportFilterBar';
import { Badge } from '../../components/ui/Badge';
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
import { formatDateTime, todayIso } from '../../lib/dates';
import { paymentMethodLabel } from '../../lib/labels';
import { formatMoney } from '../../lib/money';

const categoryLabels: Record<string, string> = {
    payment: 'Pembayaran',
    refund: 'Pengembalian Dana',
    expense: 'Pengeluaran',
    purchase: 'Pembelian Bahan',
    supplier_payment: 'Pembayaran Pemasok',
};

const methodKeys = ['Cash', 'Transfer', 'QRIS'] as const;

const emptyMethod: CashflowByMethod = {
    in: '0.00',
    out: '0.00',
    net: '0.00',
    refunds: '0.00',
    expenses: '0.00',
    purchases: '0.00',
};

function categoryLabel(category: string): string {
    return categoryLabels[category] ?? category;
}

export function CashflowPage() {
    const today = todayIso();
    const { user } = useAuth();
    const isOwner = user?.role === 'owner';
    const role = isOwner ? 'owner' : 'manager';
    const branchesQuery = useBranches(isOwner);
    const { exporting, notice, clearNotice, exportReport } = useReportExport('cashflow');
    const [draft, setDraft] = useState<ReportDraft>({
        period: 'daily',
        start: today,
        end: today,
        branch: isOwner ? 'all' : '',
    });
    const [applied, setApplied] = useState(draft);
    const [entriesPage, setEntriesPage] = useState(1);

    const reportParams = {
        period: applied.period,
        ...(isOwner ? { branch_id: applied.branch } : {}),
        start_date: applied.start,
        end_date: applied.end,
    };

    const query = useQuery({
        queryKey: ['report', 'cashflow', role, applied, entriesPage],
        queryFn: () => api.report.cashflow({ ...reportParams, entries_page: entriesPage }),
    });

    const showBranchColumn = isOwner && applied.branch === 'all';
    const columnCount = showBranchColumn ? 8 : 7;

    const directPurchasesTotal = query.data?.direct_purchases_total;
    const supplierPaymentsTotal = query.data?.supplier_payments_total;
    const purchasesTotal = formatMoney(
        (Number(directPurchasesTotal) || 0) + (Number(supplierPaymentsTotal) || 0)
    );
    const purchaseBreakdown = [
        directPurchasesTotal ? `Pembelian langsung ${formatMoney(directPurchasesTotal)}` : null,
        supplierPaymentsTotal ? `Pembayaran pemasok ${formatMoney(supplierPaymentsTotal)}` : null,
    ]
        .filter((part): part is string => part !== null)
        .join(' · ');

    return (
        <div className="space-y-6">
            <PageBanner
                eyebrow={isOwner ? 'Analitik Pemilik' : 'Analitik Cabang'}
                title="Laporan Arus Kas"
                description="Kas masuk, kas keluar, dan arus kas bersih dari pembayaran, pengembalian dana, pengeluaran, pembelian bahan, dan pembayaran pemasok."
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
                    setEntriesPage(1);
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
                    title="Arus kas gagal dimuat"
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
                    <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                        <StatCard
                            label="Kas Masuk"
                            value={formatMoney(query.data.total_in)}
                            hint="Total pembayaran yang diterima"
                        />
                        <StatCard
                            label="Kas Keluar"
                            value={formatMoney(query.data.total_out)}
                            hint="Pengembalian dana, pengeluaran, pembelian, dan pemasok"
                        />
                        <StatCard
                            label="Arus Kas Bersih"
                            value={formatMoney(query.data.net_cashflow)}
                            hint="Kas masuk dikurangi kas keluar"
                        />
                    </div>

                    <Card className="min-w-0">
                        <CardHeader>
                            <h2 className="font-semibold">Arus Kas per Metode</h2>
                        </CardHeader>
                        <CardBody>
                            <Table ariaLabel="Arus Kas per Metode">
                                <TableHead>
                                    <TableRow>
                                        <TableHeaderCell>Metode</TableHeaderCell>
                                        <TableHeaderCell className="text-right whitespace-nowrap">Masuk</TableHeaderCell>
                                        <TableHeaderCell className="text-right whitespace-nowrap">Keluar</TableHeaderCell>
                                        <TableHeaderCell className="text-right whitespace-nowrap">Bersih</TableHeaderCell>
                                        <TableHeaderCell className="text-right whitespace-nowrap">Pengembalian Dana</TableHeaderCell>
                                        <TableHeaderCell className="text-right whitespace-nowrap">Pengeluaran</TableHeaderCell>
                                        <TableHeaderCell className="text-right whitespace-nowrap">Pembelian &amp; Pemasok</TableHeaderCell>
                                    </TableRow>
                                </TableHead>
                                <TableBody>
                                    {methodKeys.map((method) => {
                                        const row = query.data.by_method[method] ?? emptyMethod;

                                        return (
                                            <TableRow key={method}>
                                                <TableCell className="whitespace-nowrap">
                                                    {paymentMethodLabel(method)}
                                                </TableCell>
                                                <TableCell className="text-right tabular-nums whitespace-nowrap">
                                                    {formatMoney(row.in)}
                                                </TableCell>
                                                <TableCell className="text-right tabular-nums whitespace-nowrap">
                                                    {formatMoney(row.out)}
                                                </TableCell>
                                                <TableCell className="text-right tabular-nums whitespace-nowrap">
                                                    {formatMoney(row.net)}
                                                </TableCell>
                                                <TableCell className="text-right tabular-nums whitespace-nowrap">
                                                    {formatMoney(row.refunds)}
                                                </TableCell>
                                                <TableCell className="text-right tabular-nums whitespace-nowrap">
                                                    {formatMoney(row.expenses)}
                                                </TableCell>
                                                <TableCell className="text-right tabular-nums whitespace-nowrap">
                                                    {formatMoney(row.purchases)}
                                                </TableCell>
                                            </TableRow>
                                        );
                                    })}
                                </TableBody>
                            </Table>
                        </CardBody>
                    </Card>

                    <section className="space-y-3">
                        <h2 className="font-semibold">Komposisi Kas Keluar</h2>
                        <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                            <StatCard
                                label="Pengembalian Dana"
                                value={formatMoney(query.data.refunds_total)}
                                hint="Dana yang dikembalikan ke pelanggan"
                            />
                            <StatCard
                                label="Pengeluaran Operasional"
                                value={formatMoney(query.data.expenses_total)}
                                hint="Biaya operasional tanpa yang dibatalkan"
                            />
                            <StatCard
                                label="Pembelian Bahan & Hutang Pemasok"
                                value={purchasesTotal}
                                hint={purchaseBreakdown || undefined}
                            />
                        </div>
                    </section>

                    <Card className="min-w-0">
                        <CardHeader>
                            <h2 className="font-semibold">Catatan Arus Kas</h2>
                        </CardHeader>
                        <CardBody>
                            <div className="space-y-3">
                                <Table ariaLabel="Catatan Arus Kas">
                                    <TableHead>
                                        <TableRow>
                                            <TableHeaderCell>Tanggal</TableHeaderCell>
                                            {showBranchColumn ? <TableHeaderCell>Cabang</TableHeaderCell> : null}
                                            <TableHeaderCell>Arah</TableHeaderCell>
                                            <TableHeaderCell>Kategori</TableHeaderCell>
                                            <TableHeaderCell>Referensi</TableHeaderCell>
                                            <TableHeaderCell>Deskripsi</TableHeaderCell>
                                            <TableHeaderCell>Metode</TableHeaderCell>
                                            <TableHeaderCell className="text-right whitespace-nowrap">Jumlah</TableHeaderCell>
                                        </TableRow>
                                    </TableHead>
                                    <TableBody>
                                        {query.data.entries.data.length === 0 ? (
                                            <TableEmpty colSpan={columnCount}>
                                                Belum ada arus kas pada periode ini.
                                            </TableEmpty>
                                        ) : (
                                            query.data.entries.data.map((entry, index) => {
                                                const isIncoming = entry.direction === 'in';

                                                return (
                                                    <TableRow key={`${entry.date}-${entry.reference}-${index}`}>
                                                        <TableCell className="whitespace-nowrap">
                                                            {formatDateTime(entry.date)}
                                                        </TableCell>
                                                        {showBranchColumn ? (
                                                            <TableCell>{entry.branch_name || '-'}</TableCell>
                                                        ) : null}
                                                        <TableCell>
                                                            <Badge tone={isIncoming ? 'success' : 'danger'}>
                                                                {isIncoming ? 'Masuk' : 'Keluar'}
                                                            </Badge>
                                                        </TableCell>
                                                        <TableCell className="whitespace-nowrap">
                                                            {categoryLabel(entry.category)}
                                                        </TableCell>
                                                        <TableCell>{entry.reference || '-'}</TableCell>
                                                        <TableCell>{entry.description || '-'}</TableCell>
                                                        <TableCell className="whitespace-nowrap">
                                                            {paymentMethodLabel(entry.payment_method)}
                                                        </TableCell>
                                                        <TableCell className="text-right tabular-nums whitespace-nowrap">
                                                            {formatMoney(entry.amount)}
                                                        </TableCell>
                                                    </TableRow>
                                                );
                                            })
                                        )}
                                    </TableBody>
                                </Table>
                                <Pagination
                                    page={query.data.entries.meta.current_page}
                                    lastPage={query.data.entries.meta.last_page}
                                    total={query.data.entries.meta.total}
                                    perPage={query.data.entries.meta.per_page}
                                    onPageChange={setEntriesPage}
                                />
                            </div>
                        </CardBody>
                    </Card>
                </>
            ) : null}

            {notice ? (
                <Toast message={notice.message} tone={notice.tone} onClose={clearNotice} />
            ) : null}
        </div>
    );
}
