import type { ReactNode } from 'react';

import { cn } from '../../lib/cn';

export function Card({ className, children }: { className?: string; children: ReactNode }) {
    return (
        <section
            className={cn('rounded-panel border border-outline-variant bg-surface', className)}
        >
            {children}
        </section>
    );
}

export function CardHeader({ className, children }: { className?: string; children: ReactNode }) {
    return (
        <header
            className={cn(
                'flex flex-col gap-3 border-b border-outline-variant px-5 py-4 sm:flex-row sm:items-start sm:justify-between',
                className
            )}
        >
            {children}
        </header>
    );
}

export function CardBody({ className, children }: { className?: string; children: ReactNode }) {
    return <div className={cn('px-5 py-5', className)}>{children}</div>;
}

export function CardFooter({ className, children }: { className?: string; children: ReactNode }) {
    return (
        <footer className={cn('border-t border-outline-variant px-5 py-4', className)}>
            {children}
        </footer>
    );
}
