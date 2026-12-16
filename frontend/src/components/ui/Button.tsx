import { TriangleAlert } from 'lucide-react';
import type { ButtonHTMLAttributes, ReactNode } from 'react';

import { cn } from '../../lib/cn';
import { Spinner } from './Spinner';

export type ButtonVariant = 'primary' | 'secondary' | 'danger' | 'danger-outline' | 'ghost';
export type ButtonSize = 'xs' | 'sm' | 'md';

export interface ButtonProps extends ButtonHTMLAttributes<HTMLButtonElement> {
    variant?: ButtonVariant;
    size?: ButtonSize;
    loading?: boolean;
    children: ReactNode;
}

const variants: Record<ButtonVariant, string> = {
    primary: 'bg-primary text-on-primary hover:bg-primary-hover',
    secondary:
        'border border-control-border bg-surface text-on-surface hover:bg-surface-container',
    danger: 'bg-error text-on-error hover:bg-error-hover',
    'danger-outline': 'border border-error text-error hover:bg-error-container',
    ghost: 'bg-transparent text-on-surface-variant hover:bg-surface-container hover:text-on-surface',
};

const sizes: Record<ButtonSize, string> = {
    xs: 'min-h-10 px-2.5 text-label-md coarse:min-h-11',
    sm: 'min-h-10 px-3 text-label-md coarse:min-h-11',
    md: 'min-h-10 px-4 text-label-lg coarse:min-h-11',
};

export function Button({
    variant = 'primary',
    size = 'md',
    loading = false,
    className,
    children,
    disabled,
    type = 'button',
    ...props
}: ButtonProps) {
    const showDangerIcon = variant === 'danger' || variant === 'danger-outline';

    return (
        <button
            type={type}
            disabled={disabled || loading}
            aria-busy={loading || undefined}
            className={cn(
                'inline-flex items-center justify-center gap-2 rounded-button font-semibold whitespace-nowrap transition duration-100 ease-state focus-visible:ring-2 focus-visible:ring-focus-ring focus-visible:ring-offset-2 focus-visible:ring-offset-surface focus-visible:outline-none disabled:cursor-not-allowed',
                // A loading button keeps its variant identity while busy (spec §7 shared rules).
                loading
                    ? null
                    : 'disabled:border-disabled-border disabled:bg-disabled-surface disabled:text-disabled-text',
                variants[variant],
                sizes[size],
                className
            )}
            {...props}
        >
            {loading ? <Spinner className="h-4 w-4" /> : null}
            {showDangerIcon ? (
                <TriangleAlert className="h-4 w-4" aria-hidden="true" />
            ) : null}
            {children}
        </button>
    );
}
