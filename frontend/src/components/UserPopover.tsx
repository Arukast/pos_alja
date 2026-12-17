import { LogOut, UserRound } from 'lucide-react';
import { useState } from 'react';
import { Link, useNavigate } from 'react-router';

import { useAuth } from '../auth/useAuth';
import { cn } from '../lib/cn';
import { roleLabel } from '../lib/labels';

export function UserPopover({
    compact = false,
    onNavigate,
}: {
    compact?: boolean;
    onNavigate?: () => void;
}) {
    const { user, logout } = useAuth();
    const navigate = useNavigate();
    const [open, setOpen] = useState(false);

    if (!user) {
        return null;
    }

    const initials =
        user.name
            .split(' ')
            .filter(Boolean)
            .slice(0, 2)
            .map((part) => part.charAt(0).toUpperCase())
            .join('') || 'U';

    const handleLogout = async () => {
        await logout();
        onNavigate?.();
        navigate('/login', { replace: true });
    };

    return (
        <div className="relative">
            {open ? (
                <div className="border-outline bg-surface shadow-overlay absolute bottom-full left-0 z-30 mb-2 w-52 rounded-panel border p-1.5">
                    <p className="text-on-surface-variant truncate px-2 py-1 text-body-sm">
                        Masuk sebagai {user.username}
                    </p>
                    <Link
                        to="/profile"
                        onClick={() => {
                            setOpen(false);
                            onNavigate?.();
                        }}
                        className="text-on-surface hover:bg-surface-container focus-visible:ring-focus-ring flex min-h-10 items-center gap-2 rounded-button px-2 text-body-md transition duration-100 ease-state coarse:min-h-11 focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:ring-offset-surface focus-visible:outline-none"
                    >
                        <UserRound className="h-4 w-4" />
                        Profil & Pengaturan
                    </Link>
                    <button
                        type="button"
                        onClick={() => void handleLogout()}
                        className="text-error hover:bg-error-container focus-visible:ring-focus-ring flex min-h-10 w-full items-center gap-2 rounded-button px-2 text-left text-body-md transition duration-100 ease-state coarse:min-h-11 focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:ring-offset-surface focus-visible:outline-none"
                    >
                        <LogOut className="h-4 w-4" />
                        Keluar
                    </button>
                </div>
            ) : null}
            <button
                type="button"
                onClick={() => setOpen((value) => !value)}
                className={cn(
                    'text-on-surface-variant hover:bg-surface-container hover:text-on-surface flex min-h-10 w-full items-center gap-2 rounded-button px-1.5 py-1.5 text-left transition duration-100 ease-state coarse:min-h-11 focus-visible:ring-2 focus-visible:ring-focus-ring focus-visible:ring-offset-2 focus-visible:ring-offset-surface focus-visible:outline-none',
                    compact && 'justify-center'
                )}
                aria-expanded={open}
                aria-label="Buka menu akun"
            >
                <span className="bg-primary-container text-on-primary-container flex h-8 w-8 shrink-0 items-center justify-center rounded-pill text-xs font-bold">
                    {initials}
                </span>
                {compact ? null : (
                    <span className="min-w-0">
                        <span className="text-on-surface block truncate text-body-md font-semibold">
                            {user.name}
                        </span>
                        <span className="text-on-surface-variant block truncate text-body-sm">
                            {roleLabel(user.role)}
                        </span>
                    </span>
                )}
            </button>
        </div>
    );
}
