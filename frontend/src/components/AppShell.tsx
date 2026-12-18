import { Menu } from 'lucide-react';
import { useMemo, useState } from 'react';
import { Outlet } from 'react-router';

import { MobileDrawer } from './MobileDrawer';
import { GlobalShortcuts } from './shortcuts/GlobalShortcuts';
import { Sidebar } from './Sidebar';
import { resolveSidebarState } from './shell/layout';
import { ShellProvider, type ShellContextValue } from './shell/ShellContext';
import { useOrderUpdates } from '../hooks/useOrderUpdates';
import { useShellViewportWidth } from '../hooks/useMediaQuery';

function readStoredCollapsed(): boolean | null {
    try {
        const value = localStorage.getItem('sidebarCollapsed');

        if (value === 'true') {
            return true;
        }

        if (value === 'false') {
            return false;
        }

        return null;
    } catch {
        return null;
    }
}

export function AppShell() {
    useOrderUpdates();

    const viewportWidth = useShellViewportWidth();
    const [storedCollapsed, setStoredCollapsed] = useState<boolean | null>(readStoredCollapsed);
    const [mobileOpen, setMobileOpen] = useState(false);
    const [rightDrawerOpen, setRightDrawerOpen] = useState(false);

    const sidebarState = resolveSidebarState({
        viewportWidth,
        storedCollapsed,
        rightDrawerOpen,
    });
    const canToggle = sidebarState.canToggle;

    const isMdOrUp = viewportWidth >= 768;
    const [prevIsMdOrUp, setPrevIsMdOrUp] = useState(isMdOrUp);

    if (prevIsMdOrUp !== isMdOrUp) {
        setPrevIsMdOrUp(isMdOrUp);

        if (isMdOrUp) {
            setMobileOpen(false);
        }
    }

    const shellValue = useMemo<ShellContextValue>(
        () => ({ rightDrawerOpen, setRightDrawerOpen }),
        [rightDrawerOpen]
    );

    const handleToggleCollapsed = () => {
        if (!canToggle) {
            return;
        }

        const next = !sidebarState.collapsed;
        setStoredCollapsed(next);

        try {
            localStorage.setItem('sidebarCollapsed', String(next));
        } catch {
            // Persistence is best-effort; the in-memory state above still applies.
        }
    };

    return (
        <div className="bg-surface-dim text-on-surface font-sans flex h-screen flex-col overflow-hidden">
            <div className="brand-stripe-bar shrink-0" aria-hidden="true" />

            <ShellProvider value={shellValue}>
                <div className="flex min-h-0 flex-1">
                    <Sidebar
                        collapsed={sidebarState.collapsed}
                        canToggle={canToggle}
                        onToggleCollapsed={handleToggleCollapsed}
                    />

                    <div className="flex min-w-0 flex-1 flex-col">
                        <header className="topbar border-outline-variant flex h-14 shrink-0 items-center justify-between border-b px-4 md:hidden">
                            <button
                                type="button"
                                aria-label="Buka navigasi"
                                className="text-on-surface-variant hover:bg-surface-container hover:text-on-surface inline-flex h-10 w-10 items-center justify-center rounded-button transition duration-100 ease-state coarse:min-h-11 coarse:min-w-11 focus-visible:ring-2 focus-visible:ring-focus-ring focus-visible:ring-offset-2 focus-visible:ring-offset-surface focus-visible:outline-none"
                                onClick={() => setMobileOpen(true)}
                            >
                                <Menu className="h-5 w-5" />
                            </button>
                            <div className="flex min-w-0 items-center gap-2">
                                <img
                                    src="/images/logo-alja-mark-96.png"
                                    alt=""
                                    className="h-7 w-7 shrink-0"
                                />
                                <span className="text-title-md">Alja POS</span>
                            </div>
                            <span aria-hidden="true" className="h-10 w-10 shrink-0" />
                        </header>

                        <main className="min-h-0 flex-1 overflow-y-auto">
                            <div className="mx-auto w-full max-w-[1600px] p-5 2xl:p-6">
                                <Outlet />
                            </div>
                        </main>
                    </div>
                </div>

                <MobileDrawer open={mobileOpen} onClose={() => setMobileOpen(false)} />
                <GlobalShortcuts />
            </ShellProvider>
        </div>
    );
}
