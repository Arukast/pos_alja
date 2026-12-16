import { cn } from '../lib/cn';
import { buildWhatsAppUrl } from '../lib/whatsapp';

export interface WhatsAppButtonProps {
    phone: string | null | undefined;
    message: string;
    label?: string;
    className?: string;
}

export function WhatsAppButton({
    phone,
    message,
    label = 'WhatsApp',
    className,
}: WhatsAppButtonProps) {
    const url = buildWhatsAppUrl(phone, message);

    if (url === null) {
        return null;
    }

    return (
        <a
            href={url}
            target="_blank"
            rel="noopener noreferrer"
            className={cn(
                'border-light-muted bg-light-surface text-light-text hover:bg-light-surface-2 focus-visible:ring-brand-fill focus-visible:ring-offset-light-bg dark:bg-surface-600 dark:hover:bg-surface-500 dark:focus-visible:ring-offset-surface-900 inline-flex h-8 items-center justify-center rounded-xl border px-3 text-xs font-semibold whitespace-nowrap transition focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:outline-none dark:text-gray-100',
                className
            )}
        >
            {label}
        </a>
    );
}
