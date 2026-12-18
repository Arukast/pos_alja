import { useId, type InputHTMLAttributes } from 'react';

import { cn } from '../../lib/cn';

export interface CheckboxProps extends Omit<InputHTMLAttributes<HTMLInputElement>, 'type'> {
    label: string;
    error?: string;
    variant?: 'default' | 'pill' | 'bare';
}

export function Checkbox({ label, error, variant = 'default', className, id, ...props }: CheckboxProps) {
    const generatedId = useId();
    const checkboxId = id ?? generatedId;

    return (
        <div className="space-y-1">
            <label
                htmlFor={checkboxId}
                className={cn(
                    variant === 'bare'
                        ? 'relative flex h-4 w-4 items-center justify-center'
                        : 'flex min-h-10 items-center gap-3 text-body-md text-on-surface coarse:min-h-11',
                    variant === 'pill'
                        ? 'rounded-control border border-control-border bg-surface px-3 has-checked:border-primary has-checked:bg-primary-container has-checked:text-on-primary-container has-disabled:border-disabled-border has-disabled:bg-disabled-surface has-disabled:text-disabled-text'
                        : null
                )}
            >
                <input
                    id={checkboxId}
                    type="checkbox"
                    aria-invalid={error ? true : undefined}
                    aria-describedby={error ? `${checkboxId}-error` : undefined}
                    className={cn(
                        'h-4 w-4 shrink-0 rounded-control border-control-border bg-surface text-primary accent-primary transition duration-100 ease-state checked:border-primary checked:bg-primary checked:text-on-primary indeterminate:border-primary indeterminate:bg-primary indeterminate:text-on-primary focus:ring-2 focus:ring-focus-ring focus:ring-offset-2 focus:ring-offset-surface focus:outline-none focus-visible:ring-2 focus-visible:ring-focus-ring focus-visible:ring-offset-2 focus-visible:ring-offset-surface focus-visible:outline-none disabled:cursor-not-allowed disabled:border-disabled-border disabled:bg-disabled-surface disabled:text-disabled-text disabled:checked:border-disabled-border disabled:checked:bg-disabled-surface',
                        variant === 'bare'
                            ? "relative after:absolute after:top-1/2 after:left-1/2 after:h-10 after:w-10 after:-translate-x-1/2 after:-translate-y-1/2 after:content-[''] coarse:after:h-11 coarse:after:w-11"
                            : null,
                        className
                    )}
                    {...props}
                />
                {variant === 'bare' ? null : <span>{label}</span>}
            </label>
            {error ? (
                <p id={`${checkboxId}-error`} role="alert" className="text-body-sm text-error">
                    {error}
                </p>
            ) : null}
        </div>
    );
}
