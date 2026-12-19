import { createContext, useContext, type ReactNode } from 'react';

export interface ShellContextValue {
    rightDrawerOpen: boolean;
    setRightDrawerOpen: (open: boolean) => void;
}

const ShellContext = createContext<ShellContextValue | null>(null);

export function ShellProvider({
    value,
    children,
}: {
    value: ShellContextValue;
    children: ReactNode;
}): React.JSX.Element {
    return <ShellContext.Provider value={value}>{children}</ShellContext.Provider>;
}

export function useShell(): ShellContextValue {
    const context = useContext(ShellContext);

    if (!context) {
        throw new Error('useShell must be used within AppShell (ShellProvider)');
    }

    return context;
}
