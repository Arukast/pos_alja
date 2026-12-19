import type { ReactNode } from 'react';

export function EmptyState({
    title,
    description,
    action,
}: {
    title: string;
    description?: string;
    action?: ReactNode;
}) {
    return (
        <div className="flex flex-col items-center justify-center rounded-panel border border-dashed border-outline-variant px-6 py-12 text-center">
            <p className="text-title-md text-on-surface">{title}</p>
            {description ? (
                <p className="mt-1 max-w-md text-body-sm text-on-surface-variant">
                    {description}
                </p>
            ) : null}
            {action ? <div className="mt-4">{action}</div> : null}
        </div>
    );
}
