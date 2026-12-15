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
        <Card className="border-amber-300 bg-amber-50/70 dark:border-amber-500/40 dark:bg-amber-500/10">
            <CardHeader className="border-amber-200 dark:border-amber-500/30">
                <div className="flex min-w-0 items-start gap-3">
                    <span className="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-amber-100 text-amber-700 dark:bg-amber-500/20 dark:text-amber-300">
                        <TriangleAlert className="h-5 w-5" aria-hidden="true" />
                    </span>
                    <div className="min-w-0">
                        <h2 className="text-light-text font-semibold dark:text-gray-100">
                            Peringatan Stok Menipis
                        </h2>
                        <p className="text-light-muted-strong mt-1 text-sm dark:text-gray-300">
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
                    <ul className="divide-y divide-amber-200/70 dark:divide-amber-500/20">
                        {items.slice(0, 5).map((item) => (
                            <li
                                key={`${item.material_id}:${item.branch_id}`}
                                className="flex flex-col gap-0.5 py-2 first:pt-0 last:pb-0 sm:flex-row sm:items-baseline sm:justify-between sm:gap-3"
                            >
                                <span className="min-w-0">
                                    <span className="text-light-text block text-sm font-medium break-words dark:text-gray-100">
                                        {item.material_name}
                                    </span>
                                    {isOwner ? (
                                        <span className="text-light-muted block text-xs break-words dark:text-gray-400">
                                            {item.branch_name}
                                        </span>
                                    ) : null}
                                </span>
                                <span className="text-light-text shrink-0 text-xs font-semibold tabular-nums dark:text-gray-100">
                                    {`${quantityWithUnit(item.current_stock, item.unit)} / min ${quantityWithUnit(item.min_stock, item.unit)}`}
                                </span>
                            </li>
                        ))}
                    </ul>
                ) : null}
                <Link
                    to={materialsHref}
                    className="text-brand-fill-hover dark:text-brand-primary-light focus-visible:ring-brand-fill inline-block rounded-sm text-sm font-semibold hover:underline focus-visible:ring-2 focus-visible:outline-none"
                >
                    Lihat semua di Bahan &amp; Stok
                </Link>
            </CardBody>
        </Card>
    );
}
