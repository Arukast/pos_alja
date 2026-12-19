import type { ReactNode } from 'react';

import { cn } from '../../lib/cn';

export function StatCard({
    label,
    value,
    hint,
    icon,
    className,
}: {
    label: string;
    value: string;
    hint?: string;
    icon?: ReactNode;
    className?: string;
}) {
    return (
        <div className={cn('rounded-panel border border-outline-variant bg-surface p-5', className)}>
            <div className="flex items-start justify-between gap-3">
                <p className="text-label-sm uppercase text-on-surface-variant">{label}</p>
                {icon ? (
                    <span className="flex h-8 w-8 items-center justify-center rounded-button bg-primary-container text-on-primary-container">
                        {icon}
                    </span>
                ) : null}
            </div>
            <p className="mt-2 font-sans text-headline-lg tabular-nums text-on-surface">{value}</p>
            {hint ? <p className="mt-1 text-body-sm text-on-surface-variant">{hint}</p> : null}
        </div>
    );
}
