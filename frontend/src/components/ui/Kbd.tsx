import type { ReactNode } from 'react';

import { cn } from '../../lib/cn';

export function Kbd({
    children,
    label,
    className,
}: {
    children: ReactNode;
    label?: string;
    className?: string;
}) {
    return (
        <kbd
            title={label}
            className={cn(
                'inline-flex h-5 min-w-5 items-center justify-center rounded-control border border-outline bg-surface-container px-1.5 font-mono text-mono-sm leading-none text-on-surface-variant',
                className
            )}
        >
            {label ? (
                <>
                    <span aria-hidden="true">{children}</span>
                    <span className="sr-only">{label}</span>
                </>
            ) : (
                children
            )}
        </kbd>
    );
}
