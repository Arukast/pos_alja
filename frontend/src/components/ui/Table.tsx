import { ArrowDown, ArrowUp, ArrowUpDown } from 'lucide-react';
import { createContext, useContext, type ReactNode, type ThHTMLAttributes } from 'react';

import { cn } from '../../lib/cn';
import { ariaSort, type TableSort } from '../../lib/sorting';

export type TableDensity = 'compact' | 'comfortable';

const TableDensityContext = createContext<TableDensity>('comfortable');

const headerDensityClasses: Record<TableDensity, string> = {
    compact: 'px-3 py-2',
    comfortable: 'px-4 py-3',
};

const bodyDensityClasses: Record<TableDensity, string> = {
    compact: 'h-10 px-3 py-2',
    comfortable: 'h-[52px] px-4 py-3',
};

export function Table({
    className,
    children,
    ariaLabel,
    density = 'comfortable',
}: {
    className?: string;
    children: ReactNode;
    ariaLabel?: string;
    density?: TableDensity;
}) {
    return (
        <div
            role="region"
            aria-label={ariaLabel}
            tabIndex={0}
            className="overflow-x-auto overscroll-x-contain [scrollbar-width:thin] focus-visible:ring-2 focus-visible:ring-focus-ring focus-visible:ring-offset-2 focus-visible:ring-offset-surface focus-visible:outline-none [&::-webkit-scrollbar-thumb]:rounded-full [&::-webkit-scrollbar-thumb]:bg-outline"
        >
            <TableDensityContext.Provider value={density}>
                <table aria-label={ariaLabel} className={cn('w-full min-w-full text-left text-body-md tabular-nums', className)}>
                    {children}
                </table>
            </TableDensityContext.Provider>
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
    const density = useContext(TableDensityContext);

    return (
        <th scope="col" className={cn(headerDensityClasses[density], 'whitespace-nowrap', className)} {...props}>
            {children}
        </th>
    );
}

export function SortableHeaderButton({
    label,
    sortKey,
    current,
    onSort,
}: {
    label: string;
    sortKey: string;
    current: TableSort | null;
    onSort: (key: string) => void;
}) {
    const direction = ariaSort(current, sortKey);
    const Icon = direction === 'ascending' ? ArrowUp : direction === 'descending' ? ArrowDown : ArrowUpDown;

    return (
        <button
            type="button"
            className="inline-flex items-center gap-1 rounded-sm p-0 text-left [text-transform:inherit] hover:text-on-surface focus-visible:ring-2 focus-visible:ring-focus-ring focus-visible:ring-offset-2 focus-visible:ring-offset-surface focus-visible:outline-none"
            aria-label={`Urutkan ${label}`}
            onClick={() => onSort(sortKey)}
        >
            {label}
            <Icon className="h-3.5 w-3.5 max-sm:hidden" aria-hidden="true" />
        </button>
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
    return (
        <TableHeaderCell className={className} aria-sort={ariaSort(current, sortKey)}>
            <SortableHeaderButton label={label} sortKey={sortKey} current={current} onSort={onSort} />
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
    const density = useContext(TableDensityContext);

    return (
        <td colSpan={colSpan} className={cn(bodyDensityClasses[density], 'align-middle', className)}>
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
