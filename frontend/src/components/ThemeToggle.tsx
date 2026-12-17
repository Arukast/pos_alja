import { Moon, Sun } from 'lucide-react';
import { useEffect, useState } from 'react';

import { cn } from '../lib/cn';

function isDarkTheme(): boolean {
    if (typeof document === 'undefined') {
        return false;
    }

    return document.documentElement.classList.contains('dark');
}

function applyTheme(nextDark: boolean): void {
    if (typeof document !== 'undefined') {
        document.documentElement.classList.toggle('dark', nextDark);
    }

    localStorage.setItem('theme', nextDark ? 'dark' : 'light');
}

const optionClassName =
    'inline-flex h-10 items-center justify-center gap-2 rounded-button px-4 text-body-md font-semibold transition duration-100 ease-state coarse:min-h-11 focus-visible:ring-2 focus-visible:ring-focus-ring focus-visible:ring-offset-2 focus-visible:ring-offset-surface focus-visible:outline-none';

export function ThemeToggle() {
    const [dark, setDark] = useState(isDarkTheme);

    useEffect(() => {
        applyTheme(dark);
    }, [dark]);

    const selectLight = () => {
        setDark(false);
        applyTheme(false);
    };

    const selectDark = () => {
        setDark(true);
        applyTheme(true);
    };

    return (
        <div role="group" aria-label="Tampilan" className="flex flex-wrap gap-2">
            <button
                type="button"
                aria-pressed={!dark}
                title="Mode Terang"
                onClick={selectLight}
                className={cn(
                    optionClassName,
                    !dark
                        ? 'bg-primary text-on-primary hover:bg-primary-hover'
                        : 'border-control-border bg-surface text-on-surface-variant hover:bg-surface-container hover:text-on-surface border'
                )}
            >
                <Sun className="h-4 w-4" aria-hidden="true" />
                <span>Terang</span>
            </button>
            <button
                type="button"
                aria-pressed={dark}
                title="Mode Gelap"
                onClick={selectDark}
                className={cn(
                    optionClassName,
                    dark
                        ? 'bg-primary text-on-primary hover:bg-primary-hover'
                        : 'border-control-border bg-surface text-on-surface-variant hover:bg-surface-container hover:text-on-surface border'
                )}
            >
                <Moon className="h-4 w-4" aria-hidden="true" />
                <span>Gelap</span>
            </button>
        </div>
    );
}
