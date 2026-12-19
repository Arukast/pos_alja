import { useQuery } from '@tanstack/react-query';
import { Lock } from 'lucide-react';
import { useState } from 'react';

import { api } from '../../api/queries';
import type { CashierShift } from '../../api/types';
import { useAuth } from '../../auth/useAuth';
import { PageBanner } from '../../components/PageBanner';
import { Button } from '../../components/ui/Button';
import { Card, CardBody, CardHeader } from '../../components/ui/Card';
import { EmptyState } from '../../components/ui/EmptyState';
import { Input } from '../../components/ui/Input';
import { Pagination } from '../../components/ui/Pagination';
import { RowActions } from '../../components/ui/RowActions';
import { Select } from '../../components/ui/Select';
import { Spinner } from '../../components/ui/Spinner';
import {
    Table,
    TableBody,
    TableCell,
    TableEmpty,
    TableHead,
    TableHeaderCell,
    TableRow,
} from '../../components/ui/Table';
import { useBranches } from '../../hooks/useBranches';
import { cn } from '../../lib/cn';
import { formatDateTime } from '../../lib/dates';
import { errorMessage } from '../../lib/errors';
import { formatMoney } from '../../lib/money';
import {
    CloseShiftModal,
    formatSignedMoney,
    ShiftStatusBadge,
    varianceTextClass,
} from '../cashier/CashierShiftPanel';
import type { ShiftStatusFilter } from '../cashier/CashierShiftPage';

export interface ShiftHistoryFilterValues {
    branchId: string;
    status: ShiftStatusFilter;
    from: string;
    to: string;
}

export function buildShiftHistoryParams(
    filters: ShiftHistoryFilterValues,
    page: number,
    isOwner: boolean
): Record<string, string | number> {
    const params: Record<string, string | number> = { page };
    const branchId = filters.branchId.trim();
    const from = filters.from.trim();
    const to = filters.to.trim();

    if (isOwner && branchId !== '' && branchId !== 'all') {
        params.branch_id = branchId;
    }

    const effectiveStatus: ShiftStatusFilter =
        isOwner && branchId === 'all' ? 'open' : filters.status;

    if (effectiveStatus !== '') {
        params.status = effectiveStatus;
    }

    if (from !== '') {
        params.from = from;
    }

    if (to !== '') {
        params.to = to;
    }

    return params;
}

