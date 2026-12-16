import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';

import { api } from '../../api/queries';
import { PageBanner } from '../../components/PageBanner';
import { Button } from '../../components/ui/Button';
import { Card, CardBody, CardHeader } from '../../components/ui/Card';
import { EmptyState } from '../../components/ui/EmptyState';
import { Input } from '../../components/ui/Input';
import { Pagination } from '../../components/ui/Pagination';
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
import { cn } from '../../lib/cn';
import { formatDateTime } from '../../lib/dates';
import { errorMessage } from '../../lib/errors';
import { formatMoney } from '../../lib/money';
import {
    CashierShiftPanel,
    formatSignedMoney,
    ShiftStatusBadge,
    varianceTextClass,
} from './CashierShiftPanel';

export type ShiftStatusFilter = '' | 'open' | 'closed';

export interface CashierShiftFilterValues {
    status: ShiftStatusFilter;
    from: string;
    to: string;
}

export function buildCashierShiftListParams(
    filters: CashierShiftFilterValues,
    page: number
): Record<string, string | number> {
    const params: Record<string, string | number> = { page };
    const from = filters.from.trim();
    const to = filters.to.trim();

    if (filters.status !== '') {
        params.status = filters.status;
    }

    if (from !== '') {
        params.from = from;
    }

    if (to !== '') {
        params.to = to;
    }

    return params;
}

export function CashierShiftPage() {
    const [status, setStatus] = useState<ShiftStatusFilter>('');
    const [from, setFrom] = useState('');
    const [to, setTo] = useState('');
    const [page, setPage] = useState(1);

    const query = useQuery({
        queryKey: ['cashier-shifts', 'list', status, from, to, page],
        queryFn: () =>
            api.cashierShifts(
                buildCashierShiftListParams({ status, from, to }, page)
            ),
    });

    const shifts = query.data?.data ?? [];

    return (
        <div className="min-w-0 space-y-6">
            <PageBanner
                eyebrow="Kasir"
                title="Shift Kasir"
                description="Status shift aktif dan riwayat buka/tutup kasir cabang."
            />

            <CashierShiftPanel />

            <Card>
                <CardHeader className="flex-col items-stretch gap-3 sm:flex-row sm:items-start">
                    <h2 className="font-semibold">Riwayat Shift Kasir</h2>
                    <div className="grid w-full min-w-0 gap-3 sm:grid-cols-3 lg:ml-auto lg:w-auto">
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
                    {query.isLoading ? (
                        <div role="status" className="flex justify-center py-12">
                            <Spinner className="text-brand-primary h-6 w-6" />
                        </div>
                    ) : null}

                    {query.isError ? (
                        <EmptyState
                            title="Riwayat shift gagal dimuat"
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
                            <Table ariaLabel="Riwayat Shift Kasir">
                                <TableHead>
                                    <TableRow>
                                        <TableHeaderCell>Buka</TableHeaderCell>
                                        <TableHeaderCell className="hidden lg:table-cell">
                                            Tutup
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
                                    </TableRow>
                                </TableHead>
                                <TableBody>
                                    {shifts.length === 0 ? (
                                        <TableEmpty colSpan={7}>
                                            Belum ada riwayat shift kasir.
                                        </TableEmpty>
                                    ) : (
                                        shifts.map((shift) => (
                                            <TableRow key={shift.id}>
                                                <TableCell className="whitespace-nowrap">
                                                    <span className="font-medium">
                                                        {formatDateTime(shift.opened_at)}
                                                    </span>
                                                    <div className="text-light-muted mt-1 space-y-1 text-xs lg:hidden dark:text-gray-400">
                                                        <p>
                                                            Tutup:{' '}
                                                            {shift.closed_at
                                                                ? formatDateTime(shift.closed_at)
                                                                : '-'}
                                                        </p>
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
                                                    </div>
                                                </TableCell>
                                                <TableCell className="hidden whitespace-nowrap lg:table-cell">
                                                    {shift.closed_at
                                                        ? formatDateTime(shift.closed_at)
                                                        : '-'}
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
        </div>
    );
}
