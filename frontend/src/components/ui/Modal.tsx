import { X } from 'lucide-react';
import { useEffect, useId, useRef, type ReactNode } from 'react';

import { cn } from '../../lib/cn';
import { trapDialogTab } from '../../lib/focusTrap';

export type ModalSize = 'sm' | 'md' | 'lg' | 'xl';

const sizes: Record<ModalSize, string> = {
    sm: 'max-w-sm',
    md: 'max-w-[560px]',
    lg: 'max-w-2xl',
    xl: 'max-w-4xl',
};


export function Modal({
    open,
    onClose,
    title,
    description,
    children,
    footer,
    size = 'md',
    initialFocusSelector,
}: {
    open: boolean;
    onClose: () => void;
    title: string;
    description?: string;
    children: ReactNode;
    footer?: ReactNode;
    size?: ModalSize;
    initialFocusSelector?: string;
}) {
    const dialogRef = useRef<HTMLDialogElement>(null);
    const titleId = useId();
    const descriptionId = useId();
    const hasBody = children !== null && children !== undefined && children !== false;

    useEffect(() => {
        const dialog = dialogRef.current;

        if (!dialog) {
            return;
        }

        if (open && !dialog.open) {
            if (initialFocusSelector) {
                // showModal() focuses this element instead of the close button.
                dialog.querySelector<HTMLElement>(initialFocusSelector)?.setAttribute('autofocus', '');
            }

            dialog.showModal();
        }

        if (!open && dialog.open) {
            dialog.close();
        }
    }, [open, initialFocusSelector]);

    useEffect(() => {
        const dialog = dialogRef.current;

        if (!open || !dialog || !initialFocusSelector) {
            return;
        }

        const target = () => dialog.querySelector<HTMLElement>(initialFocusSelector);
        const existing = target();

        if (existing) {
            existing.focus();

            return;
        }

        // The target can arrive after the modal opens (for example, a select rendered once options load).
        const observer = new MutationObserver(() => {
            const element = target();

            if (element) {
                element.focus();
                observer.disconnect();
            }
        });

        observer.observe(dialog, { childList: true, subtree: true });

        return () => observer.disconnect();
    }, [open, initialFocusSelector]);

    useEffect(() => {
        const dialog = dialogRef.current;

        if (!dialog) {
            return;
        }

        const handleCancel = (event: Event) => {
            event.preventDefault();
            onClose();
        };

        dialog.addEventListener('cancel', handleCancel);

        return () => dialog.removeEventListener('cancel', handleCancel);
    }, [onClose]);

    return (
        <dialog
            ref={dialogRef}
            aria-labelledby={titleId}
            aria-describedby={description ? descriptionId : undefined}
            onClick={(event) => {
                if (event.target === event.currentTarget) {
                    onClose();
                }
            }}
            onKeyDown={(event) => trapDialogTab(dialogRef.current, document.activeElement, event)}
            className={cn(
                'm-auto max-h-[calc(100vh-2rem)] w-[calc(100%-2rem)] overflow-hidden rounded-2xl border border-light-border bg-light-surface p-0 text-light-text shadow-card backdrop:bg-brand-dark/55 dark:backdrop:bg-black/70 dark:border-surface-300 dark:bg-surface-700 dark:text-gray-100 dark:shadow-none',
                sizes[size]
            )}
        >
            <div className="flex max-h-[calc(100vh-2rem)] flex-col">
                <div className="flex shrink-0 items-start justify-between gap-3 border-b border-light-border px-5 py-4 dark:border-surface-300">
                    <div>
                        <h2 id={titleId} className="text-base font-semibold">
                            {title}
                        </h2>
                        {description ? (
                            <p id={descriptionId} className="mt-0.5 text-sm text-light-muted dark:text-gray-400">
                                {description}
                            </p>
                        ) : null}
                    </div>
                    <button
                        type="button"
                        aria-label="Tutup dialog"
                        className="flex h-11 w-11 sm:h-8 sm:w-8 shrink-0 items-center justify-center rounded-lg p-2 text-light-muted transition hover:bg-light-surface-2 hover:text-light-text focus-visible:ring-2 focus-visible:ring-brand-fill focus-visible:ring-offset-2 focus-visible:ring-offset-light-bg focus-visible:outline-none sm:p-1 dark:text-gray-400 dark:hover:bg-surface-500 dark:hover:text-gray-100 dark:focus-visible:ring-offset-surface-900"
                        onClick={onClose}
                    >
                        <X className="h-4 w-4" />
                    </button>
                </div>
                {hasBody ? <div className="min-h-0 flex-1 overflow-y-auto px-5 py-5">{children}</div> : null}
                {footer ? (
                    <div
                        className={cn(
                            'flex shrink-0 flex-wrap justify-end gap-3 sm:gap-2 px-5 py-4',
                            hasBody ? 'border-t border-light-border dark:border-surface-300' : ''
                        )}
                    >
                        {footer}
                    </div>
                ) : null}
            </div>
        </dialog>
    );
}
