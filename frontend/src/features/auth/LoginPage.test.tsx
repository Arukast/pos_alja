import { act } from 'react';
import type { Root } from 'react-dom/client';
import { renderToStaticMarkup } from 'react-dom/server';
import { MemoryRouter, useLocation } from 'react-router';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi, type Mock } from 'vitest';

import { AuthContext, type AuthContextValue } from '../../auth/context';
import type { AuthUser } from '../../auth/types';
import { ApiError } from '../../lib/errors';
import {
    clickElement,
    fireEvent,
    inputValue,
    installMiniDom,
    MiniElement,
    type MiniDom,
} from '../../test/miniDom';
import { LoginPage } from './LoginPage';

type LoginFn = (username: string, password: string, remember?: boolean) => Promise<AuthUser>;

const authUser = (overrides: Partial<AuthUser> = {}): AuthUser => ({
    id: 'user-1',
    name: 'Maya Kasir',
    username: 'maya.kasir',
    email: null,
    role: 'cashier',
    phone: null,
    address: null,
    branch: { id: 'branch-1', name: 'Cabang Alja', code: 'ALJA' },
    must_change_password: false,
    last_login_at: null,
    ...overrides,
});

function createLogin(impl?: LoginFn): Mock<LoginFn> {
    return vi.fn<LoginFn>(impl ?? (async () => authUser()));
}

function authValue(login: LoginFn, user: AuthUser | null = null): AuthContextValue {
    return {
        user,
        loading: false,
        login,
        logout: async () => {},
        refresh: async () => {},
    };
}

function LocationProbe() {
    const location = useLocation();

    return <p>{`path:${location.pathname}`}</p>;
}

function renderStatic(value: AuthContextValue): string {
    return renderToStaticMarkup(
        <AuthContext.Provider value={value}>
            <MemoryRouter initialEntries={['/login']}>
                <LoginPage />
            </MemoryRouter>
        </AuthContext.Provider>
    );
}

function elementsOf(root: MiniElement): MiniElement[] {
    return [
        root,
        ...root.childNodes
            .filter((child): child is MiniElement => child instanceof MiniElement)
            .flatMap(elementsOf),
    ];
}

