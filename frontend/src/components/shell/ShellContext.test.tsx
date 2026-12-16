import { act, type ComponentType } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';

import {
    clickElement,
    fireEvent,
    installMiniDom,
    type MiniDom,
    type MiniElement,
    type MiniNode,
} from '../../test/miniDom';

const state = vi.hoisted(() => ({
    outlet: null as null | ComponentType,
}));

vi.mock('react-router', () => ({
    Link: ({
        to,
        className,
        onClick,
        children,
    }: {
        to: string;
        className?: string;
        onClick?: () => void;
        children?: unknown;
    }) => (
        <a href={to} className={className} onClick={onClick}>
            {children as never}
        </a>
    ),
    NavLink: ({
        to,
        className,
        onClick,
        title,
        children,
    }: {
        to: string;
        className?: string | ((props: { isActive: boolean }) => string);
        onClick?: () => void;
        title?: string;
        children?: unknown;
    }) => (
        <a
            href={to}
            title={title}
            className={typeof className === 'function' ? className({ isActive: false }) : className}
            onClick={onClick}
        >
            {children as never}
        </a>
    ),
    Outlet: () => {
        const Harness = state.outlet;

        return Harness ? <Harness /> : <div data-outlet="true" />;
    },
    useNavigate: () => () => undefined,
    useLocation: () => ({ pathname: '/' }),
}));

vi.mock('../../auth/useAuth', () => ({
    useAuth: () => ({
        user: {
            id: 'u1',
            name: 'Pemilik',
            username: 'owner',
            email: null,
            role: 'owner',
            phone: null,
            address: null,
            branch: { id: 'b1', name: 'Cabang Satu', code: null },
            must_change_password: false,
        },
        loading: false,
        login: async () => undefined,
        logout: async () => undefined,
        refresh: async () => undefined,
    }),
}));

vi.mock('../../hooks/useOrderUpdates', () => ({
    useOrderUpdates: () => undefined,
}));

import type { Root } from 'react-dom/client';

import { AppShell } from '../AppShell';
import { useShell } from './ShellContext';

function DrawerHarness() {
    const { rightDrawerOpen, setRightDrawerOpen } = useShell();

    return (
        <button type="button" onClick={() => setRightDrawerOpen(!rightDrawerOpen)}>
            toggle-right-drawer
        </button>
    );
}

state.outlet = DrawerHarness;

class FakeMediaQueryList {
    public listeners = new Set<(event: { matches: boolean }) => void>();
    public readonly query: string;
    private readonly getWidth: () => number;

    public constructor(query: string, getWidth: () => number) {
        this.query = query;
        this.getWidth = getWidth;
    }

    public get matches(): boolean {
        const match = /min-width:\s*(\d+)px/.exec(this.query);

        return match ? this.getWidth() >= Number(match[1]) : false;
    }

    public addEventListener(type: string, listener: (event: { matches: boolean }) => void): void {
        if (type === 'change') {
            this.listeners.add(listener);
        }
    }

    public removeEventListener(
        type: string,
        listener: (event: { matches: boolean }) => void
    ): void {
        if (type === 'change') {
            this.listeners.delete(listener);
        }
    }

    public addListener(listener: (event: { matches: boolean }) => void): void {
        this.listeners.add(listener);
    }

    public removeListener(listener: (event: { matches: boolean }) => void): void {
        this.listeners.delete(listener);
    }

    public dispatch(): void {
        for (const listener of this.listeners) {
            listener({ matches: this.matches });
        }
    }
}

class MemoryStorage {
    private readonly items = new Map<string, string>();

    public getItem(key: string): string | null {
        return this.items.get(key) ?? null;
    }

    public setItem(key: string, value: string): void {
        this.items.set(key, String(value));
    }

    public removeItem(key: string): void {
        this.items.delete(key);
    }

    public clear(): void {
        this.items.clear();
    }
}

