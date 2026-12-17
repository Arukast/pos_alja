import { act } from 'react';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';

import { fireEvent, installMiniDom, type MiniDom, type MiniElement } from '../../test/miniDom';

const state = vi.hoisted(() => ({
    role: 'designer' as string | null,
    pathname: '/designer/orders',
    navigate: vi.fn(),
}));

vi.mock('react-router', () => ({
    useNavigate: () => state.navigate,
    useLocation: () => ({ pathname: state.pathname }),
}));

vi.mock('../../auth/useAuth', () => ({
    useAuth: () => ({
        user: state.role ? { id: 'u1', role: state.role } : null,
        loading: false,
        login: async () => undefined,
        logout: async () => undefined,
        refresh: async () => undefined,
    }),
}));

import type { Root } from 'react-dom/client';

import { GlobalShortcuts } from './GlobalShortcuts';

describe('GlobalShortcuts', () => {
    let dom: MiniDom;
    let container: MiniElement;
    let root: Root;
    let createRootFn: typeof import('react-dom/client').createRoot;

    function searchInput(): MiniElement {
        const input = dom.document.createElement('input');
        input.setAttribute('data-shortcut-search', 'true');
        dom.document.body.appendChild(input);

        return input;
    }

    function plainInput(): MiniElement {
        const input = dom.document.createElement('input');
        dom.document.body.appendChild(input);

        return input;
    }

    async function renderShortcuts(): Promise<void> {
        await act(async () => {
            root.render(<GlobalShortcuts />);
        });
    }

    async function unmount(): Promise<void> {
        await act(async () => {
            root.unmount();
        });
    }

    beforeAll(async () => {
        dom = installMiniDom();
        const reactDomClient = await import('react-dom/client');
        createRootFn = reactDomClient.createRoot;
    });

    beforeEach(() => {
        state.role = 'designer';
        state.pathname = '/designer/orders';
        state.navigate.mockClear();
        container = dom.createContainer();
        root = createRootFn(container as unknown as Element);
    });

    afterEach(async () => {
        await unmount().catch(() => undefined);
        container.remove();
        // Remove auxiliary nodes created directly on body between tests.
        for (const child of [...dom.document.body.childNodes]) {
            if (child !== (container as unknown as MiniElement)) {
                dom.document.body.removeChild(child);
            }
        }
        dom.document.activeElement = dom.document.body;
    });

    it('focuses the registered search input on "/" outside an editable target', async () => {
        const target = searchInput();
        await renderShortcuts();

        let result = true;
        await act(async () => {
            result = fireEvent(dom.document.body as unknown as MiniElement, 'keydown', { key: '/' });
        });

        expect(result).toBe(false);
        expect(dom.document.activeElement).toBe(target);
    });

    it('focuses the registered search input on Ctrl+K', async () => {
        const target = searchInput();
        await renderShortcuts();

        await act(async () => {
            fireEvent(dom.document.body as unknown as MiniElement, 'keydown', { key: 'k', ctrlKey: true });
        });

        expect(dom.document.activeElement).toBe(target);
    });

    it('does not steal "/" typed inside another input', async () => {
        const target = searchInput();
        const other = plainInput();
        other.focus();
        await renderShortcuts();

        await act(async () => {
            fireEvent(other, 'keydown', { key: '/' });
        });

        expect(dom.document.activeElement).toBe(other);
        expect(dom.document.activeElement).not.toBe(target);
    });

    it('does not focus search while a dialog is open', async () => {
        const target = searchInput();
        const dialog = dom.document.createElement('dialog');
        dialog.open = true;
        dom.document.body.appendChild(dialog);
        await renderShortcuts();

        await act(async () => {
            fireEvent(dom.document.body as unknown as MiniElement, 'keydown', { key: '/' });
        });

        expect(dom.document.activeElement).not.toBe(target);
    });

    it('navigates a designer on F2 but not a non-designer', async () => {
        await renderShortcuts();

        await act(async () => {
            fireEvent(dom.document.body as unknown as MiniElement, 'keydown', { key: 'F2' });
        });

        expect(state.navigate).toHaveBeenCalledWith('/designer/new-order');

        state.navigate.mockClear();
        state.role = 'owner';
        await unmount();
        root = createRootFn(container as unknown as Element);
        await renderShortcuts();

        await act(async () => {
            fireEvent(dom.document.body as unknown as MiniElement, 'keydown', { key: 'F2' });
        });

        expect(state.navigate).not.toHaveBeenCalled();
    });

    it('does not navigate on F2 when already on the designer new-order route', async () => {
        state.pathname = '/designer/new-order';
        await renderShortcuts();

        await act(async () => {
            fireEvent(dom.document.body as unknown as MiniElement, 'keydown', { key: 'F2' });
        });

        expect(state.navigate).not.toHaveBeenCalled();
    });

    it('removes its listener on unmount', async () => {
        const target = searchInput();
        await renderShortcuts();
        await unmount();

        await act(async () => {
            fireEvent(dom.document.body as unknown as MiniElement, 'keydown', { key: '/' });
            fireEvent(dom.document.body as unknown as MiniElement, 'keydown', { key: 'F2' });
        });

        expect(dom.document.activeElement).not.toBe(target);
        expect(state.navigate).not.toHaveBeenCalled();
    });
});
