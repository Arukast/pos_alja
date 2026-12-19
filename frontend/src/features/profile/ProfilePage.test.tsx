import { act, type ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';

import { ApiError } from '../../lib/errors';
import {
    clickElement,
    installMiniDom,
    type MiniDom,
    type MiniElement,
    type MiniNode,
} from '../../test/miniDom';

import type { Root } from 'react-dom/client';

type TestUser = {
    id: string;
    name: string;
    username: string;
    email: string | null;
    role: string;
    phone: string | null;
    address: string | null;
    branch: null;
    must_change_password: boolean;
};

type ButtonProps = {
    children?: ReactNode;
    onClick?: () => void;
    loading?: boolean;
    disabled?: boolean;
    variant?: string;
};

const bannerCopy =
    'Kata sandi Anda telah direset. Ganti kata sandi Anda sekarang untuk melanjutkan.';

const state = vi.hoisted(() => ({
    user: null as TestUser | null,
    refresh: vi.fn(),
    navigate: vi.fn(),
    apiFetch: vi.fn(),
    call: 0,
    overrides: {} as Record<number, unknown>,
    writes: new Map<number, unknown>(),
    buttons: [] as ButtonProps[],
}));

vi.mock('react', async (importOriginal) => {
    const actual = await importOriginal<typeof import('react')>();

    return {
        ...actual,
        useState: (initial: unknown) => {
            const index = state.call++;
            const resolved = typeof initial === 'function' ? (initial as () => unknown)() : initial;
            const value = index in state.overrides ? state.overrides[index] : resolved;

            return [
                value,
                (next: unknown) => {
                    const updated =
                        typeof next === 'function'
                            ? (next as (current: unknown) => unknown)(value)
                            : next;

                    state.writes.set(index, updated);
                },
            ];
        },
    };
});

vi.mock('../../auth/useAuth', () => ({
    useAuth: () => ({
        user: state.user,
        refresh: state.refresh,
    }),
}));

vi.mock('react-router', () => ({
    useNavigate: () => state.navigate,
}));

vi.mock('../../lib/api', () => ({
    apiFetch: (...args: unknown[]) => state.apiFetch(...args),
}));

vi.mock('../../components/ui/Button', () => ({
    Button: (props: ButtonProps) => {
        state.buttons.push(props);

        return (
            <button
                type="button"
                disabled={Boolean(props.disabled) || Boolean(props.loading)}
                onClick={props.onClick}
            >
                {props.children}
            </button>
        );
    },
}));

import { ProfilePage } from './ProfilePage';

const user = (overrides: Partial<TestUser> = {}): TestUser => ({
    id: 'u1',
    name: 'Pemilik Utama',
    username: 'owner',
    email: 'owner@example.test',
    role: 'owner',
    phone: null,
    address: null,
    branch: null,
    must_change_password: false,
    ...overrides,
});

function renderPage(overrides: Record<number, unknown> = {}): string {
    state.call = 0;
    state.overrides = overrides;
    state.writes.clear();
    state.buttons = [];

    return renderToStaticMarkup(<ProfilePage />);
}

function button(label: string): ButtonProps {
    const found = state.buttons.find((props) => props.children === label);

    expect(found, `button ${label}`).toBeDefined();

    return found!;
}

beforeEach(() => {
    state.user = user();
    state.refresh.mockReset();
    state.refresh.mockResolvedValue(undefined);
    state.navigate.mockReset();
    state.apiFetch.mockReset();
    state.call = 0;
    state.overrides = {};
    state.writes.clear();
    state.buttons = [];
});

afterEach(() => {
    vi.restoreAllMocks();
});

describe('ProfilePage forced password change', () => {
    it('shows the forced warning banner and hides profile edit and deactivation cards', () => {
        state.user = user({ must_change_password: true });

        const html = renderPage();

        expect(html).toContain(bannerCopy);
        expect(html).toContain('Ubah kata sandi');
        expect(html).toContain('Kata sandi saat ini');
        expect(html).not.toContain('Informasi profil');
        expect(html).not.toContain('Nonaktifkan akun');
        expect(html).toContain('Kata sandi baru tidak boleh sama dengan kata sandi saat ini.');
    });

    it('shows profile edit and deactivation cards for a normal user', () => {
        state.user = user({ must_change_password: false });

        const html = renderPage();

        expect(html).toContain('Informasi profil');
        expect(html).toContain('Nonaktifkan akun');
        expect(html).not.toContain(bannerCopy);
    });

    it('refreshes auth and navigates to the role home after a successful password change', async () => {
        state.user = user({ must_change_password: true, role: 'owner' });
        state.apiFetch.mockResolvedValue(undefined);

        renderPage({
            3: { current_password: 'lama-12345', password: 'baru-12345', password_confirmation: 'baru-12345' },
        });

        button('Perbarui kata sandi').onClick?.();

        await vi.waitFor(() => expect(state.refresh).toHaveBeenCalledTimes(1));
        await vi.waitFor(() =>
            expect(state.navigate).toHaveBeenCalledWith('/owner', { replace: true })
        );
        expect(state.apiFetch).toHaveBeenCalledWith('/auth/password', {
            method: 'PUT',
            body: JSON.stringify({
                current_password: 'lama-12345',
                password: 'baru-12345',
                password_confirmation: 'baru-12345',
            }),
        });
    });

    it('stays on the profile page and shows the success toast after a voluntary password change', async () => {
        state.user = user({ must_change_password: false, role: 'owner' });
        state.apiFetch.mockResolvedValue(undefined);

        renderPage({
            3: { current_password: 'lama-12345', password: 'baru-12345', password_confirmation: 'baru-12345' },
        });

        button('Perbarui kata sandi').onClick?.();

        await vi.waitFor(() => expect(state.writes.get(5)).toBe(false));
        expect(state.refresh).toHaveBeenCalledTimes(1);
        expect(state.navigate).not.toHaveBeenCalled();
        expect(state.apiFetch).toHaveBeenCalledWith('/auth/password', {
            method: 'PUT',
            body: JSON.stringify({
                current_password: 'lama-12345',
                password: 'baru-12345',
                password_confirmation: 'baru-12345',
            }),
        });
        expect([...state.writes.values()]).toContain('Kata sandi diperbarui.');

        const html = renderPage(Object.fromEntries(state.writes.entries()));
        expect(html).toContain('Kata sandi diperbarui.');
    });

    it('maps current password and same-as-current errors with mapApiErrors', async () => {
        state.user = user({ must_change_password: true });
        state.apiFetch.mockRejectedValue(
            new ApiError(422, {
                message: 'Data tidak valid.',
                errors: {
                    current_password: ['Kata sandi saat ini salah.'],
                    password: ['Kata sandi baru tidak boleh sama dengan kata sandi saat ini.'],
                },
            })
        );

        renderPage({
            3: { current_password: 'salah', password: 'lama-12345', password_confirmation: 'lama-12345' },
        });

        button('Perbarui kata sandi').onClick?.();

        await vi.waitFor(() => expect(state.apiFetch).toHaveBeenCalledTimes(1));
        await vi.waitFor(() =>
            expect(
                [...state.writes.values()].some(
                    (value) =>
                        typeof value === 'object' &&
                        value !== null &&
                        'current_password' in value
                )
            ).toBe(true)
        );

        const html = renderPage(Object.fromEntries(state.writes.entries()));

        expect(html).toContain('Kata sandi saat ini salah.');
        expect(html).toContain('Kata sandi baru tidak boleh sama dengan kata sandi saat ini.');
        expect(state.navigate).not.toHaveBeenCalled();
    });

    it('renders the Tampilan theme card for a normal user', () => {
        state.user = user({ must_change_password: false });

        const html = renderPage();

        expect(html).toContain('<h2 class="font-semibold">Tampilan</h2>');
        expect(html).toContain('role="group"');
        expect(html).toContain('aria-label="Tampilan"');
        expect(html).toContain('Terang');
        expect(html).toContain('Gelap');
        expect(html).toContain('title="Mode Terang"');
        expect(html).toContain('title="Mode Gelap"');
        // Light is the initial mode when no document carries .dark.
        expect(html).toContain('aria-pressed="true"');
    });

    it('renders the Tampilan theme card while a forced password change is pending', () => {
        state.user = user({ must_change_password: true });

        const html = renderPage();

        expect(html).toContain('<h2 class="font-semibold">Tampilan</h2>');
        expect(html).toContain('aria-label="Tampilan"');
        expect(html).toContain('Terang');
        expect(html).toContain('Gelap');
    });

    it('follows a pre-existing dark class for the initial pressed state', () => {
        state.user = user({ must_change_password: false });
        const globals = globalThis as unknown as Record<string, unknown>;
        const previousDocument = globals.document;

        globals.document = {
            documentElement: {
                classList: {
                    contains: (token: string) => token === 'dark',
                },
            },
        };

        try {
            const html = renderPage();

            const terangIndex = html.indexOf('Terang');
            const gelapIndex = html.indexOf('Gelap');
            const terangSegment = html.slice(Math.max(0, terangIndex - 200), terangIndex);
            const gelapSegment = html.slice(Math.max(0, gelapIndex - 200), gelapIndex);

            expect(html).toContain('Tampilan');
            expect(terangSegment).toContain('aria-pressed="false"');
            expect(gelapSegment).toContain('aria-pressed="true"');
        } finally {
            if (previousDocument === undefined) {
                delete globals.document;
            } else {
                globals.document = previousDocument;
            }
        }
    });
});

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

describe('ProfilePage Tampilan theme interactions', () => {
    let dom: MiniDom;
    let container: MiniElement;
    let root: Root;
    let createRootFn: typeof import('react-dom/client').createRoot;
    let storage: MemoryStorage;

    function collectElements(node: MiniNode, found: MiniElement[] = []): MiniElement[] {
        for (const child of node.childNodes) {
            if ('className' in child) {
                found.push(child as MiniElement);
            }
            collectElements(child, found);
        }

        return found;
    }

    function themeButton(text: string): MiniElement {
        const found = collectElements(container).find(
            (element) => element.localName === 'button' && element.textContent.trim() === text
        );

        expect(found, `theme button ${text}`).toBeDefined();

        return found!;
    }

    async function renderInteractive(): Promise<void> {
        state.call = 0;

        await act(async () => {
            root.render(<ProfilePage />);
        });
    }

    async function rerenderWithWrites(): Promise<void> {
        state.overrides = Object.fromEntries(state.writes.entries());
        state.call = 0;

        await act(async () => {
            root.render(<ProfilePage />);
        });
    }

    beforeAll(async () => {
        dom = installMiniDom();
        const reactDomClient = await import('react-dom/client');
        createRootFn = reactDomClient.createRoot;
    });

    beforeEach(() => {
        storage = new MemoryStorage();
        const globals = globalThis as unknown as Record<string, unknown>;
        globals.localStorage = storage;
        (dom.window as unknown as Record<string, unknown>).localStorage = storage;
        dom.document.documentElement.className = '';
        container = dom.createContainer();
        root = createRootFn(container as unknown as Element);
    });

    afterEach(async () => {
        await act(async () => {
            root.unmount();
        });
        container.remove();
        dom.document.documentElement.className = '';
    });

    it('clicking Gelap adds .dark, writes theme=dark, and flips aria-pressed', async () => {
        state.user = user({ must_change_password: false });

        await renderInteractive();

        expect(themeButton('Terang').getAttribute('aria-pressed')).toBe('true');
        expect(themeButton('Gelap').getAttribute('aria-pressed')).toBe('false');
        expect(
            collectElements(container).some(
                (element) => element.getAttribute('aria-label') === 'Tampilan'
            )
        ).toBe(true);

        await act(async () => {
            clickElement(themeButton('Gelap'));
        });

        expect(dom.document.documentElement.classList.contains('dark')).toBe(true);
        expect(storage.getItem('theme')).toBe('dark');

        await rerenderWithWrites();

        expect(themeButton('Terang').getAttribute('aria-pressed')).toBe('false');
        expect(themeButton('Gelap').getAttribute('aria-pressed')).toBe('true');
    });

    it('clicking Terang removes .dark, writes theme=light, and flips aria-pressed', async () => {
        state.user = user({ must_change_password: true });
        dom.document.documentElement.classList.add('dark');

        await renderInteractive();

        expect(themeButton('Terang').getAttribute('aria-pressed')).toBe('false');
        expect(themeButton('Gelap').getAttribute('aria-pressed')).toBe('true');

        await act(async () => {
            clickElement(themeButton('Terang'));
        });

        expect(dom.document.documentElement.classList.contains('dark')).toBe(false);
        expect(storage.getItem('theme')).toBe('light');

        await rerenderWithWrites();

        expect(themeButton('Terang').getAttribute('aria-pressed')).toBe('true');
        expect(themeButton('Gelap').getAttribute('aria-pressed')).toBe('false');
    });
});
