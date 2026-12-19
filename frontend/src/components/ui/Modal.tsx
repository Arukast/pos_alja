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
                'm-auto max-h-[calc(100vh-2rem)] w-[calc(100%-2rem)] overflow-hidden rounded-modal border border-outline bg-surface p-0 text-on-surface shadow-overlay backdrop:bg-scrim',
                sizes[size]
            )}
        >
            <div className="flex max-h-[calc(100vh-2rem)] flex-col">
                <div className="flex shrink-0 items-start justify-between gap-3 border-b border-outline-variant px-5 py-4">
                    <div>
                        <h2 id={titleId} className="text-title-lg">
                            {title}
                        </h2>
                        {description ? (
                            <p id={descriptionId} className="mt-0.5 text-body-sm text-on-surface-variant">
                                {description}
                            </p>
                        ) : null}
                    </div>
                    <button
                        type="button"
                        aria-label="Tutup dialog"
                        className="flex h-11 w-11 sm:h-10 sm:w-10 shrink-0 items-center justify-center rounded-button text-on-surface-variant transition duration-100 ease-state hover:bg-surface-container hover:text-on-surface focus-visible:ring-2 focus-visible:ring-focus-ring focus-visible:ring-offset-2 focus-visible:ring-offset-surface focus-visible:outline-none"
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
                            hasBody ? 'border-t border-outline-variant' : ''
                        )}
                    >
                        {footer}
                    </div>
                ) : null}
            </div>
        </dialog>
    );
}
