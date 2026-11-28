import { useQuery } from '@tanstack/react-query';
import { ChevronDown, ChevronRight } from 'lucide-react';
import { Fragment, useEffect, useState, type ReactNode } from 'react';

import type { Paginated } from '../api/types';
import { listCardTitle } from '../lib/labels';
import { nextSort, queryKeySignature, type TableQueryParams, type TableSort } from '../lib/sorting';
import { PageBanner } from './PageBanner';
import { Button } from './ui/Button';
import { Card, CardBody, CardHeader } from './ui/Card';
import { EmptyState } from './ui/EmptyState';
import { Pagination } from './ui/Pagination';
import { Spinner } from './ui/Spinner';
import { SortableHeader, Table, TableBody, TableCell, TableEmpty, TableHead, TableHeaderCell, TableRow } from './ui/Table';

export interface ResourceColumn<T> {
    header: string;
    cell: (row: T) => ReactNode;
    className?: string;
    sortKey?: string;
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
}: {
    title: string;
    description?: string;
    eyebrow?: string;
    queryKey: readonly unknown[];
    queryFn: (params: TableQueryParams) => Promise<Paginated<T>>;
    columns: ResourceColumn<T>[];
    cardActions?: ReactNode;
    heading?: string;
    showSummary?: boolean;
    emptyMessage?: string;
    expandedRow?: (row: T) => ReactNode;
    initialSort?: TableSort | null;
}) {
    const [page, setPage] = useState(1);
    const [sort, setSort] = useState<TableSort | null>(initialSort ?? null);
    const [expanded, setExpanded] = useState<string | null>(null);
    const keySignature = queryKeySignature(queryKey);

    // Filter changes must reset pagination and sort; the wrapper owns both states.
    useEffect(() => {
        // eslint-disable-next-line react/set-state-in-effect
        setPage(1);
        setSort(null);
    }, [keySignature]);

    const columnCount = columns.length + (expandedRow ? 1 : 0);
    const query = useQuery({
        queryKey: [...queryKey, sort?.sort ?? '', sort?.direction ?? '', page],
        queryFn: () => queryFn({ page, sort: sort?.sort, direction: sort?.direction }),
    });

    return (
        <div className="space-y-6">
            <PageBanner eyebrow={eyebrow} title={title} description={description} />

            <Card>
                {cardActions ? (
                    <CardHeader>
                        <h2 className="font-semibold">{heading ?? listCardTitle(title)}</h2>
                        <div className="ml-auto flex flex-wrap items-center gap-2">{cardActions}</div>
                    </CardHeader>
                ) : null}
                <CardBody>
                    {query.isLoading ? (
                        <div className="flex justify-center py-10">
                            <Spinner className="text-brand-primary h-6 w-6" />
                        </div>
                    ) : query.isError ? (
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
                            <Table ariaLabel={title}>
                                <TableHead>
                                    <TableRow>
                                        {columns.map((column) => column.sortKey ? (
                                            <SortableHeader
                                                key={column.header}
                                                label={column.header}
                                                sortKey={column.sortKey}
                                                current={sort}
                                                onSort={(key) => setSort((current) => nextSort(current, key))}
                                                className={column.className}
                                            />
                                        ) : (
                                            <TableHeaderCell key={column.header} className={column.className}>
                                                {column.header}
                                            </TableHeaderCell>
                                        ))}
                                        {expandedRow ? (
                                            <TableHeaderCell className="text-right">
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

                                            return (
                                                <Fragment key={row.id}>
                                                    <TableRow>
                                                        {columns.map((column) => (
                                                            <TableCell key={column.header} className={column.className}>
                                                                {column.cell(row)}
                                                            </TableCell>
                                                        ))}
                                                        {expandedRow ? (
                                                            <TableCell className="text-right">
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
                                                        <tr className="bg-light-surface-2/40 dark:bg-surface-600/30">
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
                </CardBody>
            </Card>

        </div>
    );
}
