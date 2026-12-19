export type RoleTone = 'owner' | 'manager' | 'cashier' | 'designer' | 'production' | 'neutral';

export function PageBanner({
    title,
    description,
}: {
    /** @deprecated Kept for call-site compatibility; no longer rendered in the compact header. */
    eyebrow?: string;
    title: string;
    description?: string;
    /** @deprecated Kept for call-site compatibility; header renders unboxed on the page canvas. */
    tone?: RoleTone;
}) {
    return (
        <header className="min-w-0">
            <h1 className="text-headline-md text-on-surface">{title}</h1>
            {description ? (
                <p className="text-body-md text-on-surface-variant mt-1 max-w-3xl">
                    {description}
                </p>
            ) : null}
        </header>
    );
}
