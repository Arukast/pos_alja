import { useId, type ReactNode, type SelectHTMLAttributes } from 'react';

import { cn } from '../../lib/cn';

export interface SelectProps extends SelectHTMLAttributes<HTMLSelectElement> {
    label?: string;
    error?: string;
    hint?: string;
    children: ReactNode;
}

export function Select({ label, error, hint, className, id, required, children, ...props }: SelectProps) {
    const generatedId = useId();
    const selectId = id ?? generatedId;
    const describedBy = error ? `${selectId}-error` : hint ? `${selectId}-hint` : undefined;

    return (
        <div className="min-w-0 space-y-1.5">
            {label ? (
                <label htmlFor={selectId} className="min-h-5 flex items-center text-label-md text-on-surface">
                    {label}
                    {required ? (
                        <span aria-hidden="true" className="ml-0.5 text-error">
                            *
                        </span>
                    ) : null}
                </label>
            ) : null}
            <select
                id={selectId}
                required={required}
                aria-required={required || undefined}
                aria-invalid={error ? true : undefined}
                aria-describedby={describedBy}
                className={cn(
                    'block h-10 w-full rounded-control border border-control-border bg-surface px-3 text-body-md text-on-surface shadow-none transition duration-100 ease-state coarse:min-h-11 focus-visible:ring-2 focus-visible:ring-focus-ring focus-visible:ring-offset-2 focus-visible:ring-offset-surface focus-visible:outline-none disabled:cursor-not-allowed disabled:border-disabled-border disabled:bg-disabled-surface disabled:text-disabled-text',
                    error ? 'border-error' : null,
                    className
                )}
                {...props}
            >
                {children}
            </select>
            {hint && !error ? (
                <p id={`${selectId}-hint`} className="text-body-sm text-on-surface-variant">
                    {hint}
                </p>
            ) : null}
            {error ? (
                <p id={`${selectId}-error`} role="alert" className="text-body-sm text-error">
                    {error}
                </p>
            ) : null}
        </div>
    );
}
