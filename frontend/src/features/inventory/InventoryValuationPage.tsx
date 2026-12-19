import { useQuery } from '@tanstack/react-query';
import { ArrowLeft } from 'lucide-react';
import { useState } from 'react';
import { Link } from 'react-router';

import { api, fetchAllCategories } from '../../api/queries';
import { useAuth } from '../../auth/useAuth';
import { PageBanner } from '../../components/PageBanner';
import { Badge } from '../../components/ui/Badge';
import { Button } from '../../components/ui/Button';
import { Card, CardBody, CardHeader } from '../../components/ui/Card';
import { Checkbox } from '../../components/ui/Checkbox';
import { FilterBar, FilterCheck } from '../../components/ui/FilterBar';
import { EmptyState } from '../../components/ui/EmptyState';
import { SearchInput } from '../../components/ui/SearchInput';
import { Pagination } from '../../components/ui/Pagination';
import { Select } from '../../components/ui/Select';
import { StatCard } from '../../components/ui/StatCard';
import {
    SortableHeader,
    Table,
    TableBody,
    TableCell,
    TableEmpty,
    TableHead,
    TableHeaderCell,
    TableRow,
} from '../../components/ui/Table';
import { Toast } from '../../components/ui/Toast';
import { useBranches } from '../../hooks/useBranches';
import { useDebouncedValue } from '../../hooks/useDebouncedValue';
import { useTableExport, type TableExportFormat } from '../../hooks/useTableExport';
import { formatMoney } from '../../lib/money';
import { nextSort, type TableSort } from '../../lib/sorting';
import { quantityWithUnit } from '../../lib/units';

export interface InventoryValuationFilterState {
    search: string;
    categoryId: string;
    branch: string;
    lowStock: boolean;
}

const initialFilters: InventoryValuationFilterState = {
    search: '',
    categoryId: '',
    branch: 'all',
    lowStock: false,
};

// oxlint-disable-next-line react/only-export-components
export function inventoryValuationFilterParams(
    filters: InventoryValuationFilterState,
    isOwner: boolean
): Record<string, string | number | undefined> {
    const search = filters.search.trim();

    return {
        ...(search !== '' ? { search } : {}),
        ...(filters.categoryId !== '' ? { category_id: filters.categoryId } : {}),
        ...(filters.lowStock ? { low_stock: 1 } : {}),
        ...(isOwner ? { branch_id: filters.branch || 'all' } : {}),
    };
}

