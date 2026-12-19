import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';

import { api, type WasteReportParams } from '../../api/queries';
import { useAuth } from '../../auth/useAuth';
import { PageBanner } from '../../components/PageBanner';
import {
    ReportFilterBar,
    type ReportDraft,
    type ReportPeriodPreset,
} from '../../components/ReportFilterBar';
import { Badge } from '../../components/ui/Badge';
import { Button } from '../../components/ui/Button';
import { Card, CardBody, CardHeader } from '../../components/ui/Card';
import { EmptyState } from '../../components/ui/EmptyState';
import { SearchInput } from '../../components/ui/SearchInput';
import { Pagination } from '../../components/ui/Pagination';
import { Select } from '../../components/ui/Select';
import { Spinner } from '../../components/ui/Spinner';
import { StatCard } from '../../components/ui/StatCard';
import {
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
import { useReportExport } from '../../hooks/useReportExport';
import { formatDate, todayIso } from '../../lib/dates';
import { formatMoney, formatQuantity } from '../../lib/money';
import { quantityWithUnit, unitLabel } from '../../lib/units';

export interface WasteReportFilterState {
    period: ReportPeriodPreset;
    branch: string;
    start: string;
    end: string;
    materialId: string | null;
    designerId: string | null;
    search: string;
}

// oxlint-disable-next-line react/only-export-components
export function wasteReportFilterParams(
    filters: WasteReportFilterState,
    isOwner: boolean
): WasteReportParams {
    const search = filters.search.trim();

    return {
        period: filters.period,
        ...(isOwner ? { branch_id: filters.branch || 'all' } : {}),
        start_date: filters.start,
        end_date: filters.end,
        ...(filters.materialId ? { material_id: filters.materialId } : {}),
        ...(filters.designerId ? { designer_id: filters.designerId } : {}),
        ...(search !== '' ? { search } : {}),
    };
}

export function WasteReportPage() {
    const today = todayIso();
    const { user } = useAuth();
    const isOwner = user?.role === 'owner';
    const role = isOwner ? 'owner' : 'manager';
    const branchesQuery = useBranches(isOwner);
    const { exporting, notice, clearNotice, exportReport } = useReportExport('waste');

    const [draft, setDraft] = useState<ReportDraft>({
        period: 'daily',
        start: today,
        end: today,
        branch: isOwner ? 'all' : '',
    });
    const [applied, setApplied] = useState<ReportDraft>(draft);
    const [materialId, setMaterialId] = useState<string | null>(null);
    const [designerId, setDesignerId] = useState<string | null>(null);
    const [searchInput, setSearchInput] = useState('');
    const [page, setPage] = useState(1);
    const debouncedSearch = useDebouncedValue(searchInput, 300);

    const reportParams = wasteReportFilterParams(
        {
            period: applied.period,
            branch: applied.branch,
            start: applied.start,
            end: applied.end,
            materialId,
            designerId,
            search: debouncedSearch,
        },
        isOwner
    );

    const query = useQuery({
        queryKey: ['report', 'waste', role, reportParams, page],
        queryFn: () => api.report.waste({ ...reportParams, page }),
    });

    const materialsQuery = useQuery({
        queryKey: ['materials', 'waste-report-options'],
        queryFn: () => api.materials({ per_page: 100 }),
    });

    const designersQuery = useQuery({
        queryKey: ['users', 'designer-options'],
        queryFn: () => api.users({ role: 'designer', per_page: 100 }),
    });

    const data = query.data;
    const summary = data?.summary;
    const showBranchColumn = isOwner && applied.branch === 'all';
    const itemColumnCount = showBranchColumn ? 11 : 10;
    const materialOptions = materialsQuery.data?.data ?? [];
    const designerOptions = designersQuery.data?.data ?? [];

    const handleApply = (next?: ReportDraft) => {
        const resolved = next ?? draft;

        setDraft(resolved);
        setApplied(resolved);
        setPage(1);
    };

    return (
        <div className="space-y-6">
            <PageBanner
                eyebrow={isOwner ? 'Analitik Pemilik' : 'Analitik Cabang'}
                title="Riwayat Bahan Terbuang"
                description="Pantau bahan terbuang, biaya bahan terbuang, dan riwayat catatan limbah produksi pada periode terpilih."
            />
            <ReportFilterBar
                draft={draft}
                branches={branchesQuery.data?.data ?? []}
                loading={query.isFetching}
                showBranch={isOwner}
                exporting={exporting}
                onChange={setDraft}
                onApply={handleApply}
                onExport={(format) => void exportReport(format, reportParams)}
                extraFilters={
                    <>
                        <div className="w-full sm:w-48">
                            <Select
                                label="Bahan"
                                value={materialId ?? ''}
                                onChange={(event) => {
                                    setMaterialId(event.target.value === '' ? null : event.target.value);
                                    setPage(1);
                                }}
                            >
                                <option value="">Semua bahan</option>
                                {materialOptions.map((material) => (
                                    <option key={material.id} value={material.id}>
                                        {material.name}
                                    </option>
                                ))}
                            </Select>
                        </div>
                        <div className="w-full sm:w-48">
                            <Select
                                label="Desainer"
                                value={designerId ?? ''}
                                onChange={(event) => {
                                    setDesignerId(event.target.value === '' ? null : event.target.value);
                                    setPage(1);
                                }}
                            >
                                <option value="">Semua desainer</option>
                                {designerOptions.map((designer) => (
                                    <option key={designer.id} value={designer.id}>
                                        {designer.name}
                                    </option>
                                ))}
                            </Select>
                        </div>
                        <div className="w-full min-w-0 sm:w-56">
                            <SearchInput
                                label="Cari"
                                type="search"
                                placeholder="Cari bahan, catatan, atau invoice"
                                value={searchInput}
                                onChange={(event) => {
                                    setSearchInput(event.target.value);
                                    setPage(1);
                                }}
                            />
                        </div>
                    </>
                }
            />

            {query.isLoading ? (
                <Card>
                    <div role="status" className="flex items-center justify-center px-5 py-16">
                        <Spinner className="text-primary h-6 w-6" />
                    </div>
                </Card>
            ) : null}

            {query.isError || (query.isPaused && !data) ? (
                <EmptyState
                    title="Riwayat bahan terbuang gagal dimuat"
                    description="Periksa koneksi lalu coba lagi."
                    action={
                        <Button variant="secondary" onClick={() => query.refetch()}>
                            Coba lagi
                        </Button>
                    }
                />
            ) : null}

            {data && summary ? (
                <>
                    <section aria-label="Ringkasan bahan terbuang" className="space-y-3">
                        <h2 className="font-semibold">Ringkasan Bahan Terbuang</h2>
                        <div className="grid gap-4 sm:grid-cols-2">
                            <StatCard
                                label="Total Biaya Bahan Terbuang"
                                value={formatMoney(summary.total_waste_cost)}
                                hint="Seluruh biaya bahan terbuang pada periode ini"
                            />
                            <StatCard
                                label="Total Catatan"
                                value={String(summary.total_records)}
                                hint="Jumlah catatan bahan terbuang"
                            />
                        </div>
                        <div className="flex flex-wrap items-center gap-2">
                            <span className="text-on-surface-variant text-xs font-semibold">
                                Total jumlah per satuan
                            </span>
                            {summary.total_quantity_by_unit.length === 0 ? (
                                <span className="text-on-surface-variant text-xs">-</span>
                            ) : (
                                summary.total_quantity_by_unit.map((entry) => (
                                    <Badge key={entry.unit} tone="info">
                                        {quantityWithUnit(entry.quantity, entry.unit)}
                                    </Badge>
                                ))
                            )}
                        </div>
                    </section>

                    <Card className="min-w-0">
                        <CardHeader>
                            <div>
                                <h2 className="font-semibold">Bahan Terbuang Teratas</h2>
                                <p className="text-on-surface-variant text-xs">
                                    10 bahan dengan total biaya terbuang terbesar.
                                </p>
                            </div>
                        </CardHeader>
                        <CardBody>
                            <Table ariaLabel="Bahan Terbuang Teratas">
                                <TableHead>
                                    <TableRow>
                                        <TableHeaderCell>Bahan</TableHeaderCell>
                                        <TableHeaderCell>Satuan</TableHeaderCell>
                                        <TableHeaderCell className="text-right whitespace-nowrap">
                                            Total Jumlah
                                        </TableHeaderCell>
                                        <TableHeaderCell className="text-right whitespace-nowrap">
                                            Total Biaya
                                        </TableHeaderCell>
                                    </TableRow>
                                </TableHead>
                                <TableBody>
                                    {data.by_material.length === 0 ? (
                                        <TableEmpty colSpan={4}>
                                            Belum ada bahan terbuang pada periode ini.
                                        </TableEmpty>
                                    ) : (
                                        data.by_material.map((row) => (
                                            <TableRow key={row.material_id}>
                                                <TableCell className="font-medium">
                                                    {row.material_name || '-'}
                                                </TableCell>
                                                <TableCell>
                                                    {row.unit ? unitLabel(row.unit) : '-'}
                                                </TableCell>
                                                <TableCell className="text-right tabular-nums whitespace-nowrap">
                                                    {formatQuantity(row.total_quantity)}
                                                </TableCell>
                                                <TableCell className="text-right tabular-nums whitespace-nowrap">
                                                    {formatMoney(row.total_cost)}
                                                </TableCell>
                                            </TableRow>
                                        ))
                                    )}
                                </TableBody>
                            </Table>
                        </CardBody>
                    </Card>

                    <Card className="min-w-0">
                        <CardHeader>
                            <h2 className="font-semibold">Catatan Bahan Terbuang</h2>
                        </CardHeader>
                        <CardBody className="space-y-4">
                            <Table ariaLabel="Catatan Bahan Terbuang">
                                <TableHead>
                                    <TableRow>
                                        <TableHeaderCell>Tanggal</TableHeaderCell>
                                        {showBranchColumn ? (
                                            <TableHeaderCell>Cabang</TableHeaderCell>
                                        ) : null}
                                        <TableHeaderCell>Bahan</TableHeaderCell>
                                        <TableHeaderCell>Invoice</TableHeaderCell>
                                        <TableHeaderCell className="text-right whitespace-nowrap">
                                            Jumlah
                                        </TableHeaderCell>
                                        <TableHeaderCell className="text-right whitespace-nowrap">
                                            Biaya Satuan
                                        </TableHeaderCell>
                                        <TableHeaderCell className="text-right whitespace-nowrap">
                                            Total Biaya
                                        </TableHeaderCell>
                                        <TableHeaderCell>Operator</TableHeaderCell>
                                        <TableHeaderCell>Desainer</TableHeaderCell>
                                        <TableHeaderCell>Dimensi</TableHeaderCell>
                                        <TableHeaderCell>Catatan</TableHeaderCell>
                                    </TableRow>
                                </TableHead>
                                <TableBody>
                                    {data.items.data.length === 0 ? (
                                        <TableEmpty colSpan={itemColumnCount}>
                                            Belum ada bahan terbuang pada periode ini.
                                        </TableEmpty>
                                    ) : (
                                        data.items.data.map((item) => (
                                            <TableRow key={item.id}>
                                                <TableCell className="whitespace-nowrap">
                                                    {formatDate(item.logged_at)}
                                                </TableCell>
                                                {showBranchColumn ? (
                                                    <TableCell className="whitespace-nowrap">
                                                        {item.branch_name || '-'}
                                                    </TableCell>
                                                ) : null}
                                                <TableCell className="font-medium">
                                                    {item.material?.name ?? '-'}
                                                </TableCell>
                                                <TableCell className="whitespace-nowrap">
                                                    {item.invoice_number || '-'}
                                                </TableCell>
                                                <TableCell className="text-right tabular-nums whitespace-nowrap">
                                                    {quantityWithUnit(
                                                        item.quantity,
                                                        item.material?.unit
                                                    )}
                                                </TableCell>
                                                <TableCell className="text-right tabular-nums whitespace-nowrap">
                                                    {formatMoney(item.unit_cost)}
                                                </TableCell>
                                                <TableCell className="text-right tabular-nums whitespace-nowrap">
                                                    {formatMoney(item.wasted_cost)}
                                                </TableCell>
                                                <TableCell className="whitespace-nowrap">
                                                    {item.operator_name || '-'}
                                                </TableCell>
                                                <TableCell className="whitespace-nowrap">
                                                    {item.designer_name || '-'}
                                                </TableCell>
                                                <TableCell className="whitespace-nowrap">
                                                    {item.dimensions || '-'}
                                                </TableCell>
                                                <TableCell className="min-w-40 max-w-[18rem] whitespace-normal">
                                                    {item.notes || '-'}
                                                </TableCell>
                                            </TableRow>
                                        ))
                                    )}
                                </TableBody>
                            </Table>
                            <Pagination
                                page={data.items.meta.current_page}
                                lastPage={data.items.meta.last_page}
                                total={data.items.meta.total}
                                perPage={data.items.meta.per_page}
                                onPageChange={setPage}
                            />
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
