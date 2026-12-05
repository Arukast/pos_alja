import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';

import { api } from '../../api/queries';
import type { Expense } from '../../api/types';
import { useAuth } from '../../auth/useAuth';
import { PageBanner } from '../../components/PageBanner';
import { ReportFilterBar, type ReportDraft } from '../../components/ReportFilterBar';
import { Badge } from '../../components/ui/Badge';
import { Button } from '../../components/ui/Button';
import { Card, CardBody, CardHeader } from '../../components/ui/Card';
import { EmptyState } from '../../components/ui/EmptyState';
import { Spinner } from '../../components/ui/Spinner';
import { StatCard } from '../../components/ui/StatCard';
import { Table, TableBody, TableCell, TableEmpty, TableHead, TableHeaderCell, TableRow } from '../../components/ui/Table';
import { Toast } from '../../components/ui/Toast';
import { useBranches } from '../../hooks/useBranches';
import { useReportExport } from '../../hooks/useReportExport';
import { formatDate, todayIso } from '../../lib/dates';
import { expenseCategoryLabel, paymentMethodLabel } from '../../lib/labels';
import { formatMoney } from '../../lib/money';
import {
    EXPENSE_CATEGORIES,
    EXPENSE_PAYMENT_METHODS,
    ExpenseForm,
} from '../expenses/ExpenseForm';
import { VoidExpenseDialog } from '../expenses/VoidExpenseDialog';

export function ExpensesPage() {
    const today = todayIso();
    const { user } = useAuth();
    const isOwner = user?.role === 'owner';
    const branchesQuery = useBranches(isOwner);
    const { exporting, notice, clearNotice, exportReport } = useReportExport('expenses');
    const [draft, setDraft] = useState<ReportDraft>({
        period: 'daily',
        start: today,
        end: today,
        branch: isOwner ? 'all' : '',
    });
    const [applied, setApplied] = useState(draft);
    const [voiding, setVoiding] = useState<Expense | null>(null);
    const [voidNotice, setVoidNotice] = useState<string | null>(null);

    const reportParams = {
        period: applied.period,
        ...(isOwner ? { branch_id: applied.branch } : {}),
        start_date: applied.start,
        end_date: applied.end,
    };

    const query = useQuery({
        queryKey: ['report', 'expenses', isOwner ? 'owner' : 'manager', applied],
        queryFn: () => api.report.expenses(reportParams),
    });

    const categories = Object.entries(query.data?.by_category ?? {});

    return (
        <div className="space-y-6">
            <PageBanner
                eyebrow={isOwner ? 'Manajemen' : 'Analitik Cabang'}
                title="Rincian Pengeluaran"
                description="Biaya operasional cabang berdasarkan kategori dan periode."
            />
            <ReportFilterBar
                draft={draft}
                branches={branchesQuery.data?.data ?? []}
                loading={query.isFetching}
                showBranch={isOwner}
                exporting={exporting}
                onChange={setDraft}
                onApply={(next) => setApplied(next ?? draft)}
                onExport={(format) => void exportReport(format, reportParams)}
            />

            <Card>
                <CardHeader>
                    <h2 className="font-semibold">Catat Pengeluaran</h2>
                </CardHeader>
                <CardBody>
                    <ExpenseForm
                        categories={EXPENSE_CATEGORIES}
                        paymentMethods={EXPENSE_PAYMENT_METHODS}
                        branches={isOwner ? (branchesQuery.data?.data ?? []) : undefined}
                    />
                </CardBody>
            </Card>

            {query.isLoading ? (
                <Card>
                    <div role="status" className="flex items-center justify-center px-5 py-16">
                        <Spinner className="text-brand-primary h-6 w-6" />
                    </div>
                </Card>
            ) : null}

            {query.isError ? (
                <EmptyState
                    title="Pengeluaran gagal dimuat"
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
                    <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                        <StatCard
                            label="Total Pengeluaran"
                            value={formatMoney(query.data.expenses_total)}
                        />
                        {categories.slice(0, 3).map(([category, total]) => (
                            <StatCard key={category} label={expenseCategoryLabel(category)} value={formatMoney(total)} />
                        ))}
                    </div>

                    <Card>
                        <CardHeader>
                            <h2 className="font-semibold">Catatan Biaya Operasional</h2>
                        </CardHeader>
                        <CardBody>
                            <Table>
                                <TableHead>
                                    <TableRow>
                                        <TableHeaderCell>Tanggal</TableHeaderCell>
                                        <TableHeaderCell>Kasir</TableHeaderCell>
                                        <TableHeaderCell>Kategori</TableHeaderCell>
                                        <TableHeaderCell>Metode</TableHeaderCell>
                                        <TableHeaderCell>Deskripsi</TableHeaderCell>
                                        <TableHeaderCell className="text-right">Jumlah</TableHeaderCell>
                                        <TableHeaderCell>Aksi</TableHeaderCell>
                                    </TableRow>
                                </TableHead>
                                <TableBody>
                                    {query.data.expenses.length === 0 ? (
                                        <TableEmpty colSpan={7}>Belum ada pengeluaran pada periode ini.</TableEmpty>
                                    ) : (
                                        query.data.expenses.map((expense) => (
                                            <TableRow key={expense.id}>
                                                <TableCell>
                                                    <div className="flex flex-wrap items-center gap-2">
                                                        <span>{formatDate(expense.incurred_at)}</span>
                                                        {expense.voided_at !== null ? (
                                                            <Badge tone="danger">Dibatalkan</Badge>
                                                        ) : null}
                                                    </div>
                                                </TableCell>
                                                <TableCell>{expense.cashier_name ?? '-'}</TableCell>
                                                <TableCell>{expenseCategoryLabel(expense.category)}</TableCell>
                                                <TableCell>{paymentMethodLabel(expense.payment_method)}</TableCell>
                                                <TableCell>
                                                    <div>{expense.description ?? '-'}</div>
                                                    {expense.void_reason ? (
                                                        <div className="text-light-muted text-xs dark:text-gray-400">
                                                            Alasan: {expense.void_reason}
                                                        </div>
                                                    ) : null}
                                                    {expense.voided_by ? (
                                                        <div className="text-light-muted text-xs dark:text-gray-400">
                                                            Dibatalkan oleh {expense.voided_by.name}
                                                        </div>
                                                    ) : null}
                                                </TableCell>
                                                <TableCell className="text-right tabular-nums whitespace-nowrap">
                                                    {formatMoney(expense.amount)}
                                                </TableCell>
                                                <TableCell>
                                                    {expense.voided_at === null ? (
                                                        <Button
                                                            variant="secondary"
                                                            size="sm"
                                                            onClick={() => setVoiding(expense)}
                                                        >
                                                            Batalkan
                                                        </Button>
                                                    ) : null}
                                                </TableCell>
                                            </TableRow>
                                        ))
                                    )}
                                </TableBody>
                            </Table>
                        </CardBody>
                    </Card>
                </>
            ) : null}

            {voiding ? (
                <VoidExpenseDialog
                    expense={voiding}
                    onClose={() => setVoiding(null)}
                    onVoided={() => {
                        clearNotice();
                        setVoidNotice('Pengeluaran dibatalkan.');
                    }}
                />
            ) : null}

            {voidNotice ? (
                <Toast message={voidNotice} onClose={() => setVoidNotice(null)} />
            ) : null}

            {notice ? (
                <Toast message={notice.message} tone={notice.tone} onClose={clearNotice} />
            ) : null}
        </div>
    );
}
