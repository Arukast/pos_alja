import { X } from 'lucide-react';
import { useEffect } from 'react';
import { NavLink } from 'react-router';

import { ThemeToggle } from './ThemeToggle';
import { UserPopover } from './UserPopover';
import { useAuth } from '../auth/useAuth';
import { cn } from '../lib/cn';
import { roleLinks } from './navigation/roleLinks';
import { shouldCloseMobileDrawerOnEscape } from './shortcuts/shortcuts';

export function MobileDrawer({ open, onClose }: { open: boolean; onClose: () => void }) {
    const { user } = useAuth();

    useEffect(() => {
        if (!open) {
            return;
        }

        const handleKeyDown = (event: KeyboardEvent) => {
            if (event.key === 'Escape' && shouldCloseMobileDrawerOnEscape(document)) {
                onClose();
            }
        };

        document.addEventListener('keydown', handleKeyDown);

        return () => document.removeEventListener('keydown', handleKeyDown);
    }, [open, onClose]);

    if (!open || !user) {
        return null;
    }

    const groups = roleLinks[user.role] ?? [];

    return (
        <div className="drawer-scrim fixed inset-0 z-40 md:hidden">
            <button
                type="button"
                aria-label="Tutup navigasi"
                className="bg-scrim absolute inset-0"
                onClick={onClose}
            />
            <aside className="border-outline-variant bg-surface shadow-overlay absolute inset-y-0 left-0 flex w-[280px] max-w-[85vw] flex-col border-r">
                <div className="flex h-16 shrink-0 items-center justify-between px-4">
                    <div className="flex min-w-0 items-center gap-2.5">
                        <img src="/images/logo-alja-mark-96.png" alt="" className="h-8 w-8 shrink-0" />
                        <p className="text-title-md truncate">Alja POS</p>
                    </div>
                    <button
                        type="button"
                        aria-label="Tutup navigasi"
                        className="text-on-surface-variant hover:bg-surface-container hover:text-on-surface inline-flex h-11 w-11 items-center justify-center rounded-button transition duration-100 ease-state coarse:h-12 coarse:w-12 focus-visible:ring-2 focus-visible:ring-focus-ring focus-visible:ring-offset-2 focus-visible:ring-offset-surface focus-visible:outline-none"
                        onClick={onClose}
                    >
                        <X className="h-5 w-5" />
                    </button>
                </div>

                <nav className="min-h-0 flex-1 space-y-5 overflow-y-auto px-2 py-3">
                    {groups.map((group) => (
                        <div key={group.label}>
                            <p className="text-on-surface-variant px-2 pb-1 text-label-sm uppercase">
                                {group.label}
                            </p>
                            <ul className="space-y-1">
                                {group.links.map((link) => {
                                    const Icon = link.icon;

                                    return (
                                        <li key={link.to}>
                                            <NavLink
                                                to={link.to}
                                                end={link.end}
                                                onClick={onClose}
                                                className={({ isActive }) =>
                                                    cn(
                                                        'rounded-button relative flex h-10 items-center gap-3 px-2.5 text-body-md font-medium transition duration-100 ease-state coarse:min-h-11 focus-visible:ring-2 focus-visible:ring-focus-ring focus-visible:ring-offset-2 focus-visible:ring-offset-surface focus-visible:outline-none',
                                                        isActive
                                                            ? "bg-primary text-on-primary before:absolute before:top-1/2 before:left-0 before:h-5 before:w-[3px] before:-translate-y-1/2 before:rounded-full before:bg-white before:content-['']"
                                                            : 'text-on-surface-variant hover:bg-surface-container hover:text-on-surface'
                                                    )
                                                }
                                            >
                                                <Icon className="h-4 w-4 shrink-0" aria-hidden="true" />
                                                <span>{link.label}</span>
                                            </NavLink>
                                        </li>
                                    );
                                })}
                            </ul>
                        </div>
                    ))}
                </nav>

                <div className="border-outline-variant flex shrink-0 flex-col gap-1 border-t p-2">
                    <UserPopover onNavigate={onClose} />
                    <ThemeToggle />
                </div>
            </aside>
        </div>
    );
}
