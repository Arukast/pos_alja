import { useState } from 'react';

import { api } from '../../api/queries';
import type { ProductionMaterial } from '../../api/types';
import { ResourceTable, type ResourceColumn } from '../../components/ResourceTable';
import { Badge } from '../../components/ui/Badge';
import { Checkbox } from '../../components/ui/Checkbox';
import { FilterCheck } from '../../components/ui/FilterBar';
import { quantityWithUnit, unitLabel } from '../../lib/units';

export function ProductionMaterialsPage() {
    const [lowStock, setLowStock] = useState(false);

    const columns: Array<ResourceColumn<ProductionMaterial>> = [
        {
            header: 'Bahan',
            sortKey: 'name',
            cell: (material) => (
                <>
                    <span className="font-medium break-words">{material.name}</span>
                    <p className="text-on-surface-variant text-xs">
                        {[material.type, material.dimensions, unitLabel(material.unit)]
                            .filter(Boolean)
                            .join(' · ')}
                        <span className="sm:hidden">
                            {' · '}Min {quantityWithUnit(material.min_stock, material.unit)}
                        </span>
                    </p>
                </>
            ),
        },
        {
            header: 'Kategori',
            className: 'hidden sm:table-cell',
            cell: (material) => material.category?.name ?? '-',
        },
        {
            header: 'Stok',
            className: 'text-right tabular-nums whitespace-nowrap',
            cell: (material) => quantityWithUnit(material.current_stock, material.unit),
        },
        {
            header: 'Minimum',
            className: 'hidden text-right tabular-nums whitespace-nowrap sm:table-cell',
            cell: (material) => quantityWithUnit(material.min_stock, material.unit),
        },
        {
            header: 'Status',
            className: 'whitespace-nowrap',
            cell: (material) =>
                material.is_low_stock === null ? (
                    '-'
                ) : material.is_low_stock ? (
                    <Badge tone="warning">Menipis</Badge>
                ) : (
                    <Badge tone="success">Tersedia</Badge>
                ),
        },
    ];

    return (
        <ResourceTable
            eyebrow="Produksi"
            title="Bahan & Stok"
            description="Stok bahan cabang dan peringatan stok minimum."
            queryKey={['production', 'materials', lowStock]}
            queryFn={({ page, sort, direction }) =>
                api.materials<ProductionMaterial>({
                    page,
                    sort,
                    direction,
                    low_stock: lowStock ? 1 : undefined,
                })
            }
            columns={columns}
            cardActions={
                <FilterCheck>
                    <Checkbox
                        label="Hanya stok minimum"
                        checked={lowStock}
                        onChange={(event) => setLowStock(event.target.checked)}
                    />
                </FilterCheck>
            }
            emptyMessage={
                lowStock ? 'Tidak ada bahan pada batas stok minimum.' : 'Belum ada bahan.'
            }
        />
    );
}
