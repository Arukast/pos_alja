import { Moon, Sun } from 'lucide-react';
import { useEffect, useState } from 'react';

function isDarkTheme(): boolean {
    if (typeof document === 'undefined') {
        return false;
    }

    return document.documentElement.classList.contains('dark');
}

export function ThemeToggle({ compact = false }: { compact?: boolean }) {
    const [dark, setDark] = useState(isDarkTheme);

    useEffect(() => {
        document.documentElement.classList.toggle('dark', dark);
        localStorage.setItem('theme', dark ? 'dark' : 'light');
    }, [dark]);

    return (
        <button
            type="button"
            aria-label={dark ? 'Ganti ke mode terang' : 'Ganti ke mode gelap'}
            aria-pressed={dark}
            title={dark ? 'Mode Terang' : 'Mode Gelap'}
            onClick={() => setDark((value) => !value)}
            className="text-on-surface-variant hover:bg-surface-container hover:text-on-surface inline-flex min-h-10 min-w-10 items-center justify-center gap-2 rounded-button px-2.5 text-body-md transition duration-100 ease-state coarse:min-h-11 coarse:min-w-11 focus-visible:ring-2 focus-visible:ring-focus-ring focus-visible:ring-offset-2 focus-visible:ring-offset-surface focus-visible:outline-none"
        >
            {dark ? <Sun className="h-4 w-4" /> : <Moon className="h-4 w-4" />}
            {compact ? null : <span>{dark ? 'Terang' : 'Gelap'}</span>}
        </button>
    );
}
