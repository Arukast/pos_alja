import { ChevronLeft, ChevronRight } from 'lucide-react';
import { NavLink } from 'react-router';

import { ThemeToggle } from './ThemeToggle';
import { UserPopover } from './UserPopover';
import { useAuth } from '../auth/useAuth';
import { cn } from '../lib/cn';
import { roleLinks } from './navigation/roleLinks';

export function Sidebar({
    collapsed,
    canToggle,
    onToggleCollapsed,
}: {
    collapsed: boolean;
    canToggle: boolean;
    onToggleCollapsed: () => void;
}) {
    const { user } = useAuth();

    if (!user) {
        return null;
    }

    const groups = roleLinks[user.role] ?? [];

    return (
        <aside
            className={cn(
                'sidebar border-outline-variant bg-surface relative z-20 hidden shrink-0 flex-col border-r md:flex',
                collapsed ? 'w-16' : 'w-60'
            )}
        >
            <div className="flex h-16 shrink-0 items-center gap-3 px-4">
                <img
                    src="/images/logo-alja-mark-96.png"
                    alt={collapsed ? 'Alja POS' : ''}
                    className="h-8 w-8 shrink-0"
                />
                {!collapsed ? (
                    <div className="min-w-0">
                        <p className="text-title-md truncate">Alja POS</p>
                        {user.branch?.name ? (
                            <p className="text-on-surface-variant truncate text-body-sm">
                                {user.branch.name}
                            </p>
                        ) : null}
                    </div>
                ) : null}
            </div>

            <nav className="min-h-0 flex-1 space-y-5 overflow-y-auto px-2 pt-16 pb-3">
                {groups.map((group) => (
                    <div key={group.label}>
                        {!collapsed ? (
                            <p className="text-on-surface-variant px-2 pb-1 text-label-sm uppercase">
                                {group.label}
                            </p>
                        ) : null}
                        <ul className="space-y-1">
                            {group.links.map((link) => {
                                const Icon = link.icon;

                                return (
                                    <li key={link.to}>
                                        <NavLink
                                            to={link.to}
                                            end={link.end}
                                            title={collapsed ? link.label : undefined}
                                            className={({ isActive }) =>
                                                cn(
                                                    'rounded-button relative flex h-10 items-center gap-3 px-2.5 text-body-md font-medium transition duration-100 ease-state coarse:min-h-11 focus-visible:ring-2 focus-visible:ring-focus-ring focus-visible:ring-offset-2 focus-visible:ring-offset-surface focus-visible:outline-none',
                                                    isActive
                                                        ? "bg-primary text-on-primary before:absolute before:top-1/2 before:left-0 before:h-5 before:w-[3px] before:-translate-y-1/2 before:rounded-full before:bg-white before:content-['']"
                                                        : 'text-on-surface-variant hover:bg-surface-container hover:text-on-surface',
                                                    collapsed && 'justify-center px-2'
                                                )
                                            }
                                        >
                                            <Icon className="h-4 w-4 shrink-0" aria-hidden="true" />
                                            {!collapsed ? <span>{link.label}</span> : null}
                                        </NavLink>
                                    </li>
                                );
                            })}
                        </ul>
                    </div>
                ))}
            </nav>

            <div className="border-outline-variant flex shrink-0 flex-col gap-1 border-t p-2">
                <UserPopover compact={collapsed} />
                <ThemeToggle compact={collapsed} />
            </div>

            <button
                type="button"
                onClick={onToggleCollapsed}
                disabled={!canToggle}
                aria-label={collapsed ? 'Perluas bilah sisi' : 'Sempitkan bilah sisi'}
                className="border-outline-variant bg-surface text-on-surface-variant hover:text-primary absolute top-20 -right-3 hidden h-10 w-10 items-center justify-center rounded-pill border transition duration-100 ease-state md:flex coarse:min-h-11 coarse:min-w-11 focus-visible:ring-2 focus-visible:ring-focus-ring focus-visible:ring-offset-2 focus-visible:ring-offset-surface focus-visible:outline-none disabled:cursor-not-allowed disabled:border-disabled-border disabled:bg-disabled-surface disabled:text-disabled-text disabled:hover:text-disabled-text 2xl:hidden"
            >
                {collapsed ? (
                    <ChevronRight className="h-3.5 w-3.5" />
                ) : (
                    <ChevronLeft className="h-3.5 w-3.5" />
                )}
            </button>
        </aside>
    );
}