describe('LoginPage static markup', () => {
    it('renders the reference copy, local logo, and form semantics', () => {
        const html = renderStatic(authValue(createLogin()));

        expect(html).toContain('src="/images/logo-alja.webp"');
        expect(html).toMatch(/<img[^>]+alt=""/);
        expect(html).toContain('width="673"');
        expect(html).toContain('height="371"');
        expect(html).not.toMatch(/<img[^>]+src="https?:\/\//);
        expect(html).toContain('POS v1.0');
        expect(html).toContain('Masuk ke Alja POS');
        expect(html).toContain(
            'Gunakan nama pengguna dan kata sandi yang diberikan oleh manajer cabang Anda.'
        );
        expect(html).toContain('Nama Pengguna');
        expect(html).toContain('Kata Sandi');
        expect(html).toContain('Contoh: maya.kasir');
        expect(html).toContain('Masukkan kata sandi');
        expect(html).toContain('Ingat saya di perangkat ini');
        expect(html).not.toContain('>Ingat Saya<');
        expect(html).toContain('>Masuk<');
        expect(html).toContain('Percetakan Alja Digital Printing');
        expect(html).toContain('Kendala akses? Hubungi Manajer Cabang');
        expect(html).toContain('aria-label="Tampilkan kata sandi"');
        expect(html).toContain('aria-pressed="false"');
        expect(html).toContain('aria-controls="password"');
        expect(html).toContain('id="password"');
        expect(html).toContain('name="username"');
        expect(html).toContain('name="password"');
        expect(html).toContain('autoComplete="username"');
        expect(html).toContain('autoComplete="current-password"');
        expect(html).toContain('required');
        expect(html).not.toContain('login-mesh');
    });

    it('renders the password eye as an inset 32px target inside the field', () => {
        const html = renderStatic(authValue(createLogin()));
        const toggle = html.match(/<button[^>]*aria-label="Tampilkan kata sandi"[^>]*>/);

        expect(toggle).not.toBeNull();
        const tag = toggle![0];

        expect(tag).toContain('type="button"');
        expect(tag).toContain('aria-pressed="false"');
        expect(tag).toContain('aria-controls="password"');
        expect(tag).toContain('h-8');
        expect(tag).toContain('w-8');
        expect(tag).toContain('mr-1');
        expect(tag).toContain('rounded-control');
        expect(tag).toContain('hover:bg-surface-container');
        expect(tag).toContain('hover:text-on-surface');
        expect(tag).toContain('focus-visible:ring-2');
        expect(tag).toContain('focus-visible:ring-focus-ring');
        expect(tag).toContain('focus-visible:ring-offset-2');
        expect(tag).toContain('focus-visible:ring-offset-surface');
        expect(tag).toContain('focus-visible:outline-none');
        expect(tag).not.toContain('h-10');
        expect(tag).not.toContain('w-10');
        expect(tag).not.toContain('h-full');
    });
});

describe('LoginPage interactions', () => {
    let dom: MiniDom;
    let container: MiniElement;
    let root: Root;
    let createRootFn: typeof import('react-dom/client').createRoot;

    beforeAll(async () => {
        dom = installMiniDom();
        const reactDomClient = await import('react-dom/client');
        createRootFn = reactDomClient.createRoot;
    });

    beforeEach(() => {
        container = dom.createContainer();
        root = createRootFn(container as unknown as Element);
    });

    afterEach(async () => {
        await act(async () => {
            root.unmount();
        });
        container.remove();
    });

    async function mount(value: AuthContextValue): Promise<void> {
        await act(async () => {
            root.render(
                <AuthContext.Provider value={value}>
                    <MemoryRouter initialEntries={['/login']}>
                        <LoginPage />
                        <LocationProbe />
                    </MemoryRouter>
                </AuthContext.Provider>
            );
        });
    }

    async function flush(): Promise<void> {
        await act(async () => {
            await new Promise((resolve) => setTimeout(resolve, 0));
        });
        await act(async () => {
            await new Promise((resolve) => setTimeout(resolve, 0));
        });
    }

    function findField(name: string): MiniElement {
        const field = elementsOf(container).find(
            (element) =>
                element.localName === 'input'
                && (element.name === name || element.getAttribute('name') === name)
        );

        expect(field, `input ${name}`).toBeDefined();

        return field!;
    }

    function setFieldValue(name: string, value: string): void {
        inputValue(findField(name), value);
    }

    function findButtonByText(label: string): MiniElement {
        const button = elementsOf(container).find(
            (element) => element.localName === 'button' && element.textContent.trim() === label
        );

        expect(button, `button ${label}`).toBeDefined();

        return button!;
    }

    function findPasswordToggle(): MiniElement {
        const button = elementsOf(container).find(
            (element) =>
                element.localName === 'button'
                && (element.getAttribute('aria-label') === 'Tampilkan kata sandi'
                    || element.getAttribute('aria-label') === 'Sembunyikan kata sandi')
        );

        expect(button, 'password toggle').toBeDefined();

        return button!;
    }

    function findCheckbox(): MiniElement {
        const checkbox = elementsOf(container).find(
            (element) => element.localName === 'input' && element.type === 'checkbox'
        );

        expect(checkbox, 'remember checkbox').toBeDefined();

        return checkbox!;
    }

    function findForm(): MiniElement {
        const form = elementsOf(container).find((element) => element.localName === 'form');

        expect(form, 'login form').toBeDefined();

        return form!;
    }

    function findAlert(): MiniElement | undefined {
        return elementsOf(container).find(
            (element) => element.getAttribute('role') === 'alert'
        );
    }

    async function submitForm(): Promise<void> {
        await act(async () => {
            fireEvent(findForm(), 'submit');
        });
        await flush();
    }

    it('shows the exact validation banner and does not call login for empty fields', async () => {
        const login = createLogin();

        await mount(authValue(login));
        await submitForm();

        expect(login).not.toHaveBeenCalled();
        expect(findAlert()?.textContent.trim()).toBe(
            'Masukkan nama pengguna dan kata sandi untuk melanjutkan.'
        );

        await act(async () => {
            setFieldValue('username', '   ');
            setFieldValue('password', '   ');
        });
        await submitForm();

        expect(login).not.toHaveBeenCalled();
        expect(findAlert()?.textContent.trim()).toBe(
            'Masukkan nama pengguna dan kata sandi untuk melanjutkan.'
        );
    });

    it('toggles password visibility without clearing the value or submitting', async () => {
        const login = createLogin();

        await mount(authValue(login));
        await act(async () => {
            setFieldValue('password', 'rahasia');
        });

        expect(findField('password').type).toBe('password');
        expect(findPasswordToggle().getAttribute('aria-label')).toBe('Tampilkan kata sandi');
        expect(findPasswordToggle().getAttribute('aria-pressed')).toBe('false');

        await act(async () => {
            clickElement(findPasswordToggle());
        });

        expect(findField('password').type).toBe('text');
        expect(findField('password').value).toBe('rahasia');
        expect(findPasswordToggle().getAttribute('aria-label')).toBe('Sembunyikan kata sandi');
        expect(findPasswordToggle().getAttribute('aria-pressed')).toBe('true');

        await act(async () => {
            clickElement(findPasswordToggle());
        });

        expect(findField('password').type).toBe('password');
        expect(findField('password').value).toBe('rahasia');
        expect(findPasswordToggle().getAttribute('aria-label')).toBe('Tampilkan kata sandi');
        expect(findPasswordToggle().getAttribute('aria-pressed')).toBe('false');
        expect(login).not.toHaveBeenCalled();
    });

    it('sends raw values with remember=true and navigates to the role home', async () => {
        const login = createLogin(async () => authUser({ role: 'cashier' }));

        await mount(authValue(login));
        await act(async () => {
            setFieldValue('username', ' maya.kasir ');
            setFieldValue('password', ' rahasia ');
        });
        await act(async () => {
            clickElement(findCheckbox());
        });
        await submitForm();

        expect(login).toHaveBeenCalledTimes(1);
        expect(login).toHaveBeenCalledWith(' maya.kasir ', ' rahasia ', true);
        expect(container.textContent).toContain('path:/cashier');
    });

    it('disables submission while login is pending and ignores a second submit', async () => {
        let resolveLogin!: (user: AuthUser) => void;
        const pending = new Promise<AuthUser>((resolve) => {
            resolveLogin = resolve;
        });
        const login = createLogin(() => pending);

        await mount(authValue(login));
        await act(async () => {
            setFieldValue('username', 'maya.kasir');
            setFieldValue('password', 'rahasia');
        });
        await submitForm();

        expect(login).toHaveBeenCalledTimes(1);
        expect(findButtonByText('Masuk').disabled).toBe(true);
        expect(findButtonByText('Masuk').getAttribute('aria-busy')).toBe('true');
        expect(findForm().getAttribute('aria-busy')).toBe('true');

        await submitForm();

        expect(login).toHaveBeenCalledTimes(1);

        await act(async () => {
            resolveLogin(authUser({ role: 'owner' }));
        });
        await flush();

        expect(container.textContent).toContain('path:/owner');
    });

    it('shows the API error banner, keeps values, and remains usable after rejection', async () => {
        const login = createLogin()
            .mockRejectedValueOnce(
                new ApiError(401, { message: 'Nama pengguna atau kata sandi salah.' })
            )
            .mockResolvedValueOnce(authUser({ role: 'cashier' }));

        await mount(authValue(login));
        await act(async () => {
            setFieldValue('username', 'maya.kasir');
            setFieldValue('password', 'rahasia');
        });
        await submitForm();

        expect(login).toHaveBeenCalledTimes(1);
        expect(findAlert()?.textContent.trim()).toBe('Nama pengguna atau kata sandi salah.');
        expect(findField('username').value).toBe('maya.kasir');
        expect(findField('password').value).toBe('rahasia');
        expect(findButtonByText('Masuk').disabled).toBe(false);
        expect(container.textContent).toContain('path:/login');

        await submitForm();

        expect(login).toHaveBeenCalledTimes(2);
        expect(login).toHaveBeenLastCalledWith('maya.kasir', 'rahasia', false);
        expect(findAlert()).toBeUndefined();
        expect(container.textContent).toContain('path:/cashier');
    });

    it('redirects an existing authenticated user to their role home immediately', async () => {
        const login = createLogin();

        await mount(authValue(login, authUser({ role: 'manager' })));

        expect(container.textContent).toContain('path:/manager');
        expect(container.textContent).not.toContain('Masuk ke Alja POS');
        expect(login).not.toHaveBeenCalled();
    });
});
