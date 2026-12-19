import { useQuery } from '@tanstack/react-query';
import { Ban, Undo2, Wallet } from 'lucide-react';
import { useState } from 'react';

import { api } from '../../api/queries';
import type { Material, Purchase } from '../../api/types';
import { useAuth } from '../../auth/useAuth';
import { ResourceTable, type ResourceColumn } from '../../components/ResourceTable';
import { Badge, type BadgeTone } from '../../components/ui/Badge';
import { Button } from '../../components/ui/Button';
import { FilterBar } from '../../components/ui/FilterBar';
import { Input } from '../../components/ui/Input';
import { SearchInput } from '../../components/ui/SearchInput';
import { Select } from '../../components/ui/Select';
import type { RowAction } from '../../components/ui/RowActions';
import { StatCard } from '../../components/ui/StatCard';
import { Toast } from '../../components/ui/Toast';
import { useBranches } from '../../hooks/useBranches';
import { useDebouncedValue } from '../../hooks/useDebouncedValue';
import { useTableExport, type TableExportFormat } from '../../hooks/useTableExport';
import { formatDate, todayIso } from '../../lib/dates';
import { paymentMethodLabel, purchasePaymentStatusLabel } from '../../lib/labels';
import { formatMoney, formatQuantity } from '../../lib/money';
import { purchaseUnitLabel, quantityWithUnit } from '../../lib/units';
import { PurchaseModal } from './PurchaseModal';
import { PurchasePaymentModal } from './PurchasePaymentModal';
import { PurchaseReturnModal } from './PurchaseReturnModal';
import { VoidPurchaseDialog } from './VoidPurchaseDialog';

export interface PurchaseFilterState {
    search: string;
    branch: string;
    supplierId: string;
    materialId: string;
    paymentMethod: string;
    paymentStatus: string;
    status: string;
    from: string;
    to: string;
}

const initialFilters: PurchaseFilterState = {
    search: '',
    branch: 'all',
    supplierId: '',
    materialId: '',
    paymentMethod: '',
    paymentStatus: '',
    status: '',
    from: '',
    to: '',
};

// oxlint-disable-next-line react/only-export-components
export function purchaseFilterParams(
    filters: PurchaseFilterState,
    isOwner: boolean
): Record<string, string | undefined> {
    const search = filters.search.trim();

    return {
        ...(search ? { search } : {}),
        ...(filters.supplierId ? { supplier_id: filters.supplierId } : {}),
        ...(filters.materialId ? { material_id: filters.materialId } : {}),
        ...(filters.paymentMethod ? { payment_method: filters.paymentMethod } : {}),
        ...(filters.paymentStatus ? { payment_status: filters.paymentStatus } : {}),
        ...(filters.status ? { status: filters.status } : {}),
        ...(filters.from ? { from: filters.from } : {}),
        ...(filters.to ? { to: filters.to } : {}),
        ...(isOwner ? { branch_id: filters.branch || 'all' } : {}),
    };
}

async function fetchMaterialOptions(isOwner: boolean): Promise<Material[]> {
    const params = isOwner ? { branch_id: 'all' } : {};
    const first = await api.materials({ page: 1, per_page: 100, ...params });
    const rows = [...first.data];

    for (let nextPage = 2; nextPage <= first.meta.last_page; nextPage++) {
        const response = await api.materials({
            page: nextPage,
            per_page: 100,
            ...params,
        });

        rows.push(...response.data);
    }

    return rows;
}

function isOverdue(purchase: Purchase, today: string): boolean {
    return (
        purchase.voided_at === null &&
        purchase.due_date !== null &&
        purchase.due_date < today &&
        (purchase.payment_status === 'unpaid' || purchase.payment_status === 'partial')
    );
}

function paymentStatusTone(status: Purchase['payment_status']): BadgeTone {
    if (status === 'paid') {
        return 'success';
    }

    return status === 'partial' ? 'warning' : 'danger';
}

