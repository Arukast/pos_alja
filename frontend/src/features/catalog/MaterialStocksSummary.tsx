import { useState } from 'react';

import type { Material } from '../../api/types';
import { Badge } from '../../components/ui/Badge';
import { Button } from '../../components/ui/Button';
import { quantityWithUnit, sumQuantities } from '../../lib/units';
import { MaterialStocksModal } from './MaterialStocksModal';

export function MaterialStocksSummary({ material }: { material: Material }) {
    const [open, setOpen] = useState(false);
    const stocks = material.stocks;

    if (stocks.length === 0) {
        return <>-</>;
    }

    const lowCount = stocks.filter((stock) => stock.is_low_stock === true).length;
    const inactiveCount = stocks.filter((stock) => stock.is_active === false).length;
    const overrideCount = stocks.filter((stock) => stock.price !== null || stock.cost !== null).length;

    const button = (
        <Button
            size="sm"
            variant="secondary"
            className="shrink-0 self-start sm:self-auto"
            aria-label={`Kelola stok ${material.name}`}
            onClick={() => setOpen(true)}
        >
            Kelola stok
        </Button>
    );

    return (
        <>
            <div className="flex flex-col gap-2 sm:flex-row sm:items-start">
                <div className="min-w-0 flex-1">
                    {stocks.length === 1 ? (
                        <>
                            <span
                                className="block truncate font-medium"
                                title={stocks[0].branch_name ?? '-'}
                            >
                                {stocks[0].branch_name ?? '-'}
                            </span>
                            <span className="block tabular-nums whitespace-nowrap">
                                {quantityWithUnit(stocks[0].current_stock, material.unit)}
                            </span>
                            {lowCount > 0 || inactiveCount > 0 || overrideCount > 0 ? (
                                <div className="mt-1 flex flex-wrap gap-1">
                                    {stocks[0].is_low_stock ? <Badge tone="warning">Menipis</Badge> : null}
                                    {stocks[0].is_active === false ? (
                                        <Badge tone="danger">Nonaktif</Badge>
                                    ) : null}
                                    {overrideCount > 0 ? <Badge tone="neutral">Override</Badge> : null}
                                </div>
                            ) : null}
                        </>
                    ) : (
                        <>
                            <span className="block tabular-nums whitespace-nowrap">
                                {quantityWithUnit(
                                    sumQuantities(stocks.map((stock) => stock.current_stock)),
                                    material.unit,
                                )}
                            </span>
                            <span className="text-on-surface-variant block text-xs">
                                {stocks.length} cabang
                            </span>
                            {lowCount > 0 || inactiveCount > 0 || overrideCount > 0 ? (
                                <div className="mt-1 flex flex-wrap gap-1">
                                    {lowCount > 0 ? (
                                        <Badge tone="warning">{lowCount} menipis</Badge>
                                    ) : null}
                                    {inactiveCount > 0 ? (
                                        <Badge tone="danger">{inactiveCount} nonaktif</Badge>
                                    ) : null}
                                    {overrideCount > 0 ? (
                                        <Badge tone="neutral">{overrideCount} override</Badge>
                                    ) : null}
                                </div>
                            ) : null}
                        </>
                    )}
                </div>
                {button}
            </div>
            {open ? <MaterialStocksModal material={material} onClose={() => setOpen(false)} /> : null}
        </>
    );
}