export function ShiftHistoryPage() {
    const { user } = useAuth();
    const isOwner = user?.role === 'owner';
    const branchesQuery = useBranches(isOwner);
    const branches = (branchesQuery.data?.data ?? []).filter(
        (branch) => branch.is_active !== false
    );
    const [branchId, setBranchId] = useState('all');
    const [status, setStatus] = useState<ShiftStatusFilter>('');
    const [from, setFrom] = useState('');
    const [to, setTo] = useState('');
    const [page, setPage] = useState(1);
    const [closeTarget, setCloseTarget] = useState<CashierShift | null>(null);

    const activeBranchId = isOwner ? branchId : '';
    const showAllBranches = isOwner && activeBranchId === 'all';
    const effectiveStatus: ShiftStatusFilter = showAllBranches ? 'open' : status;

    const query = useQuery({
        queryKey: [
            'cashier-shifts',
            'history',
            isOwner ? 'owner' : 'manager',
            activeBranchId,
            effectiveStatus,
            from,
            to,
            page,
        ],
        queryFn: () =>
            api.cashierShifts(
                buildShiftHistoryParams(
                    { branchId: activeBranchId, status, from, to },
                    page,
                    isOwner
                )
            ),
    });

    const shifts = query.data?.data ?? [];
    const columnCount = 8 + (isOwner ? 1 : 0) + 1;

    return (
        <div className="min-w-0 space-y-6">
            <PageBanner
                eyebrow={isOwner ? 'Pemilik' : 'Manajer'}
                title="Rekap Shift Kasir"
                description="Riwayat buka/tutup kasir dan penutupan paksa shift yang masih terbuka."
            />

            <Card>
                <CardHeader className="flex-col items-stretch gap-3 sm:flex-row sm:items-start">
                    <h2 className="font-semibold">Riwayat Shift</h2>
                    <div
                        className={cn(
                            'grid w-full min-w-0 gap-3 sm:grid-cols-2 lg:ml-auto lg:w-auto',
                            isOwner ? 'lg:grid-cols-4' : 'lg:grid-cols-3'
                        )}
                    >
                        {isOwner ? (
                            <Select
                                label="Cabang"
                                value={branchId}
                                onChange={(event) => {
                                    setBranchId(event.target.value);
                                    setStatus('');
                                    setPage(1);
                                }}
                            >
                                <option value="all">Semua Cabang</option>
                                {branches.map((branch) => (
                                    <option key={branch.id} value={branch.id}>
                                        {branch.name}
                                    </option>
                                ))}
                            </Select>
                        ) : null}

                        {!showAllBranches ? (
                            <Select
                                label="Status"
                                value={status}
                                onChange={(event) => {
                                    const value = event.target.value;

                                    setStatus(
                                        value === 'open' || value === 'closed' ? value : ''
                                    );
                                    setPage(1);
                                }}
                            >
                                <option value="">Semua Status</option>
                                <option value="open">Buka</option>
                                <option value="closed">Ditutup</option>
                            </Select>
                        ) : null}

                        <Input
                            label="Tanggal mulai"
                            type="date"
                            value={from}
                            onChange={(event) => {
                                setFrom(event.target.value);
                                setPage(1);
                            }}
                        />
                        <Input
                            label="Tanggal akhir"
                            type="date"
                            value={to}
                            onChange={(event) => {
                                setTo(event.target.value);
                                setPage(1);
                            }}
                        />
                    </div>
                </CardHeader>
                <CardBody>
                    {showAllBranches ? (
                        <p className="border-outline-variant bg-surface-container text-on-surface-variant mb-4 rounded-xl border px-3 py-2 text-xs">
                            Menampilkan seluruh shift aktif (Buka) di semua cabang. Pilih cabang
                            untuk melihat riwayat lengkap.
                        </p>
                    ) : null}

                    {query.isLoading ? (
                        <div role="status" className="flex justify-center py-12">
                            <Spinner className="text-primary h-6 w-6" />
                        </div>
                    ) : null}

                    {query.isError ? (
                        <EmptyState
                            title="Rekap shift gagal dimuat"
                            description={errorMessage(query.error)}
                            action={
                                <Button variant="secondary" onClick={() => void query.refetch()}>
                                    Coba lagi
                                </Button>
                            }
                        />
                    ) : null}

                    {query.data ? (
                        <>
                            <Table ariaLabel="Rekap Shift Kasir">
                                <TableHead>
                                    <TableRow>
                                        <TableHeaderCell>Buka</TableHeaderCell>
                                        <TableHeaderCell className="hidden lg:table-cell">
                                            Tutup
                                        </TableHeaderCell>
                                        <TableHeaderCell className="hidden lg:table-cell">
                                            Kasir
                                        </TableHeaderCell>
                                        <TableHeaderCell className="hidden text-right lg:table-cell">
                                            Saldo Awal
                                        </TableHeaderCell>
                                        <TableHeaderCell className="hidden text-right lg:table-cell">
                                            Kas Diharapkan
                                        </TableHeaderCell>
                                        <TableHeaderCell className="hidden text-right lg:table-cell">
                                            Kas Fisik
                                        </TableHeaderCell>
                                        <TableHeaderCell className="hidden text-right lg:table-cell">
                                            Selisih
                                        </TableHeaderCell>
                                        <TableHeaderCell className="hidden lg:table-cell">
                                            Status
                                        </TableHeaderCell>
                                        {isOwner ? (
                                            <TableHeaderCell className="hidden lg:table-cell">
                                                Cabang
                                            </TableHeaderCell>
                                        ) : null}
                                        <TableHeaderCell className="hidden lg:table-cell w-px whitespace-nowrap text-right">
                                            Aksi
                                        </TableHeaderCell>
                                    </TableRow>
                                </TableHead>
                                <TableBody>
                                    {shifts.length === 0 ? (
                                        <TableEmpty colSpan={columnCount}>
                                            Belum ada data shift kasir.
                                        </TableEmpty>
                                    ) : (
                                        shifts.map((shift) => (
                                            <TableRow key={shift.id}>
                                                <TableCell className="whitespace-nowrap">
                                                    <span className="font-medium">
                                                        {formatDateTime(shift.opened_at)}
                                                    </span>
                                                    <div className="text-on-surface-variant mt-1 space-y-1 text-xs lg:hidden">
                                                        <p>
                                                            Tutup:{' '}
                                                            {shift.closed_at
                                                                ? formatDateTime(shift.closed_at)
                                                                : '-'}
                                                        </p>
                                                        <p>
                                                            Kasir:{' '}
                                                            {shift.cashier?.name ?? '-'}
                                                        </p>
                                                        {isOwner ? (
                                                            <p>
                                                                Cabang:{' '}
                                                                {shift.branch?.name ?? '-'}
                                                            </p>
                                                        ) : null}
                                                        <p className="tabular-nums">
                                                            Saldo Awal:{' '}
                                                            {formatMoney(shift.opening_cash)}
                                                        </p>
                                                        <p className="tabular-nums">
                                                            Kas Diharapkan:{' '}
                                                            {formatMoney(shift.expected_cash)}
                                                        </p>
                                                        <p className="tabular-nums">
                                                            Kas Fisik:{' '}
                                                            {shift.counted_cash !== null
                                                                ? formatMoney(shift.counted_cash)
                                                                : '-'}
                                                        </p>
                                                        <p
                                                            className={cn(
                                                                'tabular-nums',
                                                                varianceTextClass(shift.variance)
                                                            )}
                                                        >
                                                            Selisih:{' '}
                                                            {shift.variance !== null
                                                                ? formatSignedMoney(shift.variance)
                                                                : '-'}
                                                        </p>
                                                        <p>
                                                            <ShiftStatusBadge
                                                                status={shift.status}
                                                            />
                                                        </p>
                                                        {shift.status === 'open' ? (
                                                            <div className="pt-1">
                                                                <RowActions
                                                                    actions={[
                                                                        {
                                                                            key: 'tutup-paksa',
                                                                            label: 'Tutup Paksa',
                                                                            icon: Lock,
                                                                            destructive: true,
                                                                            onSelect: () =>
                                                                                setCloseTarget(shift),
                                                                        },
                                                                    ]}
                                                                    rowLabel={
                                                                        shift.cashier?.name ??
                                                                        shift.branch?.name ??
                                                                        undefined
                                                                    }
                                                                />
                                                            </div>
                                                        ) : null}
                                                    </div>
                                                </TableCell>
                                                <TableCell className="hidden whitespace-nowrap lg:table-cell">
                                                    {shift.closed_at
                                                        ? formatDateTime(shift.closed_at)
                                                        : '-'}
                                                </TableCell>
                                                <TableCell className="hidden lg:table-cell">
                                                    {shift.cashier?.name ?? '-'}
                                                </TableCell>
                                                <TableCell className="hidden text-right tabular-nums whitespace-nowrap lg:table-cell">
                                                    {formatMoney(shift.opening_cash)}
                                                </TableCell>
                                                <TableCell className="hidden text-right tabular-nums whitespace-nowrap lg:table-cell">
                                                    {formatMoney(shift.expected_cash)}
                                                </TableCell>
                                                <TableCell className="hidden text-right tabular-nums whitespace-nowrap lg:table-cell">
                                                    {shift.counted_cash !== null
                                                        ? formatMoney(shift.counted_cash)
                                                        : '-'}
                                                </TableCell>
                                                <TableCell
                                                    className={cn(
                                                        'hidden text-right tabular-nums whitespace-nowrap lg:table-cell',
                                                        varianceTextClass(shift.variance)
                                                    )}
                                                >
                                                    {shift.variance !== null
                                                        ? formatSignedMoney(shift.variance)
                                                        : '-'}
                                                </TableCell>
                                                <TableCell className="hidden lg:table-cell">
                                                    <ShiftStatusBadge status={shift.status} />
                                                </TableCell>
                                                {isOwner ? (
                                                    <TableCell className="hidden lg:table-cell">
                                                        {shift.branch?.name ?? '-'}
                                                    </TableCell>
                                                ) : null}
                                                <TableCell className="hidden lg:table-cell w-px whitespace-nowrap text-right">
                                                    {shift.status === 'open' ? (
                                                        <RowActions
                                                            actions={[
                                                                {
                                                                    key: 'tutup-paksa',
                                                                    label: 'Tutup Paksa',
                                                                    icon: Lock,
                                                                    destructive: true,
                                                                    onSelect: () =>
                                                                        setCloseTarget(shift),
                                                                },
                                                            ]}
                                                            rowLabel={
                                                                shift.cashier?.name ??
                                                                shift.branch?.name ??
                                                                undefined
                                                            }
                                                        />
                                                    ) : null}
                                                </TableCell>
                                            </TableRow>
                                        ))
                                    )}
                                </TableBody>
                            </Table>
                            {query.data.meta.total > 0 ? (
                                <Pagination
                                    page={query.data.meta.current_page}
                                    lastPage={query.data.meta.last_page}
                                    total={query.data.meta.total}
                                    perPage={query.data.meta.per_page}
                                    onPageChange={setPage}
                                />
                            ) : null}
                        </>
                    ) : null}
                </CardBody>
            </Card>

            {closeTarget ? (
                <CloseShiftModal
                    key={closeTarget.id}
                    shift={closeTarget}
                    title="Tutup Paksa"
                    description={`${closeTarget.cashier?.name ?? 'Kasir'}${
                        closeTarget.branch ? ` - ${closeTarget.branch.name}` : ''
                    }`}
                    confirmLabel="Tutup Paksa"
                    onClose={() => setCloseTarget(null)}
                />
            ) : null}
        </div>
    );
}