export function PurchasesPage() {
    const { user } = useAuth();
    const isOwner = user?.role === 'owner';
    const today = todayIso();
    const [filters, setFilters] = useState<PurchaseFilterState>(initialFilters);
    const [open, setOpen] = useState(false);
    const [paying, setPaying] = useState<Purchase | null>(null);
    const [returning, setReturning] = useState<Purchase | null>(null);
    const [voiding, setVoiding] = useState<Purchase | null>(null);
    const debouncedSearch = useDebouncedValue(filters.search, 300);
    const { exporting, notice, clearNotice, runExport } = useTableExport();
    const { data: branchesData } = useBranches(isOwner);

    const effectiveFilters = { ...filters, search: debouncedSearch };
    const filterParams = purchaseFilterParams(effectiveFilters, isOwner);
    const filtersSignature = JSON.stringify(filterParams);

    const suppliersQuery = useQuery({
        queryKey: ['suppliers', 'purchase-options'],
        queryFn: () => api.suppliers({ per_page: 100 }),
    });

    const materialsQuery = useQuery({
        queryKey: ['materials', 'purchase-options', isOwner ? 'all' : 'own'],
        queryFn: () => fetchMaterialOptions(isOwner),
    });

    const summaryQuery = useQuery({
        queryKey: ['purchases', 'summary', filtersSignature],
        queryFn: () => api.purchases({ ...filterParams, page: 1, per_page: 1 }),
    });

    const suppliers = suppliersQuery.data?.data ?? [];
    const materials = materialsQuery.data ?? [];
    const summary = summaryQuery.data?.summary;

    const updateFilter = (patch: Partial<PurchaseFilterState>) => {
        setFilters((current) => ({ ...current, ...patch }));
    };

    const handleExport = (format: TableExportFormat) => {
        void runExport(format, () => api.exportPurchases({ ...filterParams, format }));
    };

    const columns: Array<ResourceColumn<Purchase>> = [
        {
            header: 'Tanggal',
            sortKey: 'purchased_at',
            className: 'whitespace-nowrap',
            cell: (purchase) => formatDate(purchase.purchased_at),
        },
        ...(isOwner
            ? [
                  {
                      header: 'Cabang',
                      className: 'hidden sm:table-cell',
                      cell: (purchase: Purchase) => purchase.branch?.name ?? '-',
                  },
              ]
            : []),
        { header: 'Pemasok', sortKey: 'supplier', cell: (purchase) => purchase.supplier ?? '-' },
        {
            header: 'No. Invoice',
            className: 'hidden whitespace-nowrap md:table-cell',
            cell: (purchase) => purchase.invoice_number ?? '-',
        },
        {
            header: 'Metode',
            className: 'hidden whitespace-nowrap sm:table-cell',
            cell: (purchase) => paymentMethodLabel(purchase.payment_method),
        },
        {
            header: 'Status Bayar',
            sortKey: 'payment_status',
            cell: (purchase) => (
                <div className="flex flex-wrap items-center gap-1.5">
                    <Badge tone={paymentStatusTone(purchase.payment_status)}>
                        {purchasePaymentStatusLabel(purchase.payment_status)}
                    </Badge>
                    {isOverdue(purchase, today) ? <Badge tone="warning">Jatuh Tempo</Badge> : null}
                </div>
            ),
        },
        {
            header: 'Total',
            sortKey: 'total_amount',
            className:
                'text-right tabular-nums whitespace-nowrap max-lg:sticky max-lg:right-0 max-lg:border-l max-lg:border-outline-variant max-lg:bg-surface',
            cell: (purchase) => formatMoney(purchase.total_amount),
        },
        {
            header: 'Status',
            cell: (purchase) =>
                purchase.voided_at !== null ? (
                    <Badge tone="danger">Dibatalkan</Badge>
                ) : (
                    <span>-</span>
                ),
        },
    ];

    return (
        <>
            <ResourceTable
                eyebrow={isOwner ? 'Administrasi' : 'Inventaris'}
                title="Pembelian"
                description="Riwayat pembelian bahan dan pencatatan pembelian baru."
                queryKey={['purchases', filtersSignature]}
                queryFn={({ page, sort, direction }) =>
                    api.purchases({ ...filterParams, page, sort, direction })
                }
                columns={columns}
                afterBanner={
                    summary ? (
                        <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                            <StatCard
                                label="Total Belanja"
                                value={formatMoney(summary.total_spend)}
                            />
                            <StatCard
                                label="Total Dibayar"
                                value={formatMoney(summary.total_paid)}
                            />
                            <StatCard
                                label="Sisa Hutang"
                                value={formatMoney(summary.total_payable)}
                            />
                            <StatCard
                                label="Jatuh Tempo"
                                value={String(summary.overdue_count)}
                                hint="Pembelian lewat jatuh tempo"
                            />
                        </div>
                    ) : null
                }
                actions={(purchase): RowAction[] => [
                    ...(purchase.payment_method === 'Tempo' &&
                    purchase.voided_at === null &&
                    purchase.payment_status !== 'paid'
                        ? [
                              {
                                  key: 'bayar-hutang',
                                  label: 'Bayar Hutang',
                                  icon: Wallet,
                                  onSelect: () => setPaying(purchase),
                              },
                          ]
                        : []),
                    ...(purchase.voided_at === null
                        ? [
                              {
                                  key: 'retur',
                                  label: 'Retur',
                                  icon: Undo2,
                                  onSelect: () => setReturning(purchase),
                              },
                              {
                                  key: 'batalkan',
                                  label: 'Batalkan',
                                  icon: Ban,
                                  destructive: true,
                                  onSelect: () => setVoiding(purchase),
                              },
                          ]
                        : []),
                ]}
                rowLabel={(purchase) => purchase.supplier ?? purchase.invoice_number ?? '-'}
                cardActions={
                    <FilterBar
                        actions={
                            <>
                                <Button size="sm" onClick={() => setOpen(true)}>
                                    Catat Pembelian
                                </Button>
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
                                placeholder="Cari pemasok, no. invoice, catatan"
                                value={filters.search}
                                onChange={(event) => updateFilter({ search: event.target.value })}
                            />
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
                                    {(branchesData?.data ?? []).map((branch) => (
                                        <option key={branch.id} value={branch.id}>
                                            {branch.name}
                                        </option>
                                    ))}
                                </Select>
                            </div>
                        ) : null}
                        <div className="w-full sm:w-48">
                            <Select
                                label="Pemasok"
                                value={filters.supplierId}
                                onChange={(event) =>
                                    updateFilter({ supplierId: event.target.value })
                                }
                            >
                                <option value="">Semua pemasok</option>
                                {suppliers.map((supplier) => (
                                    <option key={supplier.id} value={supplier.id}>
                                        {supplier.name}
                                    </option>
                                ))}
                            </Select>
                        </div>
                        <div className="w-full sm:w-48">
                            <Select
                                label="Bahan"
                                value={filters.materialId}
                                onChange={(event) =>
                                    updateFilter({ materialId: event.target.value })
                                }
                            >
                                <option value="">Semua bahan</option>
                                {materials.map((material) => (
                                    <option key={material.id} value={material.id}>
                                        {material.name}
                                    </option>
                                ))}
                            </Select>
                        </div>
                        <div className="w-full sm:w-40">
                            <Select
                                label="Metode"
                                value={filters.paymentMethod}
                                onChange={(event) =>
                                    updateFilter({ paymentMethod: event.target.value })
                                }
                            >
                                <option value="">Semua metode</option>
                                {(['Cash', 'Transfer', 'QRIS', 'Tempo'] as const).map((method) => (
                                    <option key={method} value={method}>
                                        {paymentMethodLabel(method)}
                                    </option>
                                ))}
                            </Select>
                        </div>
                        <div className="w-full sm:w-44">
                            <Select
                                label="Status Bayar"
                                value={filters.paymentStatus}
                                onChange={(event) =>
                                    updateFilter({ paymentStatus: event.target.value })
                                }
                            >
                                <option value="">Semua status bayar</option>
                                <option value="paid">Lunas</option>
                                <option value="partial">Sebagian</option>
                                <option value="unpaid">Belum Lunas</option>
                                <option value="overdue">Jatuh Tempo</option>
                            </Select>
                        </div>
                        <div className="w-full sm:w-40">
                            <Select
                                label="Status"
                                value={filters.status}
                                onChange={(event) => updateFilter({ status: event.target.value })}
                            >
                                <option value="">Semua</option>
                                <option value="active">Aktif</option>
                                <option value="voided">Dibatalkan</option>
                            </Select>
                        </div>
                        <div className="grid w-full grid-cols-1 gap-2 sm:w-auto sm:grid-cols-2">
                            <div className="min-w-0 sm:w-40">
                                <Input
                                    label="Dari"
                                    type="date"
                                    lang="id"
                                    value={filters.from}
                                    onChange={(event) =>
                                        updateFilter({ from: event.target.value })
                                    }
                                />
                            </div>
                            <div className="min-w-0 sm:w-40">
                                <Input
                                    label="Sampai"
                                    type="date"
                                    lang="id"
                                    value={filters.to}
                                    onChange={(event) => updateFilter({ to: event.target.value })}
                                />
                            </div>
                        </div>
                    </FilterBar>
                }
                emptyMessage="Belum ada pembelian yang cocok."
                expandedRow={(purchase) => (
                    <div className="max-sm:max-w-[18rem] space-y-2 py-1">
                        {purchase.items.length === 0 ? (
                            <p className="text-on-surface-variant break-words">
                                Tidak ada rincian item.
                            </p>
                        ) : (
                            <ul className="space-y-1">
                                {purchase.items.map((item) => (
                                    <li
                                        key={item.id}
                                        className="flex flex-col gap-0.5 sm:flex-row sm:flex-wrap sm:items-baseline sm:justify-between sm:gap-x-4"
                                    >
                                        <span className="font-medium break-words">
                                            {item.material?.name ?? '-'}
                                        </span>
                                        <span className="text-on-surface-variant flex flex-col items-start gap-0.5 text-xs tabular-nums break-words sm:items-end">
                                            {item.purchase_unit ? (
                                                <span>
                                                    {`${formatQuantity(item.purchase_quantity)} ${purchaseUnitLabel(item.purchase_unit)} × ${formatMoney(item.purchase_unit_cost ?? '0')} = ${formatMoney(item.subtotal)}`}
                                                </span>
                                            ) : null}
                                            <span>
                                                {`${quantityWithUnit(item.quantity, item.material?.unit)} × ${formatMoney(item.unit_cost)} = ${formatMoney(item.subtotal)}`}
                                            </span>
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        )}
                        <p className="text-on-surface-variant text-xs break-words">
                            {`${isOwner ? `Cabang: ${purchase.branch?.name ?? '-'} · ` : ''}Pemasok: ${purchase.supplier ?? '-'} · No. Invoice: ${purchase.invoice_number ?? '-'} · Jatuh Tempo: ${purchase.due_date ? formatDate(purchase.due_date) : '-'}`}
                        </p>
                        <p className="text-on-surface-variant text-xs break-words">
                            {`Dibayar: ${formatMoney(purchase.paid_amount)} · Diretur: ${formatMoney(purchase.returned_amount)} · Catatan: ${purchase.notes ?? '-'} · Dicatat oleh ${purchase.user?.name ?? '-'}`}
                        </p>
                        {purchase.voided_at !== null ? (
                            <p className="text-xs break-words text-error">
                                {`Alasan pembatalan: ${purchase.void_reason ?? '-'}${purchase.voided_by ? ` · Dibatalkan oleh ${purchase.voided_by.name}` : ''}`}
                            </p>
                        ) : null}
                    </div>
                )}
            />

            {notice ? (
                <Toast message={notice.message} tone={notice.tone} onClose={clearNotice} />
            ) : null}

            {open ? <PurchaseModal onClose={() => setOpen(false)} /> : null}
            {paying ? (
                <PurchasePaymentModal purchase={paying} onClose={() => setPaying(null)} />
            ) : null}
            {returning ? (
                <PurchaseReturnModal purchase={returning} onClose={() => setReturning(null)} />
            ) : null}
            {voiding ? <VoidPurchaseDialog purchase={voiding} onClose={() => setVoiding(null)} /> : null}
        </>
    );
}
