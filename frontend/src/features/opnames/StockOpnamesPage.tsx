import { useState } from 'react';
import { Link } from 'react-router';

import { api } from '../../api/queries';
import type { StockOpname } from '../../api/types';
import { useAuth } from '../../auth/useAuth';
import { ResourceTable, type ResourceColumn } from '../../components/ResourceTable';
import { Badge, type BadgeTone } from '../../components/ui/Badge';
import { Button } from '../../components/ui/Button';
import { Select } from '../../components/ui/Select';
import { useBranches } from '../../hooks/useBranches';
import { formatDate } from '../../lib/dates';
import { opnameStatusLabel } from '../../lib/labels';
import { formatMoney } from '../../lib/money';
import { CreateStockOpnameModal } from './CreateStockOpnameModal';

export interface StockOpnameFilterState {
    status: string;
    branch: string;
}

const initialFilters: StockOpnameFilterState = {
    status: '',
    branch: 'all',
};

// oxlint-disable-next-line react/only-export-components
export function stockOpnameFilterParams(
    filters: StockOpnameFilterState,
    isOwner: boolean
): Record<string, string | undefined> {
    return {
        ...(filters.status ? { status: filters.status } : {}),
        ...(isOwner ? { branch_id: filters.branch || 'all' } : {}),
    };
}

function opnameStatusTone(status: StockOpname['status']): BadgeTone {
    if (status === 'finalized') {
        return 'success';
    }

    if (status === 'cancelled') {
        return 'danger';
    }

    return 'warning';
}

export function StockOpnamesPage() {
    const { user } = useAuth();
    const isOwner = user?.role === 'owner';
    const rolePath = isOwner ? '/owner' : '/manager';
    const [filters, setFilters] = useState<StockOpnameFilterState>(initialFilters);
    const [createOpen, setCreateOpen] = useState(false);
    const branchesQuery = useBranches(isOwner);

    const filterParams = stockOpnameFilterParams(filters, isOwner);
    const filtersSignature = JSON.stringify(filterParams);

    const updateFilter = (patch: Partial<StockOpnameFilterState>) => {
        setFilters((current) => ({ ...current, ...patch }));
    };

    const columns: Array<ResourceColumn<StockOpname>> = [
        {
            header: 'No. Opname',
            sortKey: 'opname_number',
            className: 'whitespace-nowrap',
            cell: (opname) => opname.opname_number,
        },
        ...(isOwner
            ? [
                  {
                      header: 'Cabang',
                      className: 'whitespace-nowrap',
                      cell: (opname: StockOpname) => opname.branch?.name ?? '-',
                  },
              ]
            : []),
        {
            header: 'Status',
            sortKey: 'status',
            cell: (opname) => (
                <Badge tone={opnameStatusTone(opname.status)}>
                    {opnameStatusLabel(opname.status)}
                </Badge>
            ),
        },
        {
            header: 'Tanggal',
            sortKey: 'finalized_at',
            className: 'whitespace-nowrap',
            cell: (opname) =>
                opname.finalized_at ? formatDate(opname.finalized_at) : '-',
        },
        {
            header: 'Jumlah Bahan',
            className: 'text-right tabular-nums whitespace-nowrap',
            cell: (opname) => `${opname.items_count} bahan`,
        },
        {
            header: 'Total Selisih',
            className: 'text-right tabular-nums whitespace-nowrap',
            cell: (opname) => formatMoney(opname.total_variance_value),
        },
    ];

    return (
        <>
            <ResourceTable
                eyebrow="Inventaris"
                title="Stok Opname"
                description="Hitung fisik bahan dan catat selisih stok per cabang."
                queryKey={['stock-opnames', filtersSignature]}
                queryFn={({ page, sort, direction }) =>
                    api.stockOpnames({ ...filterParams, page, sort, direction })
                }
                columns={columns}
                actions={(opname) => (
                    <Link
                        className="text-brand-fill-hover dark:text-brand-primary-light focus-visible:ring-brand-fill rounded-sm text-sm font-semibold hover:underline focus-visible:ring-2 focus-visible:outline-none"
                        to={`${rolePath}/stock-opnames/${opname.id}`}
                    >
                        Buka
                    </Link>
                )}
                cardActions={
                    <div className="flex w-full min-w-0 flex-col gap-3 lg:flex-row lg:flex-wrap lg:items-end">
                        <div className="w-full sm:w-48">
                            <Select
                                label="Status"
                                value={filters.status}
                                onChange={(event) =>
                                    updateFilter({ status: event.target.value })
                                }
                            >
                                <option value="">Semua</option>
                                <option value="draft">Draf</option>
                                <option value="finalized">Finalisasi</option>
                                <option value="cancelled">Dibatalkan</option>
                            </Select>
                        </div>
                        {isOwner ? (
                            <div className="w-full sm:w-48">
                                <Select
                                    label="Cabang"
                                    value={filters.branch}
                                    onChange={(event) =>
                                        updateFilter({ branch: event.target.value })
                                    }
                                >
                                    <option value="all">Semua cabang</option>
                                    {(branchesQuery.data?.data ?? []).map((branch) => (
                                        <option key={branch.id} value={branch.id}>
                                            {branch.name}
                                        </option>
                                    ))}
                                </Select>
                            </div>
                        ) : null}
                        <div className="flex flex-wrap items-center gap-2 lg:ml-auto">
                            <Button size="sm" onClick={() => setCreateOpen(true)}>
                                Mulai Stok Opname
                            </Button>
                        </div>
                    </div>
                }
                emptyMessage="Belum ada sesi stok opname yang cocok."
            />

            {createOpen ? (
                <CreateStockOpnameModal onClose={() => setCreateOpen(false)} />
            ) : null}
        </>
    );
}
