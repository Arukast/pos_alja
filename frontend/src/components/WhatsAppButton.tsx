import { MessageCircle } from 'lucide-react';

import { cn } from '../lib/cn';
import { buildWhatsAppUrl } from '../lib/whatsapp';
import type { RowAction } from './ui/RowActions';

/**
 * Descriptor factory for table cells: reuses the same URL builder as the
 * standalone WhatsAppButton and returns a link RowAction with external
 * target/rel semantics (null when no valid phone maps to a URL).
 */
export function whatsAppRowAction({
    phone,
    message,
    label = 'WhatsApp',
    ariaLabel,
    key,
}: {
    phone: string | null | undefined;
    message: string;
    label?: string;
    ariaLabel?: string;
    key?: string;
}): RowAction | null {
    const url = buildWhatsAppUrl(phone, message);

    if (url === null) {
        return null;
    }

    return {
        key: key ?? 'whatsapp',
        label,
        ariaLabel,
        icon: MessageCircle,
        href: url,
        external: true,
    };
}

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
