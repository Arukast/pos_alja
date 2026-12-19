import type { ReactNode } from 'react';

import { cn } from '../../lib/cn';

const filterActionsClassName = 'flex flex-wrap items-end gap-2 sm:ml-auto';

export interface FilterBarProps {
    children?: ReactNode;
    actions?: ReactNode;
    className?: string;
}

export function FilterBar({ children, actions, className }: FilterBarProps) {
    return (
        <div className={cn('flex w-full min-w-0 flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-end', className)}>
            {children}
            {actions ? <div className={filterActionsClassName}>{actions}</div> : null}
        </div>
    );
}

export interface FilterGridProps {
    children?: ReactNode;
    actions?: ReactNode;
    className?: string;
}

export function FilterGrid({ children, actions, className }: FilterGridProps) {
    return (
        <div className={cn('grid w-full min-w-0 items-end gap-3', className)}>
            {children}
            {actions ? <div className={filterActionsClassName}>{actions}</div> : null}
        </div>
    );
}

export interface FilterCheckProps {
    children?: ReactNode;
    className?: string;
}

export function FilterCheck({ children, className }: FilterCheckProps) {
    return <div className={cn('flex h-10 min-w-0 items-center coarse:min-h-11', className)}>{children}</div>;
}
