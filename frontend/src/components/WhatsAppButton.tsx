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
                'border-control-border bg-surface text-on-surface hover:bg-surface-container focus-visible:ring-focus-ring focus-visible:ring-offset-surface inline-flex h-10 coarse:min-h-11 items-center justify-center rounded-button border px-3 text-label-md font-semibold whitespace-nowrap transition duration-100 ease-state focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:outline-none',
                className
            )}
        >
            {label}
        </a>
    );
}
