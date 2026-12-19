import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';

import { api } from '../../api/queries';
import type { Material, StockLedger } from '../../api/types';
import { useAuth } from '../../auth/useAuth';
import { ResourceTable, type ResourceColumn } from '../../components/ResourceTable';
import { Button } from '../../components/ui/Button';
import { FilterBar } from '../../components/ui/FilterBar';
import { Input } from '../../components/ui/Input';
import { SearchInput } from '../../components/ui/SearchInput';
import { Select } from '../../components/ui/Select';
import { Toast } from '../../components/ui/Toast';
import { useBranches } from '../../hooks/useBranches';
import { useDebouncedValue } from '../../hooks/useDebouncedValue';
import { useTableExport, type TableExportFormat } from '../../hooks/useTableExport';
import { formatDate } from '../../lib/dates';
import { ledgerTypeLabel } from '../../lib/labels';
import { ledgerQuantity, quantityWithUnit } from '../../lib/units';

const ledgerTypes = [
    'initial',
    'purchase',
    'usage',
    'usage_reversal',
    'waste',
    'adjustment',
    'restock',
    'purchase_void',
    'purchase_return',
    'transfer_out',
    'transfer_in',
    'transfer_reversal',
    'opname',
] as const;

export interface StockLedgerFilterState {
    search: string;
    materialId: string;
    type: string;
    from: string;
    to: string;
    branch: string;
}

// oxlint-disable-next-line react/only-export-components
export function stockLedgerFilterParams(
    filters: StockLedgerFilterState,
    isOwner: boolean
): Record<string, string | undefined> {
    const search = filters.search.trim();

    return {
        ...(search ? { search } : {}),
        ...(filters.materialId ? { material_id: filters.materialId } : {}),
        ...(filters.type ? { type: filters.type } : {}),
        ...(filters.from ? { from: filters.from } : {}),
        ...(filters.to ? { to: filters.to } : {}),
        ...(isOwner ? { branch_id: filters.branch || 'all' } : {}),
    };
}

async function fetchMaterials(branchId: string | undefined): Promise<Material[]> {
    const first = await api.materials({ page: 1, per_page: 100, branch_id: branchId });
    const rows = [...first.data];

    for (let nextPage = 2; nextPage <= first.meta.last_page; nextPage++) {
        const response = await api.materials({
            page: nextPage,
            per_page: 100,
            branch_id: branchId,
        });

        rows.push(...response.data);
    }

    return rows;
}

