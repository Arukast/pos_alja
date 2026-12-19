import { useCallback, useSyncExternalStore } from 'react';

function getMatches(query: string): boolean {
    if (typeof window === 'undefined' || typeof window.matchMedia !== 'function') {
        return false;
    }

    return window.matchMedia(query).matches;
}

function subscribeToMediaQuery(query: string, onStoreChange: () => void): () => void {
    if (typeof window === 'undefined' || typeof window.matchMedia !== 'function') {
        return () => undefined;
    }

    const mediaQueryList = window.matchMedia(query);

    if (typeof mediaQueryList.addEventListener === 'function') {
        mediaQueryList.addEventListener('change', onStoreChange);

        return () => mediaQueryList.removeEventListener('change', onStoreChange);
    }

    if (typeof mediaQueryList.addListener === 'function') {
        mediaQueryList.addListener(onStoreChange);

        return () => mediaQueryList.removeListener(onStoreChange);
    }

    return () => undefined;
}

export function useMediaQuery(query: string): boolean {
    const subscribe = useCallback(
        (onStoreChange: () => void) => subscribeToMediaQuery(query, onStoreChange),
        [query]
    );
    const getSnapshot = useCallback(() => getMatches(query), [query]);

    return useSyncExternalStore(subscribe, getSnapshot, () => false);
}

export function useShellViewportWidth(): number {
    const is2xl = useMediaQuery('(min-width: 1440px)');
    const isXl = useMediaQuery('(min-width: 1280px)');
    const isMd = useMediaQuery('(min-width: 768px)');

    if (is2xl) {
        return 1600;
    }

    if (isXl) {
        return 1366;
    }

    if (isMd) {
        return 1024;
    }

    return 390;
}
