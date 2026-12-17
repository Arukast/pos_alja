import { useQuery } from '@tanstack/react-query';
import { ChevronDown, ChevronRight } from 'lucide-react';
import { Fragment, useEffect, useState, type ReactNode } from 'react';

import type { Paginated } from '../api/types';
import { listCardTitle } from '../lib/labels';
import { ariaSort, nextSort, queryKeySignature, type TableQueryParams, type TableSort } from '../lib/sorting';
import { PageBanner } from './PageBanner';
import { Button } from './ui/Button';
import { Card, CardBody, CardHeader } from './ui/Card';
import { EmptyState } from './ui/EmptyState';
import { Pagination } from './ui/Pagination';
import { RowActions, type RowAction } from './ui/RowActions';
import { SortableHeader, SortableHeaderButton, Table, TableBody, TableCell, TableEmpty, TableHead, TableHeaderCell, TableRow, type TableDensity } from './ui/Table';

function isRowActionArray(value: unknown): value is RowAction[] {
    return (
        Array.isArray(value) &&
        value.every(
            (item) =>
                item !== null &&
                typeof item === 'object' &&
                'key' in item &&
                'label' in item &&
                'icon' in item
        )
    );
}

export interface ResourceColumn<T> {
    header: string;
    cell: (row: T) => ReactNode;
    className?: string;
    sortKey?: string;
    /** Stacked secondary sortable header inside the same cell (merged columns). */
    subHeader?: { label: string; sortKey: string };
}