export function StockLedgersPage() {
    const { user } = useAuth();
    const isOwner = user?.role === 'owner';
    const branchesQuery = useBranches(isOwner);
    const [searchInput, setSearchInput] = useState('');
    const debouncedSearch = useDebouncedValue(searchInput, 300);
    const [materialId, setMaterialId] = useState('');
    const [type, setType] = useState('');
    const [from, setFrom] = useState('');
    const [to, setTo] = useState('');
    const [branch, setBranch] = useState('all');
    const { exporting, notice, clearNotice, runExport } = useTableExport();

    const filters: StockLedgerFilterState = {
        search: debouncedSearch,
        materialId,
        type,
        from,
        to,
        branch,
    };
    const filterParams = stockLedgerFilterParams(filters, isOwner);
    const filtersSignature = JSON.stringify(filterParams);

    const materialsQuery = useQuery({
        queryKey: ['materials', 'stock-ledger-options', isOwner ? branch || 'all' : 'own'],
        queryFn: () => fetchMaterials(isOwner ? branch || 'all' : undefined),
    });
    const materials = materialsQuery.data ?? [];

    const handleExport = (format: TableExportFormat) => {
        void runExport(format, () =>
            api.exportStockLedgers({
                ...filterParams,
                format,
            })
        );
    };

    const columns: Array<ResourceColumn<StockLedger>> = [
        {
            header: 'Tanggal',
            sortKey: 'logged_at',
            className: 'hidden whitespace-nowrap sm:table-cell',
            cell: (ledger) => formatDate(ledger.logged_at),
        },
        ...(isOwner
            ? [
                  {
                      header: 'Cabang',
                      className: 'hidden whitespace-nowrap sm:table-cell',
                      cell: (ledger: StockLedger) => ledger.branch?.name ?? '-',
                  },
              ]
            : []),
        {
            header: 'Bahan',
            cell: (ledger) => (
                <div>
                    <span
                        className="block max-w-[7rem] truncate font-medium sm:max-w-none"
                        title={ledger.material?.name ?? undefined}
                    >
                        {ledger.material?.name ?? '-'}
                    </span>
                    <span className="text-on-surface-variant text-xs whitespace-nowrap sm:hidden">
                        {isOwner
                            ? [formatDate(ledger.logged_at), ledger.branch?.name]
                                  .filter(Boolean)
                                  .join(' · ')
                            : formatDate(ledger.logged_at)}
                    </span>
                </div>
            ),
        },
        {
            header: 'Tipe',
            sortKey: 'type',
            cell: (ledger) => ledgerTypeLabel(ledger.type),
        },
        {
            header: 'Alasan',
            sortKey: 'reason',
            className: 'hidden md:table-cell',
            cell: (ledger) => (
                <span
                    className="block max-w-[9rem] truncate"
                    title={ledger.reason ?? undefined}
                >
                    {ledger.reason ?? '-'}
                </span>
            ),
        },
        {
            header: 'Pengguna',
            className: 'hidden whitespace-nowrap sm:table-cell',
            cell: (ledger) => ledger.user?.name ?? '-',
        },
        {
            header: 'Masuk',
            className: 'hidden text-right tabular-nums whitespace-nowrap lg:table-cell',
            cell: (ledger) => ledgerQuantity(ledger.added_stock, ledger.material?.unit),
        },
        {
            header: 'Keluar',
            className: 'hidden text-right tabular-nums whitespace-nowrap lg:table-cell',
            cell: (ledger) => ledgerQuantity(ledger.used_stock, ledger.material?.unit),
        },
        {
            header: 'Terbuang',
            className: 'hidden text-right tabular-nums whitespace-nowrap lg:table-cell',
            cell: (ledger) => ledgerQuantity(ledger.wasted_stock, ledger.material?.unit),
        },
        {
            header: 'Tersisa',
            className: 'text-right tabular-nums sm:whitespace-nowrap',
            cell: (ledger) => quantityWithUnit(ledger.remaining_stock, ledger.material?.unit),
        },
    ];

    return (
        <>
            <ResourceTable
                eyebrow="Inventaris"
                title="Buku Stok"
                description="Cari, saring, dan ekspor riwayat pergerakan stok."
                queryKey={[isOwner ? 'owner' : 'manager', 'ledgers', filtersSignature]}
                queryFn={({ page, sort, direction }) =>
                    api.stockLedgers({
                        ...filterParams,
                        page,
                        sort,
                        direction,
                    })
                }
                columns={columns}
                cardActions={
                    <FilterBar
                        actions={
                            <>
                                <Button
                                    variant="secondary"
                                    size="sm"
                                    loading={exporting === 'xlsx'}
                                    disabled={exporting !== null && exporting !== 'xlsx'}
                                    onClick={() => handleExport('xlsx')}
                                >
                                    Excel
                                </Button>
                                <Button
                                    variant="secondary"
                                    size="sm"
                                    loading={exporting === 'csv'}
                                    disabled={exporting !== null && exporting !== 'csv'}
                                    onClick={() => handleExport('csv')}
                                >
                                    CSV
                                </Button>
                            </>
                        }
                    >
                        <div className="w-full min-w-0 lg:max-w-xs">
                            <SearchInput
                                label="Cari"
                                type="search"
                                placeholder="Cari bahan, alasan, catatan"
                                value={searchInput}
                                onChange={(event) => setSearchInput(event.target.value)}
                            />
                        </div>
                        <div className="w-full sm:w-48">
                            <Select
                                label="Bahan"
                                value={materialId}
                                onChange={(event) => setMaterialId(event.target.value)}
                            >
                                <option value="">Semua bahan</option>
                                {materials.map((material) => (
                                    <option key={material.id} value={material.id}>
                                        {material.name}
                                    </option>
                                ))}
                            </Select>
                        </div>
                        <div className="w-full sm:w-52">
                            <Select
                                label="Tipe"
                                value={type}
                                onChange={(event) => setType(event.target.value)}
                            >
                                <option value="">Semua tipe</option>
                                {ledgerTypes.map((value) => (
                                    <option key={value} value={value}>
                                        {ledgerTypeLabel(value)}
                                    </option>
                                ))}
                            </Select>
                        </div>
                        <div className="grid w-full grid-cols-1 gap-2 sm:w-auto sm:grid-cols-2">
                            <div className="min-w-0 sm:w-40">
                                <Input
                                    label="Dari"
                                    type="date"
                                    lang="id"
                                    value={from}
                                    onChange={(event) => setFrom(event.target.value)}
                                />
                            </div>
                            <div className="min-w-0 sm:w-40">
                                <Input
                                    label="Sampai"
                                    type="date"
                                    lang="id"
                                    value={to}
                                    onChange={(event) => setTo(event.target.value)}
                                />
                            </div>
                        </div>
                        {isOwner ? (
                            <div className="w-full sm:w-52">
                                <Select
                                    label="Cabang"
                                    value={branch}
                                    onChange={(event) => setBranch(event.target.value)}
                                >
                                    <option value="all">Semua cabang</option>
                                    {(branchesQuery.data?.data ?? []).map((item) => (
                                        <option key={item.id} value={item.id}>
                                            {item.name}
                                        </option>
                                    ))}
                                </Select>
                            </div>
                        ) : null}
                    </FilterBar>
                }
                emptyMessage="Belum ada pergerakan stok yang cocok."
            />
            {notice ? (
                <Toast message={notice.message} tone={notice.tone} onClose={clearNotice} />
            ) : null}
        </>
    );
}
