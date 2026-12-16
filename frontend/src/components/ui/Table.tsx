import { ArrowDown, ArrowUp, ArrowUpDown } from 'lucide-react';
import type { ReactNode, ThHTMLAttributes } from 'react';

import { cn } from '../../lib/cn';
import { ariaSort, type TableSort } from '../../lib/sorting';
import { Button } from './Button';

export function Table({
    className,
    children,
    ariaLabel,
}: {
    className?: string;
    children: ReactNode;
    ariaLabel?: string;
}) {
    return (
        <div
            role="region"
            aria-label={ariaLabel}
            tabIndex={0}
            className="overflow-x-auto overscroll-x-contain [scrollbar-width:thin] focus-visible:ring-2 focus-visible:ring-focus-ring focus-visible:ring-offset-2 focus-visible:ring-offset-surface focus-visible:outline-none [&::-webkit-scrollbar-thumb]:rounded-full [&::-webkit-scrollbar-thumb]:bg-outline"
        >
            <table aria-label={ariaLabel} className={cn('w-full min-w-full text-left text-body-md tabular-nums', className)}>
                {children}
            </table>
        </div>
    );
}

export function TableHead({ children }: { children: ReactNode }) {
    return (
        <thead className="border-b border-outline-variant bg-table-header text-label-sm uppercase text-on-surface-variant">
            {children}
        </thead>
    );
}

export function TableBody({ children }: { children: ReactNode }) {
    return <tbody className="divide-y divide-outline-variant">{children}</tbody>;
}

export function TableRow({ className, children }: { className?: string; children: ReactNode }) {
    return <tr className={cn('hover:bg-table-row-hover', className)}>{children}</tr>;
}

export function TableHeaderCell({
    className,
    children,
    ...props
}: ThHTMLAttributes<HTMLTableCellElement> & { children: ReactNode }) {
    return (
        <th scope="col" className={cn('px-2 py-2 whitespace-nowrap sm:px-3', className)} {...props}>
            {children}
        </th>
    );
}

export function SortableHeader({
    label,
    sortKey,
    current,
    onSort,
    className,
}: {
    label: string;
    sortKey: string;
    current: TableSort | null;
    onSort: (key: string) => void;
    className?: string;
}) {
    const direction = ariaSort(current, sortKey);
    const Icon = direction === 'ascending' ? ArrowUp : direction === 'descending' ? ArrowDown : ArrowUpDown;

    return (
        <TableHeaderCell className={className} aria-sort={direction}>
            <Button type="button" variant="ghost" size="sm" className="uppercase max-lg:gap-1 max-lg:px-1" aria-label={`Urutkan ${label}`} onClick={() => onSort(sortKey)}>
                {label}
                <Icon className="h-3.5 w-3.5 max-sm:hidden" aria-hidden="true" />
            </Button>
        </TableHeaderCell>
    );
}

export function TableCell({
    className,
    children,
    colSpan,
}: {
    className?: string;
    children: ReactNode;
    colSpan?: number;
}) {
    return (
        <td colSpan={colSpan} className={cn('px-2 py-2 align-middle sm:px-3', className)}>
            {children}
        </td>
    );
}

export function TableEmpty({ colSpan, children }: { colSpan: number; children: ReactNode }) {
    return (
        <tr>
            <td colSpan={colSpan} className="px-3 py-8 text-left text-body-md text-on-surface-variant sm:text-center">
                {children}
            </td>
        </tr>
    );
}
