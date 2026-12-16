import { X } from 'lucide-react';

import { cn } from '../../lib/cn';

export type ToastTone = 'success' | 'error' | 'info';

const bars: Record<ToastTone, string> = {
    success: 'bg-success',
    error: 'bg-error',
    info: 'bg-info',
};

export function Toast({
    message,
    tone = 'success',
    onClose,
}: {
    message: string;
    tone?: ToastTone;
    onClose?: () => void;
}) {
    return (
        <div
            role={tone === 'error' ? 'alert' : 'status'}
            className="fixed right-4 bottom-4 left-4 z-[60] sm:left-auto sm:max-w-sm"
        >
            <div className="relative flex items-start gap-3 overflow-hidden rounded-panel border border-outline bg-surface px-4 py-3 text-body-sm text-on-surface shadow-overlay">
                <span aria-hidden className={cn('absolute inset-y-0 left-0 w-[3px]', bars[tone])} />
                <p className="flex-1">{message}</p>
                {onClose ? (
                    <button
                        type="button"
                        aria-label="Tutup notifikasi"
                        className="-m-1.5 flex h-10 w-10 shrink-0 items-center justify-center rounded-button text-on-surface-variant transition duration-100 ease-state hover:bg-surface-container hover:text-on-surface focus-visible:ring-2 focus-visible:ring-focus-ring focus-visible:ring-offset-2 focus-visible:ring-offset-surface focus-visible:outline-none"
                        onClick={onClose}
                    >
                        <X className="h-4 w-4" aria-hidden="true" />
                    </button>
                ) : null}
            </div>
        </div>
    );
}
