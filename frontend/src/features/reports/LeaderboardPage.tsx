import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';

import { api } from '../../api/queries';
import { useAuth } from '../../auth/useAuth';
import { PageBanner } from '../../components/PageBanner';
import { ReportFilterBar, type ReportDraft } from '../../components/ReportFilterBar';
import { Button } from '../../components/ui/Button';
import { Card, CardBody } from '../../components/ui/Card';
import { EmptyState } from '../../components/ui/EmptyState';
import { Pagination } from '../../components/ui/Pagination';
import { Spinner } from '../../components/ui/Spinner';
import { Table, TableBody, TableCell, TableEmpty, TableHead, TableHeaderCell, TableRow } from '../../components/ui/Table';
import { useBranches } from '../../hooks/useBranches';
import { periodRange } from '../../lib/dates';
import { formatMoney } from '../../lib/money';

export function LeaderboardPage() {
    const { user } = useAuth();
    const isOwner = user?.role === 'owner';
    const role = isOwner ? 'owner' : 'manager';
    const branchesQuery = useBranches(isOwner);
    const monthRange = periodRange('monthly');
    const [draft, setDraft] = useState<ReportDraft>({
        period: 'monthly',
        start: monthRange.start,
        end: monthRange.end,
        branch: isOwner ? 'all' : '',
    });
    const [applied, setApplied] = useState(draft);
    const [leadersPage, setLeadersPage] = useState(1);

    const reportParams = {
        period: applied.period,
        ...(isOwner ? { branch_id: applied.branch } : {}),
        start_date: applied.start,
        end_date: applied.end,
    };

    const query = useQuery({
        queryKey: ['report', 'designer-leaderboard', role, applied, leadersPage],
        queryFn: () => api.report.leaderboard({ ...reportParams, page: leadersPage }),
    });

    const showBranchColumn = isOwner && applied.branch === 'all';
    const columnCount = showBranchColumn ? 7 : 6;

    return (
        <div className="space-y-6">
            <PageBanner
                eyebrow={isOwner ? 'Analitik Pemilik' : 'Ringkasan'}
                title="Papan Peringkat Desainer"
                description="Pendapatan, jumlah pesanan, dan akurasi bahan terbuang bulan ini."
            />
            <ReportFilterBar
                draft={draft}
                branches={branchesQuery.data?.data ?? []}
                loading={query.isFetching}
                showBranch={isOwner}
                onChange={setDraft}
                onApply={(next) => {
                    setApplied(next ?? draft);
                    setLeadersPage(1);
                }}
            />
            <Card>
                <CardBody>
                    <h2 className="font-semibold">Papan Peringkat</h2>
                    {query.isLoading ? (
                        <div role="status" className="flex items-center justify-center py-6">
                            <Spinner className="text-primary h-5 w-5" />
                        </div>
                    ) : query.isError || (query.isPaused && query.data === undefined) ? (
                        <EmptyState
                            title="Papan peringkat gagal dimuat"
                            description="Periksa koneksi lalu coba lagi."
                            action={
                                <Button variant="secondary" onClick={() => query.refetch()}>
                                    Coba lagi
                                </Button>
                            }
                        />
                    ) : query.data ? (
                        <>
                        <Table ariaLabel="Papan Peringkat Desainer">
                            <TableHead>
                                <TableRow>
                                    <TableHeaderCell>Desainer</TableHeaderCell>
                                    {showBranchColumn ? <TableHeaderCell>Cabang</TableHeaderCell> : null}
                                    <TableHeaderCell>Pesanan</TableHeaderCell>
                                    <TableHeaderCell className="text-right whitespace-nowrap">Pendapatan</TableHeaderCell>
                                    <TableHeaderCell className="text-right whitespace-nowrap">Rata-rata pesanan</TableHeaderCell>
                                    <TableHeaderCell className="text-right whitespace-nowrap">Bahan Terbuang</TableHeaderCell>
                                    <TableHeaderCell className="text-right whitespace-nowrap">Biaya Bahan Terbuang</TableHeaderCell>
                                </TableRow>
                            </TableHead>
                            <TableBody>
                                {query.data.leaders.data.length === 0 ? (
                                    <TableEmpty colSpan={columnCount}>
                                        Belum ada aktivitas desainer pada periode ini.
                                    </TableEmpty>
                                ) : (
                                    query.data.leaders.data.map((leader) => (
                                        <TableRow key={leader.id}>
                                            <TableCell>{leader.name}</TableCell>
                                            {showBranchColumn ? (
                                                <TableCell>{leader.branch_name ?? '-'}</TableCell>
                                            ) : null}
                                            <TableCell>{leader.order_count}</TableCell>
                                            <TableCell className="text-right tabular-nums whitespace-nowrap">
                                                {formatMoney(leader.revenue)}
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums whitespace-nowrap">
                                                {formatMoney(leader.average_order_value)}
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums whitespace-nowrap">
                                                {leader.waste_count}
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums whitespace-nowrap">
                                                {formatMoney(leader.waste_cost ?? '0.00')}
                                            </TableCell>
                                        </TableRow>
                                    ))
                                )}
                            </TableBody>
                        </Table>
                        <Pagination
                            page={query.data.leaders.meta.current_page}
                            lastPage={query.data.leaders.meta.last_page}
                            total={query.data.leaders.meta.total}
                            perPage={query.data.leaders.meta.per_page}
                            onPageChange={setLeadersPage}
                        />
                        </>
                    ) : null}
                </CardBody>
            </Card>
        </div>
    );
}