export function InventoryValuationPage() {
    const { user } = useAuth();
    const isOwner = user?.role === 'owner';
    const role = isOwner ? 'owner' : 'manager';
    const branchesQuery = useBranches(isOwner);
    const categoriesQuery = useQuery({
        queryKey: ['categories'],
        queryFn: () => fetchAllCategories(),
    });

    const [searchInput, setSearchInput] = useState(initialFilters.search);
    const debouncedSearch = useDebouncedValue(searchInput, 300);
    const [categoryId, setCategoryId] = useState(initialFilters.categoryId);
    const [branch, setBranch] = useState(initialFilters.branch);
    const [lowStock, setLowStock] = useState(initialFilters.lowStock);
    const [page, setPage] = useState(1);
    const [sort, setSort] = useState<TableSort | null>(null);
    const { exporting, notice, clearNotice, runExport } = useTableExport();

    const filters: InventoryValuationFilterState = {
        search: debouncedSearch,
        categoryId,
        branch,
        lowStock,
    };
    const filterParams = inventoryValuationFilterParams(filters, isOwner);
    const filtersSignature = JSON.stringify(filterParams);

    const query = useQuery({
        queryKey: [
            'inventory-valuation',
            role,
            filtersSignature,
            sort?.sort ?? '',
            sort?.direction ?? '',
            page,
        ],
        queryFn: () =>
            api.inventoryValuation({
                ...filterParams,
                page,
                ...(sort ? { sort: sort.sort, direction: sort.direction } : {}),
            }),
    });

    const categories = categoriesQuery.data ?? [];
    const data = query.data;
    const summary = data?.summary;
    const items = data?.items;
    const columnCount = isOwner ? 8 : 7;

    const resetPaging = () => {
        setPage(1);
        setSort(null);
    };

    const handleSort = (key: string) => {
        setSort((current) => nextSort(current, key));
        setPage(1);
    };

    const handleExport = (format: TableExportFormat) => {
        void runExport(format, () =>
            api.exportInventoryValuation({
                ...filterParams,
                format,
            })
        );
    };

    return (
        <div className="space-y-6">
            <PageBanner
                eyebrow="Inventaris"
                title="Valuasi Stok"
                description="Nilai persediaan bahan berdasarkan biaya efektif per baris stok."
            />

            <div className="flex flex-wrap items-center justify-between gap-2">
                <Link
                    to={`/${role}/materials`}
                    className="text-primary focus-visible:ring-focus-ring focus-visible:ring-offset-surface inline-flex items-center gap-1.5 rounded-sm text-sm font-semibold hover:underline focus-visible:ring-2 focus-visible:outline-none"
                >
                    <ArrowLeft className="h-4 w-4" aria-hidden="true" />
                    Kembali ke Bahan &amp; Stok
                </Link>
            </div>

            {summary ? (
                <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                    <StatCard
                        label="Total Nilai Stok"
                        value={formatMoney(summary.total_value)}
                    />
                    <StatCard
                        label="Total Baris Stok"
                        value={String(summary.total_stock_rows)}
                    />
                    <StatCard
                        label="Stok Menipis"
                        value={String(summary.low_stock_count)}
                    />
                    <StatCard
                        label="Stok Negatif"
                        value={String(summary.negative_stock_count)}
                    />
                </div>
            ) : null}

            <Card>
                <CardHeader>
                    <h2 className="font-semibold">Daftar Valuasi Stok</h2>
                </CardHeader>
                <CardBody className="space-y-4">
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
                                placeholder="Cari bahan"
                                value={searchInput}
                                onChange={(event) => {
                                    setSearchInput(event.target.value);
                                    resetPaging();
                                }}
                            />
                        </div>
                        <div className="w-full sm:w-48">
                            <Select
                                label="Kategori"
                                value={categoryId}
                                onChange={(event) => {
                                    setCategoryId(event.target.value);
                                    resetPaging();
                                }}
                            >
                                <option value="">Semua kategori</option>
                                {categories.map((category) => (
                                    <option key={category.id} value={category.id}>
                                        {category.name}
                                    </option>
                                ))}
                            </Select>
                        </div>
                        {isOwner ? (
                            <div className="w-full sm:w-48">
                                <Select
                                    label="Cabang"
                                    value={branch}
                                    onChange={(event) => {
                                        setBranch(event.target.value);
                                        resetPaging();
                                    }}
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
                        <FilterCheck>
                            <Checkbox
                                label="Hanya stok menipis"
                                checked={lowStock}
                                onChange={(event) => {
                                    setLowStock(event.target.checked);
                                    resetPaging();
                                }}
                            />
                        </FilterCheck>
                    </FilterBar>

                    {query.isLoading ? (
                        <div
                            role="status"
                            aria-busy="true"
                            aria-label="Memuat data"
                            className="space-y-2 py-2"
                        >
                            <div className="bg-surface-container h-9 animate-pulse rounded-lg" />
                            {Array.from({ length: 5 }).map((_, index) => (
                                <div
                                    key={index}
                                    className="bg-surface-container h-10 animate-pulse rounded-lg"
                                />
                            ))}
                        </div>
                    ) : query.isError ? (
                        <EmptyState
                            title="Valuasi stok gagal dimuat"
                            description="Periksa koneksi lalu coba lagi."
                            action={
                                <Button variant="secondary" onClick={() => query.refetch()}>
                                    Coba lagi
                                </Button>
                            }
                        />
                    ) : items ? (
                        <>
                            <Table ariaLabel="Valuasi Stok">
                                <TableHead>
                                    <TableRow>
                                        <SortableHeader
                                            label="Bahan"
                                            sortKey="name"
                                            current={sort}
                                            onSort={handleSort}
                                        />
                                        <TableHeaderCell className="hidden sm:table-cell">
                                            Kategori
                                        </TableHeaderCell>
                                        {isOwner ? (
                                            <TableHeaderCell className="hidden sm:table-cell">
                                                Cabang
                                            </TableHeaderCell>
                                        ) : null}
                                        <SortableHeader
                                            label="Stok"
                                            sortKey="current_stock"
                                            current={sort}
                                            onSort={handleSort}
                                            className="text-right"
                                        />
                                        <TableHeaderCell className="text-right">Min</TableHeaderCell>
                                        <TableHeaderCell>Aktif</TableHeaderCell>
                                        <SortableHeader
                                            label="Biaya Efektif"
                                            sortKey="effective_cost"
                                            current={sort}
                                            onSort={handleSort}
                                            className="text-right"
                                        />
                                        <SortableHeader
                                            label="Nilai Stok"
                                            sortKey="total_value"
                                            current={sort}
                                            onSort={handleSort}
                                            className="text-right"
                                        />
                                    </TableRow>
                                </TableHead>
                                <TableBody>
                                    {items.data.length === 0 ? (
                                        <TableEmpty colSpan={columnCount}>
                                            Belum ada baris stok yang cocok.
                                        </TableEmpty>
                                    ) : (
                                        items.data.map((row) => (
                                            <TableRow key={`${row.material_id}:${row.branch_id}`}>
                                                <TableCell className="min-w-32">
                                                    <div>
                                                        <span className="block font-medium break-words">
                                                            {row.material_name}
                                                        </span>
                                                        <span className="text-on-surface-variant text-xs sm:hidden">
                                                            {[
                                                                row.category_name || null,
                                                                isOwner ? row.branch_name : null,
                                                            ]
                                                                .filter(Boolean)
                                                                .join(' · ')}
                                                        </span>
                                                    </div>
                                                </TableCell>
                                                <TableCell className="hidden sm:table-cell">
                                                    {row.category_name || '-'}
                                                </TableCell>
                                                {isOwner ? (
                                                    <TableCell className="hidden sm:table-cell">
                                                        {row.branch_name}
                                                    </TableCell>
                                                ) : null}
                                                <TableCell className="text-right tabular-nums whitespace-nowrap">
                                                    {quantityWithUnit(row.current_stock, row.unit)}
                                                </TableCell>
                                                <TableCell className="text-right tabular-nums whitespace-nowrap">
                                                    {quantityWithUnit(row.min_stock, row.unit)}
                                                </TableCell>
                                                <TableCell>
                                                    <Badge
                                                        tone={row.is_active ? 'success' : 'neutral'}
                                                    >
                                                        {row.is_active ? 'Aktif' : 'Nonaktif'}
                                                    </Badge>
                                                </TableCell>
                                                <TableCell className="text-right tabular-nums whitespace-nowrap">
                                                    {formatMoney(row.effective_cost)}
                                                </TableCell>
                                                <TableCell className="text-right tabular-nums whitespace-nowrap">
                                                    {formatMoney(row.total_value)}
                                                </TableCell>
                                            </TableRow>
                                        ))
                                    )}
                                </TableBody>
                            </Table>
                            <Pagination
                                page={items.meta.current_page}
                                lastPage={items.meta.last_page}
                                total={items.meta.total}
                                perPage={items.meta.per_page}
                                onPageChange={setPage}
                            />
                        </>
                    ) : null}
                </CardBody>
            </Card>

            {notice ? (
                <Toast message={notice.message} tone={notice.tone} onClose={clearNotice} />
            ) : null}
        </div>
    );
}
