import { useId, type TextareaHTMLAttributes } from 'react';

import { cn } from '../../lib/cn';

export interface TextareaProps extends TextareaHTMLAttributes<HTMLTextAreaElement> {
    label?: string;
    error?: string;
    hint?: string;
}

export function Textarea({ label, error, hint, className, id, required, ...props }: TextareaProps) {
    const generatedId = useId();
    const textareaId = id ?? generatedId;
    const describedBy = error ? `${textareaId}-error` : hint ? `${textareaId}-hint` : undefined;

    return (
        <div className="min-w-0 space-y-1.5">
            {label ? (
                <label htmlFor={textareaId} className="min-h-5 flex items-center text-label-md text-on-surface">
                    {label}
                </label>
            ) : null}
            <textarea
                id={textareaId}
                required={required}
                aria-required={required || undefined}
                aria-invalid={error ? true : undefined}
                aria-describedby={describedBy}
                className={cn(
                    'block min-h-24 w-full rounded-control border border-control-border bg-surface px-3 py-2.5 text-body-md text-on-surface shadow-none transition duration-100 ease-state placeholder:text-on-surface-variant/60 focus-visible:ring-2 focus-visible:ring-focus-ring focus-visible:ring-offset-2 focus-visible:ring-offset-surface focus-visible:outline-none disabled:cursor-not-allowed disabled:border-disabled-border disabled:bg-disabled-surface disabled:text-disabled-text',
                    error ? 'border-error' : null,
                    className
                )}
                {...props}
            />
            {hint && !error ? (
                <p id={`${textareaId}-hint`} className="text-body-sm text-on-surface-variant">
                    {hint}
                </p>
            ) : null}
            {error ? (
                <p id={`${textareaId}-error`} role="alert" className="text-body-sm text-error">
                    {error}
                </p>
            ) : null}
        </div>
    );
}
