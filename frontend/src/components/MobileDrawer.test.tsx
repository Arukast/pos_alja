import { act } from 'react';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';

import { fireEvent, installMiniDom, type MiniDom, type MiniElement } from '../test/miniDom';

vi.mock('react-router', () => ({
    NavLink: ({
        to,
        className,
        children,
    }: {
        to: string;
        className?: string | ((props: { isActive: boolean }) => string);
        children?: unknown;
    }) => (
        <a href={to} className={typeof className === 'function' ? className({ isActive: false }) : className}>
            {children as never}
        </a>
    ),
}));

vi.mock('../auth/useAuth', () => ({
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

vi.mock('./UserPopover', () => ({
    UserPopover: () => <div data-user-popover="true" />,
}));

vi.mock('./ThemeToggle', () => ({
    ThemeToggle: () => <div data-theme-toggle="true" />,
}));

import type { Root } from 'react-dom/client';

import { MobileDrawer } from './MobileDrawer';

describe('MobileDrawer Escape precedence', () => {
    let dom: MiniDom;
    let container: MiniElement;
    let root: Root;
    let createRootFn: typeof import('react-dom/client').createRoot;
    const onClose = vi.fn();

    async function renderDrawer(): Promise<void> {
        await act(async () => {
            root.render(<MobileDrawer open onClose={onClose} />);
        });
    }

    beforeAll(async () => {
        dom = installMiniDom();
        const reactDomClient = await import('react-dom/client');
        createRootFn = reactDomClient.createRoot;
    });

    beforeEach(() => {
        onClose.mockClear();
        container = dom.createContainer();
        root = createRootFn(container as unknown as Element);
    });

    afterEach(async () => {
        await act(async () => {
            root.unmount();
        });
        container.remove();
        for (const child of [...dom.document.body.childNodes]) {
            if (child !== (container as unknown as MiniElement)) {
                dom.document.body.removeChild(child);
            }
        }
    });

    it('renders the drawer root with the drawer-scrim print hook and unchanged screen classes', async () => {
        await renderDrawer();

        const root = container.querySelector('.drawer-scrim') as MiniElement | null;

        expect(root).not.toBeNull();
        expect(root?.className.split(/\s+/)).toEqual(
            expect.arrayContaining(['fixed', 'inset-0', 'z-40', 'md:hidden', 'drawer-scrim'])
        );
    });

    it('closes on Escape when no modal dialog is open', async () => {
        await renderDrawer();

        await act(async () => {
            fireEvent(dom.document.body as unknown as MiniElement, 'keydown', { key: 'Escape' });
        });

        expect(onClose).toHaveBeenCalledTimes(1);
    });

    it('does not close on Escape while a modal dialog is open (modal-first)', async () => {
        const dialog = dom.document.createElement('dialog');
        dialog.open = true;
        dom.document.body.appendChild(dialog);
        await renderDrawer();

        await act(async () => {
            fireEvent(dom.document.body as unknown as MiniElement, 'keydown', { key: 'Escape' });
        });

        expect(onClose).not.toHaveBeenCalled();
    });
});
