import { TriangleAlert } from 'lucide-react';
import { Link } from 'react-router';

import type { LowStockItem } from '../api/types';
import { quantityWithUnit } from '../lib/units';
import { Badge } from './ui/Badge';
import { Card, CardBody, CardHeader } from './ui/Card';

export function LowStockAlertCard({
    count,
    items,
    materialsHref,
    isOwner,
}: {
    count: number;
    items: LowStockItem[];
    materialsHref: string;
    isOwner: boolean;
}) {
    if (count <= 0) {
        return null;
    }

    return (
        <Card className="border-warning/30 bg-warning-container">
            <CardHeader className="border-warning/20">
                <div className="flex min-w-0 items-start gap-3">
                    <span className="flex h-9 w-9 shrink-0 items-center justify-center rounded-button bg-warning/15 text-warning">
                        <TriangleAlert className="h-5 w-5" aria-hidden="true" />
                    </span>
                    <div className="min-w-0">
                        <h2 className="text-title-md text-on-surface">
                            Peringatan Stok Menipis
                        </h2>
                        <p className="text-body-sm text-on-surface-variant mt-1">
                            {count} baris stok berada pada atau di bawah stok minimum.
                        </p>
                    </div>
                </div>
                <Badge tone="warning" className="shrink-0">
                    {count} menipis
                </Badge>
            </CardHeader>
            <CardBody className="space-y-3">
                {items.length > 0 ? (
                    <ul className="divide-y divide-warning/20">
                        {items.slice(0, 5).map((item) => (
                            <li
                                key={`${item.material_id}:${item.branch_id}`}
                                className="flex flex-col gap-0.5 py-2 first:pt-0 last:pb-0 sm:flex-row sm:items-baseline sm:justify-between sm:gap-3"
                            >
                                <span className="min-w-0">
                                    <span className="text-body-md text-on-surface block font-medium break-words">
                                        {item.material_name}
                                    </span>
                                    {isOwner ? (
                                        <span className="text-body-sm text-on-surface-variant block break-words">
                                            {item.branch_name}
                                        </span>
                                    ) : null}
                                </span>
                                <span className="text-on-surface shrink-0 text-xs font-semibold tabular-nums">
                                    {`${quantityWithUnit(item.current_stock, item.unit)} / min ${quantityWithUnit(item.min_stock, item.unit)}`}
                                </span>
                            </li>
                        ))}
                    </ul>
                ) : null}
                <Link
                    to={materialsHref}
                    className="text-primary focus-visible:ring-focus-ring focus-visible:ring-offset-surface inline-block rounded-button text-body-md font-semibold hover:underline focus-visible:ring-2 focus-visible:outline-none"
                >
                    Lihat semua di Bahan &amp; Stok
                </Link>
            </CardBody>
        </Card>
    );
}
