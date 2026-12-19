import { useId, type InputHTMLAttributes, type ReactNode } from 'react';

import { cn } from '../../lib/cn';

export interface InputProps extends InputHTMLAttributes<HTMLInputElement> {
    label?: string;
    error?: string;
    hint?: string;
    endAdornment?: ReactNode;
    labelAccessory?: ReactNode;
}

export function Input({
    label,
    error,
    hint,
    endAdornment,
    labelAccessory,
    className,
    id,
    required,
    ...props
}: InputProps) {
    const generatedId = useId();
    const inputId = id ?? generatedId;
    const describedBy = error ? `${inputId}-error` : hint ? `${inputId}-hint` : undefined;

    return (
        <div className="min-w-0 space-y-1.5">
            {label ? (
                <label
                    htmlFor={inputId}
                    className={
                        labelAccessory
                            ? 'min-h-5 flex items-center gap-2 text-label-md text-on-surface'
                            : 'min-h-5 flex items-center text-label-md text-on-surface'
                    }
                >
                    {label}
                    {required ? (
                        <span aria-hidden="true" className="ml-0.5 text-error">
                            *
                        </span>
                    ) : null}
                    {labelAccessory}
                </label>
            ) : null}
            <div className="relative">
                <input
                    id={inputId}
                    required={required}
                    aria-required={required || undefined}
                    aria-invalid={error ? true : undefined}
                    aria-describedby={describedBy}
                    className={cn(
                        'block h-10 w-full rounded-control border border-control-border bg-surface px-3 text-body-md text-on-surface shadow-none transition duration-100 ease-state placeholder:text-on-surface-variant/60 coarse:min-h-11 focus-visible:ring-2 focus-visible:ring-focus-ring focus-visible:ring-offset-2 focus-visible:ring-offset-surface focus-visible:outline-none disabled:cursor-not-allowed disabled:border-disabled-border disabled:bg-disabled-surface disabled:text-disabled-text',
                        endAdornment ? 'pr-11' : null,
                        error ? 'border-error' : null,
                        className
                    )}
                    {...props}
                />
                {endAdornment ? (
                    <div className="absolute inset-y-0 right-0 flex items-center justify-center">
                        {endAdornment}
                    </div>
                ) : null}
            </div>
            {hint && !error ? (
                <p id={`${inputId}-hint`} className="text-body-sm text-on-surface-variant">
                    {hint}
                </p>
            ) : null}
            {error ? (
                <p id={`${inputId}-error`} role="alert" className="text-body-sm text-error">
                    {error}
                </p>
            ) : null}
        </div>
    );
}