export function ResourceTable<T extends { id: string }>({
    title,
    description,
    eyebrow,
    queryKey,
    queryFn,
    columns,
    cardActions,
    heading,
    showSummary = true,
    emptyMessage = 'Belum ada data.',
    expandedRow,
    initialSort = null,
    rowClassName,
    actions,
    rowLabel,
    hideBanner = false,
    afterBanner,
    cardBreakpoint = 'sm',
    panelId,
    panelLabelledBy,
    density = 'comfortable',
}: {
    title: string;
    description?: string;
    eyebrow?: string;
    queryKey: readonly unknown[];
    queryFn: (params: TableQueryParams) => Promise<Paginated<T>>;
    columns: ResourceColumn<T>[];
    afterBanner?: ReactNode;
    cardActions?: ReactNode;
    heading?: string;
    showSummary?: boolean;
    emptyMessage?: string;
    expandedRow?: (row: T) => ReactNode;
    initialSort?: TableSort | null;
    rowClassName?: (row: T) => string | undefined;
    /**
     * Row actions: a trailing column from sm up, and inside the first cell on phones.
     * Descriptor arrays render via RowActions; legacy ReactNode results render as-is
     * (transitional compatibility, removed in Task 7).
     */
    actions?: (row: T) => RowAction[] | ReactNode;
    /** Context for the overflow menu trigger label (feeds `Aksi lainnya untuk …`). */
    rowLabel?: (row: T) => string;
    /** Omit the internal PageBanner; `title` still labels the table and card heading fallback. */
    hideBanner?: boolean;
    /** Switch from inline card rows to table columns at `sm` (default) or `lg`. */
    cardBreakpoint?: 'sm' | 'lg';
    panelId?: string;
    panelLabelledBy?: string;
    density?: TableDensity;
}) {
    const [page, setPage] = useState(1);
    const [sort, setSort] = useState<TableSort | null>(initialSort ?? null);
    const [expanded, setExpanded] = useState<string | null>(null);
    const keySignature = queryKeySignature(queryKey);

    // Filter changes must reset pagination and sort; the wrapper owns both states.
    useEffect(() => {
        // eslint-disable-next-line react/set-state-in-effect
        setPage(1);
        setSort(initialSort ?? null);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [keySignature]);

    const columnCount = columns.length + (expandedRow ? 1 : 0) + (actions ? 1 : 0);
    // Trailing Aksi/Rincian stay pinned at the scroll-region right edge so primary
    // actions remain reachable even when a wide table scrolls internally. Rincian
    // is a fixed w-16 column (px-3! keeps its width density-independent).
    const actionsStickyOffset = expandedRow ? 'right-16' : 'right-0';
    const cardBreakpointClass = cardBreakpoint === 'lg' ? 'lg' : 'sm';
    const query = useQuery({
        queryKey: [...queryKey, sort?.sort ?? '', sort?.direction ?? '', page],
        queryFn: () => queryFn({ page, sort: sort?.sort, direction: sort?.direction }),
    });

    return (
        <div className="space-y-6">
            {hideBanner ? null : <PageBanner eyebrow={eyebrow} title={title} description={description} />}

            {afterBanner}

            <Card>
                {cardActions ? (
                    <CardHeader className="flex-col items-stretch gap-3 sm:flex-row sm:items-start">
                        <h2 className="font-semibold">{heading ?? listCardTitle(title)}</h2>
                        <div className="flex w-full min-w-0 sm:ml-auto sm:w-auto sm:flex-1 flex-wrap items-end gap-2">
                            {cardActions}
                        </div>
                    </CardHeader>
                ) : null}
                <CardBody>
                    <div
                        role={panelId ? 'tabpanel' : undefined}
                        id={panelId}
                        aria-labelledby={panelLabelledBy}
                    >
                    {query.isLoading ? (
                        <div role="status" aria-busy="true" aria-label="Memuat data" className="space-y-2 py-2">
                            <div className="bg-surface-container h-9 animate-pulse rounded-panel" />
                            {Array.from({ length: 5 }).map((_, index) => (
                                <div
                                    key={index}
                                    className="bg-surface-container h-10 animate-pulse rounded-panel"
                                />
                            ))}
                        </div>
                    ) : query.isError || (query.isPaused && !query.data) ? (
                        <EmptyState
                            title="Data gagal dimuat"
                            description="Periksa koneksi lalu coba lagi."
                            action={
                                <Button variant="secondary" onClick={() => query.refetch()}>
                                    Coba lagi
                                </Button>
                            }
                        />
                    ) : query.data ? (
                        <>
                            <Table ariaLabel={title} density={density}>
                                <TableHead>
                                    <TableRow>
                                        {columns.map((column) => {
                                            if (column.sortKey && !column.subHeader) {
                                                return (
                                                    <SortableHeader
                                                        key={column.header}
                                                        label={column.header}
                                                        sortKey={column.sortKey}
                                                        current={sort}
                                                        onSort={(key) => setSort((current) => nextSort(current, key))}
                                                        className={column.className}
                                                    />
                                                );
                                            }

                                            if (!column.sortKey && !column.subHeader) {
                                                return (
                                                    <TableHeaderCell key={column.header} className={column.className}>
                                                        {column.header}
                                                    </TableHeaderCell>
                                                );
                                            }

                                            const activeSortKey =
                                                column.sortKey && ariaSort(sort, column.sortKey) !== 'none'
                                                    ? column.sortKey
                                                    : column.subHeader && ariaSort(sort, column.subHeader.sortKey) !== 'none'
                                                      ? column.subHeader.sortKey
                                                      : null;

                                            return (
                                                <TableHeaderCell
                                                    key={column.header}
                                                    className={column.className}
                                                    aria-sort={activeSortKey ? ariaSort(sort, activeSortKey) : 'none'}
                                                >
                                                    <span className="flex flex-col gap-1">
                                                        {column.sortKey ? (
                                                            <SortableHeaderButton
                                                                label={column.header}
                                                                sortKey={column.sortKey}
                                                                current={sort}
                                                                onSort={(key) => setSort((current) => nextSort(current, key))}
                                                            />
                                                        ) : (
                                                            <span>{column.header}</span>
                                                        )}
                                                        {column.subHeader ? (
                                                            <SortableHeaderButton
                                                                label={column.subHeader.label}
                                                                sortKey={column.subHeader.sortKey}
                                                                current={sort}
                                                                onSort={(key) => setSort((current) => nextSort(current, key))}
                                                            />
                                                        ) : null}
                                                    </span>
                                                </TableHeaderCell>
                                            );
                                        })}
                                        {actions ? (
                                            <TableHeaderCell
                                                className={`sticky ${actionsStickyOffset} z-20 hidden border-l border-outline-variant bg-surface ${cardBreakpointClass}:table-cell`}
                                            >
                                                Aksi
                                            </TableHeaderCell>
                                        ) : null}
                                        {expandedRow ? (
                                            <TableHeaderCell className="sticky right-0 z-20 w-16 px-3! border-l border-outline-variant bg-surface text-right">
                                                <span className="sr-only">Rincian</span>
                                            </TableHeaderCell>
                                        ) : null}
                                    </TableRow>
                                </TableHead>
                                <TableBody>
                                    {query.data.data.length === 0 ? (
                                        <TableEmpty colSpan={columnCount}>{emptyMessage}</TableEmpty>
                                    ) : (
                                        query.data.data.map((row) => {
                                            const isExpanded = expanded === row.id;
                                            const rawActions = actions?.(row);
                                            const actionNode = isRowActionArray(rawActions) ? (
                                                <RowActions actions={rawActions} rowLabel={rowLabel?.(row)} />
                                            ) : (
                                                rawActions
                                            );
                                            const hasActionContent = isRowActionArray(rawActions)
                                                ? rawActions.some((item) => !item.hidden)
                                                : Boolean(actionNode);

                                            return (
                                                <Fragment key={row.id}>
                                                    <TableRow className={rowClassName?.(row)}>
                                                        {columns.map((column, index) => (
                                                            <TableCell key={column.header} className={column.className}>
                                                                {column.cell(row)}
                                                                {hasActionContent && index === 0 ? (
                                                                    <div
                                                                        className={`mt-3 flex flex-wrap items-center gap-2 ${cardBreakpointClass}:hidden`}
                                                                    >
                                                                        {actionNode}
                                                                    </div>
                                                                ) : null}
                                                            </TableCell>
                                                        ))}
                                                        {actions ? (
                                                            <TableCell
                                                                className={`sticky ${actionsStickyOffset} z-10 hidden border-l border-outline-variant bg-surface ${cardBreakpointClass}:table-cell`}
                                                            >
                                                                <div className="flex flex-wrap items-center gap-2">
                                                                    {actionNode}
                                                                </div>
                                                            </TableCell>
                                                        ) : null}
                                                        {expandedRow ? (
                                                            <TableCell className="sticky right-0 z-10 w-16 px-3! border-l border-outline-variant bg-surface text-right">
                                                                <Button
                                                                    size="sm"
                                                                    variant="ghost"
                                                                    aria-expanded={isExpanded}
                                                                    aria-label={
                                                                        isExpanded
                                                                            ? 'Sembunyikan rincian'
                                                                            : 'Tampilkan rincian'
                                                                    }
                                                                    onClick={() =>
                                                                        setExpanded(isExpanded ? null : row.id)
                                                                    }
                                                                >
                                                                    {isExpanded ? (
                                                                        <ChevronDown className="h-4 w-4" />
                                                                    ) : (
                                                                        <ChevronRight className="h-4 w-4" />
                                                                    )}
                                                                </Button>
                                                            </TableCell>
                                                        ) : null}
                                                    </TableRow>
                                                    {expandedRow && isExpanded ? (
                                                        <tr className="bg-surface-container/40">
                                                            <TableCell colSpan={columnCount}>
                                                                {expandedRow ? expandedRow(row) : null}
                                                            </TableCell>
                                                        </tr>
                                                    ) : null}
                                                </Fragment>
                                            );
                                        })
                                    )}
                                </TableBody>
                            </Table>
                            <Pagination
                                page={query.data.meta.current_page}
                                lastPage={query.data.meta.last_page}
                                total={query.data.meta.total}
                                perPage={query.data.meta.per_page}
                                showSummary={showSummary}
                                onPageChange={setPage}
                            />
                        </>
                    ) : null}
                    </div>
                </CardBody>
            </Card>

        </div>
    );
}
