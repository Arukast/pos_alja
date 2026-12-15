import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, type ReactNode } from 'react';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';

import type { ActivityLog } from '../../api/types';
import {
    clickElement,
    installMiniDom,
    type MiniDom,
    type MiniElement,
} from '../../test/miniDom';

vi.mock('../../api/queries', () => ({
    api: {
        auditLog: vi.fn(),
    },
}));

vi.mock('../../components/ui/Modal', () => ({
    Modal: ({
        open,
        children,
        footer,
    }: {
        open?: boolean;
        children?: ReactNode;
        footer?: ReactNode;
    }) => (open ? <div data-modal="true">{children}{footer}</div> : null),
}));

import type { Root } from 'react-dom/client';
import { AuditDetailModal } from './AuditDetailModal';

const detailLog = (id: string): ActivityLog => ({
    id,
    branch: { id: 'b1', name: 'Cabang Satu' },
    user: { id: 'u2', name: 'Staf' },
    username: 'staf',
    role: 'cashier',
    action: 'UPDATE',
    description: 'Memperbarui data',
    model_type: 'App\\Models\\Order',
    model_id: 'o1',
    payload: {
        before: { name: 'Lama', unchanged: 'Sama' },
        after: { name: 'Baru', unchanged: 'Sama' },
    },
    ip_address: null,
    user_agent: null,
    has_payload: true,
    created_at: '2026-12-14T10:00:00Z',
});

describe('AuditDetailModal real remount behavior', () => {
    let dom: MiniDom;
    let container: MiniElement;
    let root: Root;
    let createRootFn: typeof import('react-dom/client').createRoot;
    let client: QueryClient;

    beforeAll(async () => {
        dom = installMiniDom();
        const reactDomClient = await import('react-dom/client');
        createRootFn = reactDomClient.createRoot;
    });

    beforeEach(() => {
        client = new QueryClient({
            defaultOptions: { queries: { retry: false, staleTime: Number.POSITIVE_INFINITY } },
        });
        client.setQueryData(['audit-log', 'log-1'], { activity_log: detailLog('log-1') });
        client.setQueryData(['audit-log', 'log-2'], { activity_log: detailLog('log-2') });
        container = dom.createContainer();
        root = createRootFn(container as unknown as Element);
    });

    afterEach(async () => {
        await act(async () => {
            root.unmount();
        });
        container.remove();
    });

    async function renderModal(logId: string): Promise<void> {
        await act(async () => {
            root.render(
                <QueryClientProvider client={client}>
                    <AuditDetailModal logId={logId} open onClose={() => undefined} />
                </QueryClientProvider>
            );
        });
    }

    it('resets Hanya yang berubah when logId changes via the keyed remount', async () => {
        await renderModal('log-1');

        const firstCheckbox = container.querySelector(
            'input[type="checkbox"]'
        ) as MiniElement | null;

        expect(firstCheckbox).not.toBeNull();
        expect((firstCheckbox as MiniElement).checked).toBe(true);
        expect(container.textContent).toContain('name');
        expect(container.textContent).not.toContain('unchanged');

        await act(async () => {
            clickElement(firstCheckbox as MiniElement);
        });

        expect((firstCheckbox as MiniElement).checked).toBe(false);
        expect(container.textContent).toContain('unchanged');

        await renderModal('log-2');

        const secondCheckbox = container.querySelector(
            'input[type="checkbox"]'
        ) as MiniElement | null;

        expect(secondCheckbox).not.toBeNull();
        expect(secondCheckbox).not.toBe(firstCheckbox);
        expect((secondCheckbox as MiniElement).checked).toBe(true);
        expect(container.textContent).toContain('name');
        expect(container.textContent).not.toContain('unchanged');
    });
});
