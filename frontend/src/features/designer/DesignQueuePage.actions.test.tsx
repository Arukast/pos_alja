import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act } from 'react';
import type { Root } from 'react-dom/client';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';

import type { DesignQueueItem } from '../../api/types';
import type { AuthUser } from '../../auth/types';
import {
    clickElement,
    installMiniDom,
    MiniElement,
    type MiniDom,
} from '../../test/miniDom';
import { DesignQueuePage } from './DesignQueuePage';

const state = vi.hoisted(() => ({
    user: null as AuthUser | null,
    items: [] as DesignQueueItem[],
    api: {
        designQueue: vi.fn(),
        updateDesignStatus: vi.fn(),
        claimDesign: vi.fn(),
        releaseDesign: vi.fn(),
    },
}));

vi.mock('../../api/queries', () => ({
    api: state.api,
}));

vi.mock('../../auth/useAuth', () => ({
    useAuth: () => ({ user: state.user, loading: false }),
}));

const baseItem: DesignQueueItem = {
    id: 'order-1',
    invoice_number: 'INV-001',
    customer_name: 'Toko Sinar',
    customer_phone: '081234567890',
    product_name: 'Spanduk Flexy',
    file_name: 'spanduk_toko.pdf',
    notes: null,
    area: '2.00',
    quantity: '1',
    ordered_at: '2026-11-27',
    deadline: '2026-12-02',
    priority: 3,
    status: 0,
    invoice_status: 0,
    design_status: 0,
    designer_id: null,
    designer: null,
    invoice_designer: null,
};

const designerUser: AuthUser = {
    id: 'u-1',
    name: 'Dewi',
    username: 'dewi',
    email: null,
    role: 'designer',
    phone: null,
    address: null,
    branch: null,
    must_change_password: false,
    last_login_at: null,
};

const ownerUser: AuthUser = {
    ...designerUser,
    id: 'u-9',
    name: 'Pak Budi',
    username: 'owner',
    role: 'owner',
};

const claimant = { id: 'u-1', name: 'Dewi' };

function pageOf(items: DesignQueueItem[]) {
    return {
        data: items,
        links: { first: null, last: null, prev: null, next: null },
        meta: { current_page: 1, last_page: 1, per_page: 20, total: items.length },
    };
}

function elementsOf(root: MiniElement): MiniElement[] {
    return [
        root,
        ...root.childNodes
            .filter((child): child is MiniElement => child instanceof MiniElement)
            .flatMap(elementsOf),
    ];
}

