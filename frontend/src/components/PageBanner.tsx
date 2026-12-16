import { useAuth } from '../auth/useAuth';
import { cn } from '../lib/cn';

export type RoleTone = 'owner' | 'manager' | 'cashier' | 'designer' | 'production' | 'neutral';

// Literal class strings only: Tailwind cannot see interpolated classes.
const opsTone = 'border-info/20 bg-info-container text-on-info-container';

const toneClasses: Record<RoleTone, string> = {
    owner: 'border-primary/20 bg-primary-container text-on-primary-container',
    manager: opsTone,
    cashier: opsTone,
    designer: 'border-secondary/20 bg-secondary-container text-on-secondary-container',
    production: opsTone,
    neutral: 'border-outline-variant bg-surface-container text-on-surface-variant',
};

// Description sits on the tinted container, so it must use that container's
// on-* text token (not on-surface-variant) to stay above WCAG AA in both themes.
const descriptionToneClasses: Record<RoleTone, string> = {
    owner: 'text-on-primary-container',
    manager: 'text-on-info-container',
    cashier: 'text-on-info-container',
    designer: 'text-on-secondary-container',
    production: 'text-on-info-container',
    neutral: 'text-on-surface-variant',
};

function toneForRole(role: string | undefined): RoleTone {
    switch (role) {
        case 'owner':
        case 'manager':
        case 'cashier':
        case 'designer':
        case 'production':
            return role;
        default:
            return 'neutral';
    }
}

export function PageBanner({
    eyebrow = 'Ruang Kerja',
    title,
    description,
    tone,
}: {
    eyebrow?: string;
    title: string;
    description?: string;
    tone?: RoleTone;
}) {
    const { user } = useAuth();
    const resolvedTone = tone ?? toneForRole(user?.role);

    return (
        <header
            className={cn(
                'rounded-panel border px-5 py-5 sm:px-6',
                toneClasses[resolvedTone],
            )}
        >
            <div className="flex items-start gap-3">
                <div className="flex gap-1 pt-1">
                    <span aria-hidden="true" className="bg-brand-reference-cyan h-2 w-2 rounded-[1.5px]" />
                    <span aria-hidden="true" className="bg-brand-reference-magenta h-2 w-2 rounded-[1.5px]" />
                    <span aria-hidden="true" className="bg-brand-reference-yellow h-2 w-2 rounded-[1.5px]" />
                    <span aria-hidden="true" className="bg-brand-reference-ink h-2 w-2 rounded-[1.5px]" />
                </div>
                <div className="min-w-0">
                    <p className="text-label-sm uppercase">{eyebrow}</p>
                    <h1 className="text-headline-lg text-on-surface mt-1">
                        {title}
                    </h1>
                    {description ? (
                        <p
                            className={cn(
                                'text-body-md',
                                descriptionToneClasses[resolvedTone],
                                'mt-1 max-w-3xl',
                            )}
                        >
                            {description}
                        </p>
                    ) : null}
                </div>
            </div>
        </header>
    );
}
