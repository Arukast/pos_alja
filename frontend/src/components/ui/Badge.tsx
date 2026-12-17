import { TriangleAlert } from 'lucide-react';
import type { ReactNode } from 'react';

import { cn } from '../../lib/cn';

export type BadgeTone = 'neutral' | 'brand' | 'success' | 'warning' | 'danger' | 'info' | 'secondary';

const tones: Record<BadgeTone, string> = {
    neutral: 'bg-draft-container text-on-draft-container',
    brand: 'bg-primary-container text-on-primary-container',
    success: 'bg-success-container text-on-success-container',
    warning: 'bg-warning-container text-on-warning-container',
    danger: 'bg-error-container text-on-error-container',
    info: 'bg-info-container text-on-info-container',
    secondary: 'bg-secondary-container text-on-secondary-container',
};

export function Badge({
    tone = 'neutral',
    className,
    title,
    ariaLabel,
    children,
}: {
    tone?: BadgeTone;
    className?: string;
    title?: string;
    ariaLabel?: string;
    children: ReactNode;
}) {
    return (
        <span
            title={title}
            aria-label={ariaLabel}
            className={cn(
                'inline-flex items-center gap-1.5 rounded-control px-2 py-0.5 text-label-sm font-semibold',
                tones[tone],
                className
            )}
        >
            {tone === 'danger' ? (
                <TriangleAlert className="h-3 w-3" aria-hidden="true" />
            ) : (
                <span aria-hidden="true" className="h-1.5 w-1.5 rounded-pill bg-current" />
            )}
            {children}
        </span>
    );
}