describe('ShellContext and AppShell sidebar state', () => {
    let dom: MiniDom;
    let container: MiniElement;
    let root: Root;
    let createRootFn: typeof import('react-dom/client').createRoot;
    let storage: MemoryStorage;
    let viewportWidth: number;
    let mediaQueryLists: Map<string, FakeMediaQueryList>;

    beforeAll(async () => {
        dom = installMiniDom();
        const reactDomClient = await import('react-dom/client');
        createRootFn = reactDomClient.createRoot;
    });

    beforeEach(() => {
        storage = new MemoryStorage();
        viewportWidth = 1366;
        mediaQueryLists = new Map();

        const globals = globalThis as unknown as Record<string, unknown>;
        globals.localStorage = storage;
        (dom.window as unknown as Record<string, unknown>).localStorage = storage;

        const matchMedia = (query: string): FakeMediaQueryList => {
            const existing = mediaQueryLists.get(query);

            if (existing) {
                return existing;
            }

            const created = new FakeMediaQueryList(query, () => viewportWidth);
            mediaQueryLists.set(query, created);

            return created;
        };

        globals.matchMedia = matchMedia;
        (dom.window as unknown as Record<string, unknown>).matchMedia = matchMedia;

        container = dom.createContainer();
        root = createRootFn(container as unknown as Element);
    });

    afterEach(async () => {
        await act(async () => {
            root.unmount();
        });
        container.remove();
    });

    function collectElements(node: MiniNode, found: MiniElement[] = []): MiniElement[] {
        for (const child of node.childNodes) {
            if ('className' in child) {
                found.push(child as MiniElement);
            }
            collectElements(child, found);
        }

        return found;
    }

    function findButton(predicate: (element: MiniElement) => boolean): MiniElement {
        const button = collectElements(container).find(
            (element) => element.localName === 'button' && predicate(element)
        );

        if (!button) {
            throw new Error('button not found');
        }

        return button;
    }

    function sidebarAside(): MiniElement {
        const aside = collectElements(container).find(
            (element) => element.localName === 'aside'
        );

        if (!aside) {
            throw new Error('sidebar aside not found');
        }

        return aside;
    }

    async function renderShell(): Promise<void> {
        await act(async () => {
            root.render(<AppShell />);
        });
    }

    async function setWidth(width: number): Promise<void> {
        viewportWidth = width;

        await act(async () => {
            for (const list of mediaQueryLists.values()) {
                list.dispatch();
            }
        });
    }

    async function click(button: MiniElement): Promise<void> {
        await act(async () => {
            clickElement(button);
        });
    }

    it('mounts global shortcuts that focus a registered search field on "/"', async () => {
        await renderShell();

        const input = dom.document.createElement('input');
        input.setAttribute('data-shortcut-search', 'true');
        dom.document.body.appendChild(input);

        try {
            await act(async () => {
                fireEvent(dom.document.body, 'keydown', { key: '/' });
            });

            expect(dom.document.activeElement).toBe(input);
        } finally {
            input.remove();
            dom.document.activeElement = dom.document.body;
        }
    });

    it('throws a clear error when useShell is used outside AppShell', () => {
        const spy = vi.spyOn(console, 'error').mockImplementation(() => undefined);

        try {
            expect(() => renderToStaticMarkup(<DrawerHarness />)).toThrow(/AppShell/);
        } finally {
            spy.mockRestore();
        }
    });

    it('forces the rail at 1366 while a right drawer is open without writing localStorage, then restores', async () => {
        await renderShell();

        expect(sidebarAside().className).toContain('w-60');
        expect(sidebarAside().className).not.toContain('w-16');

        await click(findButton((el) => el.textContent.includes('toggle-right-drawer')));

        expect(sidebarAside().className).toContain('w-16');
        expect(sidebarAside().className).not.toContain('w-60');
        expect(storage.getItem('sidebarCollapsed')).toBeNull();

        const toggle = findButton(
            (el) => el.getAttribute('aria-label') === 'Perluas bilah sisi'
        );
        expect(toggle.disabled).toBe(true);

        await click(findButton((el) => el.textContent.includes('toggle-right-drawer')));

        expect(sidebarAside().className).toContain('w-60');
        expect(storage.getItem('sidebarCollapsed')).toBeNull();
    });

    it('persists the xl toggle to localStorage sidebarCollapsed', async () => {
        await renderShell();

        await click(
            findButton((el) => el.getAttribute('aria-label') === 'Sempitkan bilah sisi')
        );

        expect(sidebarAside().className).toContain('w-16');
        expect(storage.getItem('sidebarCollapsed')).toBe('true');

        await click(findButton((el) => el.getAttribute('aria-label') === 'Perluas bilah sisi'));

        expect(sidebarAside().className).toContain('w-60');
        expect(storage.getItem('sidebarCollapsed')).toBe('false');
    });

    it('clears the sidebar toggle circle above the first nav item', async () => {
        await renderShell();

        const nav = collectElements(container).find((element) => element.localName === 'nav');
        expect(nav?.className).toContain('pt-16');
    });

    it('uses transient tablet expansion in the md band without overwriting the stored preference', async () => {
        storage.setItem('sidebarCollapsed', 'true');
        viewportWidth = 1024;

        await renderShell();

        expect(sidebarAside().className).toContain('hidden');
        expect(sidebarAside().className).toContain('md:flex');
        expect(sidebarAside().className).toContain('w-16');

        await click(findButton((el) => el.getAttribute('aria-label') === 'Perluas bilah sisi'));

        expect(sidebarAside().className).toContain('w-60');
        expect(storage.getItem('sidebarCollapsed')).toBe('true');

        await click(findButton((el) => el.textContent.includes('toggle-right-drawer')));

        expect(sidebarAside().className).toContain('w-16');
        expect(storage.getItem('sidebarCollapsed')).toBe('true');

        await click(findButton((el) => el.textContent.includes('toggle-right-drawer')));

        expect(sidebarAside().className).toContain('w-60');
    });

    it('forces expanded at 2xl regardless of the stored preference and hides the toggle', async () => {
        storage.setItem('sidebarCollapsed', 'true');
        viewportWidth = 1600;

        await renderShell();

        expect(sidebarAside().className).toContain('w-60');

        const toggle = findButton(
            (el) =>
                el.getAttribute('aria-label') === 'Sempitkan bilah sisi' ||
                el.getAttribute('aria-label') === 'Perluas bilah sisi'
        );
        expect(toggle.className).toContain('2xl:hidden');

        await click(findButton((el) => el.textContent.includes('toggle-right-drawer')));

        expect(sidebarAside().className).toContain('w-60');
        expect(storage.getItem('sidebarCollapsed')).toBe('true');
    });

    it('opens the mobile drawer below md and closes it when crossing to md', async () => {
        viewportWidth = 390;

        await renderShell();

        expect(sidebarAside().className).toContain('hidden');
        expect(sidebarAside().className).toContain('md:flex');

        const topbar = collectElements(container).find(
            (element) =>
                element.localName === 'header' && element.className.includes('md:hidden')
        );

        expect(topbar).toBeDefined();
        expect(topbar?.className).toContain('h-14');
        expect(topbar?.className).toContain('border-outline-variant');

        await click(findButton((el) => el.getAttribute('aria-label') === 'Buka navigasi'));

        const asides = collectElements(container).filter(
            (element) => element.localName === 'aside'
        );
        expect(asides).toHaveLength(2);
        expect(
            collectElements(container).filter(
                (element) =>
                    element.localName === 'button' &&
                    element.getAttribute('aria-label') === 'Tutup navigasi'
            )
        ).toHaveLength(2);
        expect(
            collectElements(container).some(
                (element) =>
                    element.localName === 'button' &&
                    element.getAttribute('aria-label') === 'Tutup navigasi' &&
                    element.className.includes('bg-scrim')
            )
        ).toBe(true);

        await setWidth(1024);

        const afterCrossing = collectElements(container).filter(
            (element) => element.localName === 'aside'
        );
        expect(afterCrossing).toHaveLength(1);
    });
});
