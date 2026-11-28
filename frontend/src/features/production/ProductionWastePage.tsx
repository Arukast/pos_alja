import { useQuery } from '@tanstack/react-query';

import { api } from '../../api/queries';
import type { Waste, WasteByUnit } from '../../api/types';
import { ResourceTable, type ResourceColumn } from '../../components/ResourceTable';
import { Button } from '../../components/ui/Button';
import { EmptyState } from '../../components/ui/EmptyState';
import { Spinner } from '../../components/ui/Spinner';
import { StatCard } from '../../components/ui/StatCard';
import { apiFetch } from '../../lib/api';
import { formatDate } from '../../lib/dates';
import { quantityWithUnit, wasteByUnitLabel } from '../../lib/units';

export function ProductionWastePage() {
    // Shares ResourceTable's default sort/page cache entry to show the list count in the card header.
    const list = useQuery({
        queryKey: ['waste', 'list', '', '', 1],
        queryFn: () => api.waste({ page: 1 }),
    });
    const summary = useQuery({
        queryKey: ['production', 'summary'],
        queryFn: () => apiFetch<{ waste_today_by_unit: WasteByUnit[] }>('/production/summary'),
    });

    const columns: Array<ResourceColumn<Waste>> = [
        {
            header: 'Tanggal',
            sortKey: 'logged_at',
            className: 'whitespace-nowrap',
            cell: (waste) => formatDate(waste.logged_at),
        },
        {
            header: 'Bahan',
            cell: (waste) => (
                <>
                    <span
                        className="block max-w-[9rem] truncate font-medium sm:max-w-none"
                        title={waste.material?.name ?? undefined}
                    >
                        {waste.material?.name ?? '-'}
                    </span>
                    {waste.notes ? (
                        <p
                            className="text-light-muted max-w-[9rem] truncate text-xs sm:max-w-[16rem] dark:text-gray-400"
                            title={waste.notes}
                        >
                            {waste.notes}
                        </p>
                    ) : null}
                </>
            ),
        },
        {
            header: 'Desainer',
            className: 'hidden sm:table-cell',
            cell: (waste) => waste.designer?.name ?? '-',
        },
        {
            header: 'Jml',
            sortKey: 'quantity',
            className: 'text-right tabular-nums whitespace-normal sm:whitespace-nowrap',
            cell: (waste) => quantityWithUnit(waste.quantity, waste.material?.unit),
        },
        {
            header: 'Dimensi',
            sortKey: 'dimensions',
            className: 'hidden sm:table-cell',
            cell: (waste) => waste.dimensions ?? '-',
        },
    ];

    return (
        <div className="space-y-6">
            <ResourceTable
                eyebrow="Produksi"
                title="Riwayat Bahan Terbuang"
                heading="Riwayat bahan terbuang"
                description="Catatan bahan terbuang dari antrean produksi."
                queryKey={['waste', 'list']}
                queryFn={({ page, sort, direction }) => api.waste({ page, sort, direction })}
                columns={columns}
                cardActions={list.data ? (
                    <span className="bg-light-surface-2 text-light-muted-strong rounded-full px-2.5 py-1 text-[11px] font-semibold tabular-nums dark:bg-surface-600 dark:text-gray-300">
                        {list.data.meta.total} catatan
                    </span>
                ) : null}
                emptyMessage="Belum ada bahan terbuang tercatat."
            />

            <div className="grid gap-4 sm:max-w-xs">
                {summary.isLoading ? (
                    <div className="flex justify-center py-10">
                        <Spinner className="text-brand-primary h-6 w-6" />
                    </div>
                ) : summary.isError ? (
                    <EmptyState
                        title="Ringkasan bahan terbuang gagal dimuat"
                        description="Periksa koneksi lalu coba lagi."
                        action={
                            <Button variant="secondary" onClick={() => summary.refetch()}>
                                Coba lagi
                            </Button>
                        }
                    />
                ) : (
                    <StatCard
                        label="Bahan Terbuang Hari Ini"
                        value={summary.data ? wasteByUnitLabel(summary.data.waste_today_by_unit) : '—'}
                    />
                )}
            </div>
        </div>
    );
}
