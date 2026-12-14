import { renderToStaticMarkup } from 'react-dom/server';
import { beforeEach, describe, expect, it, vi } from 'vitest';

type NavigateProps = {
    to: string;
    replace?: boolean;
    state?: unknown;
};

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

const state = vi.hoisted(() => ({
    user: null as TestUser | null,
    loading: false,
    pathname: '/owner/users',
    navigations: [] as NavigateProps[],
}));

vi.mock('react-router', () => ({
    Navigate: (props: NavigateProps) => {
        state.navigations.push(props);

        return (
            <div
                data-navigate={props.to}
                data-replace={String(Boolean(props.replace))}
            />
        );
    },
    Outlet: () => <div data-outlet="true" />,
    useLocation: () => ({ pathname: state.pathname }),
}));

vi.mock('./useAuth', () => ({
    useAuth: () => ({ user: state.user, loading: state.loading }),
}));

import { RequireAuth } from './RequireAuth';

const user = (overrides: Partial<TestUser> = {}): TestUser => ({
    id: 'u1',
    name: 'Pemilik',
    username: 'owner',
    email: 'owner@example.test',
    role: 'owner',
    phone: null,
    address: null,
    branch: null,
    must_change_password: false,
    ...overrides,
});

function renderRequireAuth(): string {
    state.navigations = [];

    return renderToStaticMarkup(<RequireAuth />);
}

beforeEach(() => {
    state.user = user();
    state.loading = false;
    state.pathname = '/owner/users';
    state.navigations = [];
});

describe('RequireAuth forced password gate', () => {
    it('redirects a user who must change their password to the profile page', () => {
        state.user = user({ must_change_password: true });
        state.pathname = '/owner/users';

        const html = renderRequireAuth();

        expect(html).toContain('data-navigate="/profile?force_password=1"');
        expect(html).toContain('data-replace="true"');
        expect(html).not.toContain('data-outlet="true"');
        expect(state.navigations).toEqual([
            { to: '/profile?force_password=1', replace: true },
        ]);
    });

    it('renders the outlet when the forced user is already on the profile page', () => {
        state.user = user({ must_change_password: true });
        state.pathname = '/profile';

        const html = renderRequireAuth();

        expect(html).toContain('data-outlet="true"');
        expect(html).not.toContain('data-navigate=');
        expect(state.navigations).toEqual([]);
    });

    it('renders the outlet when the user does not need to change their password', () => {
        state.user = user({ must_change_password: false });
        state.pathname = '/owner/users';

        const html = renderRequireAuth();

        expect(html).toContain('data-outlet="true"');
        expect(state.navigations).toEqual([]);
    });

    it('redirects guests to the login page unchanged', () => {
        state.user = null;
        state.pathname = '/owner/users';

        const html = renderRequireAuth();

        expect(html).toContain('data-navigate="/login"');
        expect(state.navigations[0]).toMatchObject({
            to: '/login',
            replace: true,
            state: { from: '/owner/users' },
        });
    });
});