describe('DesignQueuePage row overflow actions', () => {
    let dom: MiniDom;
    let container: MiniElement;
    let root: Root;
    let createRootFn: typeof import('react-dom/client').createRoot;
    let queryClient: QueryClient;

    beforeAll(async () => {
        dom = installMiniDom();
        const reactDomClient = await import('react-dom/client');
        createRootFn = reactDomClient.createRoot;
    });

    beforeEach(() => {
        state.user = ownerUser;
        state.items = [];
        state.api.designQueue.mockReset().mockImplementation(async () => pageOf(state.items));
        state.api.updateDesignStatus.mockReset().mockResolvedValue({ order: {} });
        state.api.claimDesign.mockReset().mockResolvedValue({ order: {} });
        state.api.releaseDesign.mockReset().mockResolvedValue({ order: {} });
        queryClient = new QueryClient({
            defaultOptions: { queries: { retry: false, staleTime: Infinity } },
        });
        container = dom.createContainer();
        root = createRootFn(container as unknown as Element);
    });

    afterEach(async () => {
        await act(async () => {
            root.unmount();
        });
        container.remove();
        for (const child of [...dom.document.body.childNodes]) {
            dom.document.body.removeChild(child);
        }
        vi.restoreAllMocks();
    });

    async function mount(items: DesignQueueItem[]): Promise<void> {
        state.items = items;
        queryClient.setQueryData(['design', 'queue', '', '', '', '', 1], pageOf(items));

        await act(async () => {
            root.render(
                <QueryClientProvider client={queryClient}>
                    <MemoryRouter initialEntries={['/designer/designs']}>
                        <DesignQueuePage />
                    </MemoryRouter>
                </QueryClientProvider>
            );
        });
    }

    function findTrigger(): MiniElement {
        const trigger = elementsOf(container).find(
            (element) => element.getAttribute('aria-haspopup') === 'menu'
        );
        expect(trigger, 'overflow trigger').toBeDefined();

        return trigger!;
    }

    function menuItems(): MiniElement[] {
        return elementsOf(dom.document.body as unknown as MiniElement).filter(
            (element) => element.getAttribute('role') === 'menuitem'
        );
    }

    function findMenuItem(label: string): MiniElement {
        const item = menuItems().find((element) => element.textContent.trim() === label);
        expect(item, `menuitem ${label}`).toBeDefined();

        return item!;
    }

    async function openMenu(): Promise<void> {
        await act(async () => {
            clickElement(findTrigger());
        });
    }

    async function clickMenuItem(label: string): Promise<void> {
        await act(async () => {
            clickElement(findMenuItem(label));
        });
    }

    function findButtonInBody(text: string): MiniElement {
        const button = elementsOf(dom.document.body as unknown as MiniElement).find(
            (element) => element.localName === 'button' && element.textContent.trim() === text
        );
        expect(button, `button ${text}`).toBeDefined();

        return button!;
    }

    async function confirmRelease(): Promise<void> {
        await act(async () => {
            clickElement(findButtonInBody('Lepas'));
        });
        await act(async () => {
            await new Promise((resolve) => setTimeout(resolve, 0));
        });
    }

    function bodyText(): string {
        return (dom.document.body as unknown as MiniElement).textContent;
    }

    it('offers Lepas only in the overflow menu to the owner on claimed rows at every design status', async () => {
        for (const status of [0, 1, 2]) {
            state.api.releaseDesign.mockClear();
            await mount([{ ...baseItem, design_status: status, designer_id: 'u-1', designer: claimant }]);

            expect(
                elementsOf(container).filter(
                    (element) =>
                        element.localName === 'button'
                        && element.getAttribute('aria-label') === 'Lepas INV-001 Spanduk Flexy'
                )
            ).toHaveLength(0);

            await openMenu();
            const lepas = findMenuItem('Lepas');
            expect(lepas.className).toContain('text-error');

            await clickMenuItem('Lepas');
            await confirmRelease();

            expect(state.api.releaseDesign).toHaveBeenCalledWith('order-1');
        }
    });

    it('offers Lepas when the claimant user no longer resolves and gates on designer_id', async () => {
        await mount([{ ...baseItem, design_status: 1, designer_id: 'u-deleted', designer: null }]);

        await openMenu();
        expect(findMenuItem('Lepas')).toBeDefined();

        await mount([{ ...baseItem, design_status: 1, designer_id: null, designer: claimant }]);

        // Only Setujui remains: single visible icon, no overflow trigger at all.
        expect(
            elementsOf(container).some(
                (element) => element.getAttribute('aria-haspopup') === 'menu'
            )
        ).toBe(false);
        expect(
            elementsOf(container).some(
                (element) => element.getAttribute('aria-label') === 'Setujui INV-001 Spanduk Flexy'
            )
        ).toBe(true);
    });

    it('reports the release notice and the approval-cancelled variant', async () => {
        await mount([{ ...baseItem, designer_id: 'u-1', designer: claimant }]);

        await openMenu();
        await clickMenuItem('Lepas');
        await confirmRelease();

        expect(bodyText()).toContain('Klaim desain dilepas. Pesanan kembali ke antrean.');
    });

    it('shows the approval-cancelled notice for an approved row', async () => {
        await mount([
            { ...baseItem, design_status: 2, designer_id: 'u-1', designer: claimant },
        ]);

        await openMenu();
        await clickMenuItem('Lepas');
        await confirmRelease();

        expect(bodyText()).toContain(
            'Persetujuan desain dibatalkan. Pesanan kembali ke antrean menunggu desain.'
        );
    });

    it('invalidates and reports an error when release fails', async () => {
        state.api.releaseDesign.mockRejectedValueOnce(new Error('Gagal lepas'));
        await mount([{ ...baseItem, designer_id: 'u-1', designer: claimant }]);

        await openMenu();
        await clickMenuItem('Lepas');
        await confirmRelease();

        expect(bodyText()).toContain('Gagal lepas');
    });

    it('keeps Lepas busy while the release mutation is pending until it settles', async () => {
        let resolveRelease: (value: { order: Record<string, never> }) => void = () => undefined;
        state.api.releaseDesign.mockImplementationOnce(
            () =>
                new Promise<{ order: Record<string, never> }>((resolve) => {
                    resolveRelease = resolve;
                })
        );
        await mount([{ ...baseItem, designer_id: 'u-1', designer: claimant }]);

        await openMenu();
        await clickMenuItem('Lepas');
        await confirmRelease();

        await openMenu();
        const pendingItem = findMenuItem('Lepas');
        expect(pendingItem.getAttribute('aria-busy')).toBe('true');

        await act(async () => {
            resolveRelease({ order: {} });
            await new Promise((resolve) => setTimeout(resolve, 0));
        });

        // The menu is still open; the item re-renders without the busy state.
        expect(findMenuItem('Lepas').getAttribute('aria-busy')).toBeNull();
    });

    it('offers Lepas to the claimant designer on an unstarted, in-progress claim', async () => {
        state.user = designerUser;
        await mount([
            { ...baseItem, status: 0, design_status: 1, designer_id: 'u-1', designer: claimant },
        ]);

        await openMenu();
        await clickMenuItem('Lepas');
        await confirmRelease();

        expect(state.api.releaseDesign).toHaveBeenCalledWith('order-1');
    });

    it('renders the WhatsApp ACC link icon with the wa.me URL', async () => {
        await mount([
            { ...baseItem, design_status: 1, customer_phone: '081234567890' },
        ]);

        // Setujui + ACC Desain are the first two actions: both render as visible icons.
        const item = elementsOf(container).find(
            (element) => element.getAttribute('aria-label') === 'ACC Desain'
        );
        expect(item, 'ACC Desain link').toBeDefined();
        const href = item!.getAttribute('href') ?? '';

        expect(item!.localName).toBe('a');
        expect(href).toContain('https://wa.me/6281234567890?text=');
        expect(decodeURIComponent(href.split('?text=')[1] ?? '')).toContain('INV-001');
        expect(item!.getAttribute('target')).toBe('_blank');
    });
});
