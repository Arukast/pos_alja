import { cn } from '../../lib/cn';

/** Format an area in m² with id-ID grouping; missing/non-numeric values show '-'. */
export function formatArea(value: string | number | null): string {
    if (value === null || (typeof value === 'string' && value.trim() === '')) {
        return '-';
    }

    const numeric = typeof value === 'string' ? Number(value) : value;

    if (!Number.isFinite(numeric)) {
        return '-';
    }

    return `${new Intl.NumberFormat('id-ID', { maximumFractionDigits: 3 }).format(numeric)} m²`;
}

/**
 * Read-only area badge. `server` is the authoritative quote area; `local` is
 * only a geometric preview from the current dimensions and is marked as such.
 */
export function AreaBadge({
    value,
    source,
    className,
}: {
    value: string | number | null;
    source: 'server' | 'local';
    className?: string;
}) {
    const text = formatArea(value);

    return (
        <output
            data-area-source={source}
            aria-label={source === 'server' ? `Luas area: ${text}` : `Luas area (perkiraan lokal): ${text}`}
            title={source === 'local' ? 'Pratinjau luas lokal' : undefined}
            className={cn(
                'inline-flex items-center rounded-control border px-2.5 py-1 font-mono text-mono-md tabular-nums',
                source === 'server'
                    ? 'border-outline-variant bg-surface-container text-on-surface'
                    : 'border-dashed border-outline bg-surface text-on-surface-variant',
                className
            )}
        >
            {text}
        </output>
    );
}
