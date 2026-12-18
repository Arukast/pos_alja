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
import { formatMoney } from '../../lib/money';

export function NetProfitPage() {
    const today = todayIso();
    const { user } = useAuth();
    const isOwner = user?.role === 'owner';
    const branchesQuery = useBranches(isOwner);
    const { exporting, notice, clearNotice, exportReport } = useReportExport('net-profit');
    const [draft, setDraft] = useState<ReportDraft>({
        period: 'daily',
        start: today,
        end: today,
        branch: isOwner ? 'all' : '',
    });
    const [applied, setApplied] = useState(draft);
    const [invoicesPage, setInvoicesPage] = useState(1);
    const [wastedMaterialsPage, setWastedMaterialsPage] = useState(1);
    const [expensesPage, setExpensesPage] = useState(1);

    const reportParams = {
        period: applied.period,
        ...(isOwner ? { branch_id: applied.branch } : {}),
        start_date: applied.start,
        end_date: applied.end,
    };

    const query = useQuery({
        queryKey: [
            'report',
            'net-profit',
            isOwner ? 'owner' : 'manager',
            applied,
            invoicesPage,
            wastedMaterialsPage,
            expensesPage,
        ],
        queryFn: () =>
            api.report.netProfit({
                ...reportParams,
                invoices_page: invoicesPage,
                wasted_materials_page: wastedMaterialsPage,
                expenses_page: expensesPage,
            }),
    });

    const refundsTotal = query.data?.refunds_total;
    const showBranchColumn = isOwner && applied.branch === 'all';

    return (
        <div className="space-y-6">
            <PageBanner
                eyebrow={isOwner ? 'Analitik Pemilik' : 'Analitik Cabang'}
                title="Rincian Laba Bersih"
                description="Laba bersih akrual: pendapatan invoice aktif dikurangi HPP dan biaya operasional; kas diterima ditampilkan terpisah."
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
                    setInvoicesPage(1);
                    setWastedMaterialsPage(1);
                    setExpensesPage(1);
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
                    title="Laba bersih gagal dimuat"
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
                        className={`grid gap-4 sm:grid-cols-2 ${refundsTotal !== undefined ? 'xl:grid-cols-6' : 'xl:grid-cols-5'}`}
                    >
                        <StatCard
                            label="Laba Bersih"
                            value={formatMoney(query.data.net_profit)}
                            hint={`${query.data.margin_rate.toFixed(2)}% margin dari pendapatan akrual`}
                        />
                        <StatCard
                            label="Pendapatan Akrual"
                            value={formatMoney(query.data.revenue)}
                            hint="Total invoice aktif pada periode ini"
                        />
                        <StatCard
                            label="Kas Diterima"
                            value={formatMoney(query.data.cash_collected)}
                            hint={
                                refundsTotal !== undefined
                                    ? 'Kas diterima bersih setelah pengembalian dana'
                                    : 'Pembayaran yang diterima pada periode ini'
                            }
                        />
                        {refundsTotal !== undefined ? (
                            <StatCard
                                label="Pengembalian Dana"
                                value={formatMoney(refundsTotal)}
                                hint="Total dana dikembalikan pada periode ini"
                            />
                        ) : null}
                        <StatCard
                            label="Total HPP"
                            value={formatMoney(query.data.total_hpp)}
                            hint="HPP invoice ditambah bahan terbuang"
                        />
                        <StatCard
                            label="Pengeluaran"
                            value={formatMoney(query.data.expenses_total)}
                            hint="Biaya operasional tanpa yang dibatalkan"
                        />
                    </div>

                    <section className="space-y-3">
                        <h2 className="font-semibold">Rincian HPP</h2>
                        <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                            <StatCard
                                label="Invoice HPP"
                                value={formatMoney(query.data.invoice_cost_total)}
                                hint="HPP seluruh invoice aktif"
                            />
                            <StatCard
                                label="Biaya Produksi Internal"
                                value={formatMoney(query.data.inhouse_cost_total)}
                                hint="Produksi dikerjakan sendiri"
                            />
                            <StatCard
                                label="Biaya Makloon / Vendor"
                                value={formatMoney(query.data.outsource_cost_total)}
                                hint="Produksi dialihkan ke vendor"
                            />
                            <StatCard
                                label="Biaya Bahan Terbuang"
                                value={formatMoney(query.data.wasted_cost_total)}
                                hint="Bahan terbuang pada periode ini"
                            />
                        </div>
                    </section>

                    <Card>
                        <CardHeader>
                            <h2 className="font-semibold">Catatan Invoice</h2>
                        </CardHeader>
                        <CardBody>
                            <Table>
                                <TableHead>
                                    <TableRow>
                                        <TableHeaderCell>Invoice</TableHeaderCell>
                                        <TableHeaderCell>Pelanggan</TableHeaderCell>
                                        {showBranchColumn ? (
                                            <TableHeaderCell>Cabang</TableHeaderCell>
                                        ) : null}
                                        <TableHeaderCell className="text-right">Total</TableHeaderCell>
                                        <TableHeaderCell className="text-right">HPP</TableHeaderCell>
                                        <TableHeaderCell className="text-right">Laba</TableHeaderCell>
                                    </TableRow>
                                </TableHead>
                                <TableBody>
                                    {query.data.invoices.data.length === 0 ? (
                                        <TableEmpty colSpan={showBranchColumn ? 6 : 5}>
                                            Belum ada invoice pada periode ini.
                                        </TableEmpty>
                                    ) : (
                                        query.data.invoices.data.map((invoice) => (
                                            <TableRow key={invoice.id}>
                                                <TableCell>{invoice.invoice_number}</TableCell>
                                                <TableCell>{invoice.customer?.name ?? '-'}</TableCell>
                                                {showBranchColumn ? (
                                                    <TableCell>{invoice.branch?.name ?? '-'}</TableCell>
                                                ) : null}
                                                <TableCell className="text-right tabular-nums whitespace-nowrap">
                                                    {formatMoney(invoice.grand_total)}
                                                </TableCell>
                                                <TableCell className="text-right tabular-nums whitespace-nowrap">
                                                    {formatMoney(invoice.total_cost ?? '0')}
                                                </TableCell>
                                                <TableCell className="text-right tabular-nums whitespace-nowrap">
                                                    {formatMoney(invoice.total_profit ?? '0')}
                                                </TableCell>
                                            </TableRow>
                                        ))
                                    )}
                                </TableBody>
                            </Table>
                            <Pagination
                                page={query.data.invoices.meta.current_page}
                                lastPage={query.data.invoices.meta.last_page}
                                total={query.data.invoices.meta.total}
                                perPage={query.data.invoices.meta.per_page}
                                onPageChange={setInvoicesPage}
                            />
                        </CardBody>
                    </Card>

                    <div className="grid gap-6 xl:grid-cols-2">
                        <Card className="min-w-0">
                            <CardHeader>
                                <h2 className="font-semibold">Biaya operasional</h2>
                            </CardHeader>
                            <CardBody>
                                <Table>
                                    <TableHead>
                                        <TableRow>
                                            <TableHeaderCell>Tanggal</TableHeaderCell>
                                            <TableHeaderCell>Deskripsi</TableHeaderCell>
                                            {showBranchColumn ? (
                                                <TableHeaderCell>Cabang</TableHeaderCell>
                                            ) : null}
                                            <TableHeaderCell className="text-right">Jumlah</TableHeaderCell>
                                        </TableRow>
                                    </TableHead>
                                    <TableBody>
                                        {query.data.expenses.data.length === 0 ? (
                                            <TableEmpty colSpan={showBranchColumn ? 4 : 3}>
                                                Belum ada pengeluaran pada periode ini.
                                            </TableEmpty>
                                        ) : (
                                            query.data.expenses.data.map((expense) => (
                                                <TableRow key={expense.id}>
                                                    <TableCell>{formatDate(expense.incurred_at)}</TableCell>
                                                    <TableCell>{expense.description ?? '-'}</TableCell>
                                                    {showBranchColumn ? (
                                                        <TableCell>
                                                            {expense.branch?.name ?? '-'}
                                                        </TableCell>
                                                    ) : null}
                                                    <TableCell className="text-right tabular-nums whitespace-nowrap">
                                                        {formatMoney(expense.amount)}
                                                    </TableCell>
                                                </TableRow>
                                            ))
                                        )}
                                    </TableBody>
                                </Table>
                                <Pagination
                                    page={query.data.expenses.meta.current_page}
                                    lastPage={query.data.expenses.meta.last_page}
                                    total={query.data.expenses.meta.total}
                                    perPage={query.data.expenses.meta.per_page}
                                    onPageChange={setExpensesPage}
                                />
                            </CardBody>
                        </Card>

                        <Card className="min-w-0">
                            <CardHeader>
                                <h2 className="font-semibold">Bahan Terbuang</h2>
                            </CardHeader>
                            <CardBody>
                                <Table>
                                    <TableHead>
                                        <TableRow>
                                            <TableHeaderCell>Tanggal</TableHeaderCell>
                                            <TableHeaderCell>Bahan</TableHeaderCell>
                                            {showBranchColumn ? (
                                                <TableHeaderCell>Cabang</TableHeaderCell>
                                            ) : null}
                                            <TableHeaderCell className="text-right">Biaya</TableHeaderCell>
                                        </TableRow>
                                    </TableHead>
                                    <TableBody>
                                        {query.data.wasted_materials.data.length === 0 ? (
                                            <TableEmpty colSpan={showBranchColumn ? 4 : 3}>
                                                Belum ada bahan terbuang pada periode ini.
                                            </TableEmpty>
                                        ) : (
                                            query.data.wasted_materials.data.map((waste) => (
                                                <TableRow key={waste.id}>
                                                    <TableCell>{formatDate(waste.logged_at)}</TableCell>
                                                    <TableCell>{waste.material?.name ?? '-'}</TableCell>
                                                    {showBranchColumn ? (
                                                        <TableCell>{waste.branch_name ?? '-'}</TableCell>
                                                    ) : null}
                                                    <TableCell className="text-right tabular-nums whitespace-nowrap">
                                                        {formatMoney(waste.wasted_cost)}
                                                    </TableCell>
                                                </TableRow>
                                            ))
                                        )}
                                    </TableBody>
                                </Table>
                                <Pagination
                                    page={query.data.wasted_materials.meta.current_page}
                                    lastPage={query.data.wasted_materials.meta.last_page}
                                    total={query.data.wasted_materials.meta.total}
                                    perPage={query.data.wasted_materials.meta.per_page}
                                    onPageChange={setWastedMaterialsPage}
                                />
                            </CardBody>
                        </Card>
                    </div>
                </>
            ) : null}

            {notice ? (
                <Toast message={notice.message} tone={notice.tone} onClose={clearNotice} />
            ) : null}
        </div>
    );
}
