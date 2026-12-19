import { act, type ReactNode } from 'react';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';

import {
    installMiniDom,
    inputValue,
    type MiniDom,
    type MiniElement,
} from '../../test/miniDom';

type CapturedResourceTable = {
    queryKey: readonly unknown[];
    cardActions?: ReactNode;
};

const state = vi.hoisted(() => ({
    authUser: { id: 'u1', role: 'owner' },
    resourceTable: null as CapturedResourceTable | null,
}));

vi.mock('../../auth/useAuth', () => ({
    useAuth: () => ({ user: state.authUser }),
}));

vi.mock('../../hooks/useBranches', () => ({
    useBranches: () => ({ data: { data: [] } }),
}));

vi.mock('../../api/queries', () => ({
    api: {
        auditLogs: vi.fn(),
        exportAuditLogs: vi.fn(),
    },
}));

vi.mock('../../components/ResourceTable', () => ({
    ResourceTable: (props: CapturedResourceTable) => {
        state.resourceTable = props;

        return <div>{props.cardActions}</div>;
    },
}));

vi.mock('./AuditDetailModal', () => ({
    AuditDetailModal: () => null,
}));

import type { Root } from 'react-dom/client';
import { AuditPage } from './AuditPage';

describe('AuditPage real interaction behavior', () => {
    let dom: MiniDom;
    let container: MiniElement;
    let root: Root;
    let createRootFn: typeof import('react-dom/client').createRoot;

    beforeAll(async () => {
        dom = installMiniDom();
        const reactDomClient = await import('react-dom/client');
        createRootFn = reactDomClient.createRoot;
    });

    beforeEach(async () => {
        state.authUser = { id: 'u1', role: 'owner' };
        state.resourceTable = null;
        container = dom.createContainer();
        root = createRootFn(container as unknown as Element);

        await act(async () => {
            root.render(<AuditPage />);
        });
    });

    afterEach(async () => {
        await act(async () => {
            root.unmount();
        });
        container.remove();
    });

    it('debounces Cari updates by 300 ms with real timers and DOM events', async () => {
        const input = container.querySelector(
            'input[placeholder="Cari pengguna, aksi, deskripsi"]'
        ) as MiniElement | null;

        expect(input).not.toBeNull();
        expect(state.resourceTable?.queryKey[2]).toBe('');

        await act(async () => {
            inputValue(input as MiniElement, 'kertas');
        });

        expect((input as MiniElement).value).toBe('kertas');
        expect(state.resourceTable?.queryKey[2]).toBe('');

        await act(async () => {
            await new Promise((resolve) => setTimeout(resolve, 100));
        });

        expect(state.resourceTable?.queryKey[2]).toBe('');

        await act(async () => {
            await new Promise((resolve) => setTimeout(resolve, 250));
        });

        expect(state.resourceTable?.queryKey[2]).toBe('kertas');
    });
});
