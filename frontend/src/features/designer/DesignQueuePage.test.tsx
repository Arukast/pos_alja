import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { type ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { api } from '../../api/queries';
import type { DesignQueueItem, Order } from '../../api/types';
import type { AuthUser } from '../../auth/types';
import { formatDate } from '../../lib/dates';
import { releaseDescription } from './designQueueCopy';
import { DesignQueuePage } from './DesignQueuePage';

type ButtonProps = { children?: ReactNode; 'aria-label'?: string; onClick?: () => void; [key: string]: unknown };
type CapturedConfirmProps = {
    open: boolean;
    onClose: () => void;
    onConfirm: () => void;
    title: string;
    description?: string;
    confirmLabel: string;
};
type Notice = { message: string; tone: string };
type MutationConfig = {
    mutationFn: (variables: unknown) => Promise<unknown>;
    onSuccess?: (data: unknown, variables: unknown) => void;
    onError?: (error: unknown, variables: unknown) => void;
    onSettled?: () => void;
};

const auth: { current: AuthUser | null } = { current: null };
const buttons: ButtonProps[] = [];
const confirmProps: CapturedConfirmProps[] = [];
const mutations: MutationConfig[] = [];
const notices: Notice[] = [];
const mutationState = { isPending: false };
const stateOverrides = new Map<number, unknown>();
let useStateCalls = 0;

vi.mock('react', async (importOriginal) => {
    const actual = await importOriginal<typeof import('react')>();

    return {
        ...actual,
        useState: <T,>(initial: T) => {
            const index = useStateCalls++;
            const value = stateOverrides.has(index) ? (stateOverrides.get(index) as T) : initial;
            const [, setValue] = actual.useState<T>(value);

            return [
                value,
                (next: T | ((previous: T) => T)) => {
                    const resolved = typeof next === 'function'
                        ? (next as (previous: T) => T)(value)
                        : next;

                    stateOverrides.set(index, resolved);
                    if (typeof resolved === 'object' && resolved !== null && 'message' in resolved && 'tone' in resolved) {
                        notices.push({ message: String(resolved.message), tone: String(resolved.tone) });
                    }

                    return setValue(resolved);
                },
            ];
        },
    };
});

vi.mock('@tanstack/react-query', async (importOriginal) => {
    const actual = await importOriginal<typeof import('@tanstack/react-query')>();

    return {
        ...actual,
        useMutation: (config: MutationConfig) => {
            mutations.push(config);
            return {
                mutate: (variables: unknown) => {
                    void config.mutationFn(variables).then(
                        (data) => config.onSuccess?.(data, variables),
                        (error) => config.onError?.(error, variables),
                    );
                },
                isPending: mutationState.isPending,
                variables: undefined,
            };
        },
    };
});

vi.mock('../../auth/useAuth', () => ({
    useAuth: () => ({ user: auth.current, loading: false, login: vi.fn(), logout: vi.fn(), refresh: vi.fn() }),
}));

vi.mock('../../api/queries', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../../api/queries')>();

    return {
        ...actual,
        api: {
            ...actual.api,
            updateDesignStatus: vi.fn().mockResolvedValue({ order: {} }),
            claimDesign: vi.fn().mockResolvedValue({ order: {} }),
            releaseDesign: vi.fn().mockResolvedValue({ order: {} }),
        },
    };
});

vi.mock('../../components/ui/Button', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../../components/ui/Button')>();

    return {
        ...actual,
        Button: (props: ButtonProps) => {
            buttons.push(props);
            return (actual.Button as (props: ButtonProps) => ReactNode)(props);
        },
    };
});

vi.mock('../../components/ui/ConfirmDialog', () => ({
    ConfirmDialog: (props: CapturedConfirmProps) => {
        confirmProps.push(props);
        return <div>{props.title}{props.description}</div>;
    },
}));

const baseItem: DesignQueueItem = {
    id: 'order-1',
    invoice_number: 'INV-001',
    customer_name: 'Toko Sinar',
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

function renderQueue(items: DesignQueueItem[] = [baseItem]): string {
    useStateCalls = 0;
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    queryClient.setQueryData(['design', 'queue', '', '', '', '', 1], {
        data: items,
        links: { first: null, last: null, prev: null, next: null },
        meta: { current_page: 1, last_page: 1, per_page: 20, total: items.length },
    });

    return renderToStaticMarkup(
        <QueryClientProvider client={queryClient}>
            <MemoryRouter initialEntries={['/designer/designs']}>
                <DesignQueuePage />
            </MemoryRouter>
        </QueryClientProvider>
    );
}

function designer(id = 'u-1'): AuthUser {
    return {
        id,
        name: 'Dewi',
        username: 'dewi',
        email: null,
        role: 'designer',
        phone: null,
        address: null,
        branch: null,
        must_change_password: false,
    };
}

function owner(): AuthUser {
    return { ...designer('u-9'), id: 'u-9', name: 'Pak Budi', username: 'owner', role: 'owner' };
}

function button(label: string) {
    const found = buttons.find((props) => props['aria-label'] === label || props.children === label);

    expect(found, `button ${label}`).toBeDefined();

    return found!;
}

describe('DesignQueuePage', () => {
    beforeEach(() => {
        auth.current = null;
        buttons.length = 0;
        confirmProps.length = 0;
        mutations.length = 0;
        notices.length = 0;
        mutationState.isPending = false;
        stateOverrides.clear();
        vi.mocked(api.updateDesignStatus).mockReset().mockResolvedValue({ order: {} as Order });
        vi.mocked(api.claimDesign).mockReset().mockResolvedValue({ order: {} as Order });
        vi.mocked(api.releaseDesign).mockReset().mockResolvedValue({ order: {} as Order });
    });

    afterEach(() => {
        vi.restoreAllMocks();
    });

    it('renders the design queue rows with status and priority but no money columns', () => {
        const html = renderQueue();

        expect(html).toContain('INV-001');
        expect(html).toContain('spanduk_toko.pdf');
        expect(html).toContain('>Prioritas<');
        expect(html).toContain('>Pembayaran<');
        expect(html).toContain('Belum Dibayar');
        expect(html).toContain('Menunggu Desain');
        expect(html).toContain('Mulai');
        expect(html).not.toContain('Rp');
        expect(html).not.toContain('Harga');
        expect(html).not.toContain('Subtotal');
    });

    it('shows the paid invoice badge on a queue row', () => {
        const html = renderQueue([{ ...baseItem, id: 'order-paid', invoice_status: 2 }]);

        expect(html).toContain('Lunas');
        expect(html).not.toContain('Belum Dibayar');
    });

    it('keeps the product name and quantity in the compact card row', () => {
        const html = renderQueue();

        expect(html).toContain('Spanduk Flexy');
        expect(html).toContain('Jml: 1');
    });

    it('shows the product as truncated text and the file as a proof card in item and mobile lines', () => {
        const html = renderQueue();

        // Product stays its own text node, truncated with a full title.
        expect(html).toContain('title="Spanduk Flexy"');
        expect(html).toContain('text-ellipsis');
        expect(html).toContain('whitespace-nowrap');
        // File renders as a compact.FileProofCard (badge + title) in both lines.
        // Mobile line wraps the block card in a block div, not a span.
        expect(html).toContain('<div class="mt-1 block lg:hidden">');
        expect(html).not.toContain('<span class="mt-1 block lg:hidden"><div');
        expect(html).toContain('>PDF<');
        expect(html).toContain('title="spanduk_toko.pdf"');
        expect(html.match(/spanduk_toko\.pdf/g)).toHaveLength(4);
        // Desktop+mobile truncated titles/text plus both action-label copies.
        expect(html.match(/Spanduk Flexy/g)).toHaveLength(6);
        // Product precedes the file in the desktop item cell.
        expect(html.indexOf('Spanduk Flexy')).toBeLessThan(
            html.indexOf('spanduk_toko.pdf', html.indexOf('max-w-[10rem]'))
        );
        // Invoice and quantity stay fully visible, never wrapped in truncation.
        expect(html).not.toContain('title="INV-001"');
        expect(html).toContain('>INV-001<');
        expect(html).toContain('Jml: 1');
    });

    it('shows only the file proof card when there is no product name', () => {
        const html = renderQueue([{ ...baseItem, product_name: null }]);

        expect(html).toContain('>PDF<');
        expect(html).toContain('title="spanduk_toko.pdf"');
        // Two cards (title+visible each) plus both action-label copies.
        expect(html.match(/spanduk_toko\.pdf/g)).toHaveLength(6);
    });

    it('shows the product without a file badge when no file is attached', () => {
        const html = renderQueue([{ ...baseItem, file_name: null }]);

        expect(html).toContain('Spanduk Flexy');
        expect(html).not.toContain('>PDF<');
    });

    it('offers the status filter with the actionable default', () => {
        const html = renderQueue();

        expect(html).toContain('Menunggu &amp; Sedang Desain');
        expect(html).toMatch(/<option value="0">Menunggu Desain<\/option>/);
        expect(html).toMatch(/<option value="1">Sedang Desain<\/option>/);
        expect(html).toMatch(/<option value="2">Disetujui<\/option>/);
    });

    it('shows the action that matches each design status', () => {
        const html = renderQueue([
            { ...baseItem, id: 'order-1', design_status: 0 },
            { ...baseItem, id: 'order-2', invoice_number: 'INV-002', design_status: 1 },
            { ...baseItem, id: 'order-3', invoice_number: 'INV-003', design_status: 2 },
        ]);

        expect(html).toContain('Mulai');
        expect(html).toContain('Setujui');
        expect(html).toContain('Revisi');
    });

    it('lets a designer claim a waiting row instead of starting it directly', () => {
        auth.current = designer();
        const html = renderQueue();

        expect(html).toContain('Ambil Desain');
        expect(html).not.toContain('>Mulai<');

        button('Ambil desain INV-001 Spanduk Flexy').onClick?.();
        expect(api.claimDesign).toHaveBeenCalledWith('order-1');
    });

    it('lets a designer adopt an unclaimed in-progress row without offering approval', () => {
        auth.current = designer();
        const html = renderQueue([{ ...baseItem, design_status: 1 }]);

        expect(html).toContain('Ambil Desain');
        expect(html).not.toContain('Setujui');

        button('Ambil desain INV-001 Spanduk Flexy').onClick?.();
        expect(api.claimDesign).toHaveBeenCalledWith('order-1');
    });

    it('hides designer actions on a row claimed by another designer', () => {
        auth.current = designer();
        const html = renderQueue([
            { ...baseItem, design_status: 1, designer_id: 'u-2', designer: { id: 'u-2', name: 'Sari' } },
        ]);

        expect(html).toContain('Dikerjakan oleh Sari');
        expect(html).not.toContain('Setujui');
        expect(html).not.toContain('Revisi');
        expect(html).not.toContain('Ambil Desain');
    });

    it('shows a locked notice when the claimant record is missing', () => {
        auth.current = designer();
        const html = renderQueue([{ ...baseItem, design_status: 1, designer_id: 'u-2' }]);

        expect(html).toContain('Dikerjakan oleh');
        expect(html).not.toContain('Ambil Desain');
        expect(html).not.toContain('Setujui');
    });

    it('keeps approval and revision for the claimant designer', () => {
        auth.current = designer();
        const claimant = { id: 'u-1', name: 'Dewi' };

        expect(renderQueue([{ ...baseItem, design_status: 1, designer_id: 'u-1', designer: claimant }])).toContain('Setujui');
        expect(renderQueue([{ ...baseItem, design_status: 2, designer_id: 'u-1', designer: claimant }])).toContain('Revisi');
    });

    it('offers Lepas to the owner on claimed rows at every design status', () => {
        auth.current = owner();
        const claimed = { id: 'u-1', name: 'Dewi' };

        for (const status of [0, 1, 2]) {
            buttons.length = 0;
            const html = renderQueue([{ ...baseItem, design_status: status, designer_id: 'u-1', designer: claimed }]);

            expect(html).toContain('Lepas');
            button('Lepas INV-001 Spanduk Flexy').onClick?.();
            renderQueue([{ ...baseItem, design_status: status, designer_id: 'u-1', designer: claimed }]);
            confirmProps.at(-1)!.onConfirm();
            expect(api.releaseDesign).toHaveBeenCalledWith('order-1');
        }
    });

    it('offers Lepas even when the claimant user no longer resolves', () => {
        auth.current = owner();
        const html = renderQueue([{ ...baseItem, design_status: 1, designer_id: 'u-2' }]);

        expect(html).toContain('Lepas');
        expect(button('Lepas INV-001 Spanduk Flexy')).toBeDefined();
    });

    it('gates Lepas on designer_id instead of a stale claimant name', () => {
        auth.current = owner();

        const staleNameRow = renderQueue([
            { ...baseItem, design_status: 1, designer_id: null, designer: { id: 'u-1', name: 'Dewi' } },
        ]);
        expect(staleNameRow).toContain('Setujui');
        expect(buttons.some((props) => props['aria-label']?.startsWith('Lepas '))).toBe(false);

        buttons.length = 0;
        const html = renderQueue([
            { ...baseItem, design_status: 1, designer_id: 'u-deleted', designer: null },
        ]);
        expect(html).toContain('Lepas');

        button('Lepas INV-001 Spanduk Flexy').onClick?.();
        renderQueue([{ ...baseItem, design_status: 1, designer_id: 'u-deleted', designer: null }]);
        confirmProps.at(-1)!.onConfirm();
        expect(api.releaseDesign).toHaveBeenCalledWith('order-1');
    });

    it('shows the claimant and the invoice submitter identities', () => {
        auth.current = owner();
        const html = renderQueue([
            {
                ...baseItem,
                designer_id: 'u-1',
                designer: { id: 'u-1', name: 'Dewi' },
                invoice_designer: { id: 'u-3', name: 'Andi' },
            },
        ]);

        expect(html).not.toContain('>Desainer</th>');
        expect(html).toContain('aria-label="Urutkan Status Desain"');
        expect(html).toContain('Diinput oleh Andi');
        expect(html).toContain('Desainer: Dewi');
        expect(html).toContain('Diinput oleh: Andi');
        expect(html.indexOf('Spanduk Flexy')).toBeLessThan(html.indexOf('spanduk_toko.pdf', html.indexOf('max-w-[10rem]')));
    });

    it('hides the claimant line when the claimant is also the invoice submitter', () => {
        auth.current = owner();
        const html = renderQueue([
            {
                ...baseItem,
                designer_id: 'u-1',
                designer: { id: 'u-1', name: 'Dewi' },
                invoice_designer: { id: 'u-1', name: 'Dewi' },
            },
        ]);

        expect(html).not.toContain('Desainer: Dewi');
        expect(html).toContain('Diinput oleh: Dewi');
    });

    it('describes the product and invoice in the release confirmation', () => {
        expect(releaseDescription(baseItem, { name: 'Dewi' })).toBe(
            'Desain Spanduk Flexy pada INV-001 akan dilepas dan pesanan kembali ke antrean menunggu desain. Desainer: Dewi.'
        );
    });

    it('uses a neutral claimant label when the claimant has no name', () => {
        const expected =
            'Desain Spanduk Flexy pada INV-001 akan dilepas dan pesanan kembali ke antrean menunggu desain. Desainer: desainer lain.';

        expect(releaseDescription(baseItem, null)).toBe(expected);
        expect(releaseDescription(baseItem)).toBe(expected);
    });

    it('warns that release cancels approval on an approved row', () => {
        expect(releaseDescription({ ...baseItem, design_status: 2 }, { name: 'Dewi' })).toBe(
            'Desain pada INV-001 sudah disetujui; melepasnya membatalkan persetujuan dan mengembalikan pesanan ke antrean. Desainer: Dewi.'
        );
    });

    it('labels a row with the product name when no file is attached', () => {
        auth.current = designer();
        renderQueue([{ ...baseItem, file_name: null }]);

        expect(button('Ambil desain INV-001 Spanduk Flexy')).toBeDefined();
    });

    it('invalidates design queries and reports the error when a claim conflicts', async () => {
        auth.current = designer();
        const invalidate = vi.spyOn(QueryClient.prototype, 'invalidateQueries');
        vi.mocked(api.claimDesign).mockRejectedValueOnce(new Error('Desain sudah diambil.'));

        renderQueue();
        button('Ambil desain INV-001 Spanduk Flexy').onClick?.();

        await vi.waitFor(() => expect(notices.at(-1)?.message).toBe('Desain sudah diambil.'));
        expect(notices.at(-1)?.tone).toBe('error');
        expect(invalidate).toHaveBeenCalledWith({ queryKey: ['design'] });
    });

    it('invalidates design queries when an update or release fails', async () => {
        auth.current = owner();
        const invalidate = vi.spyOn(QueryClient.prototype, 'invalidateQueries');
        vi.mocked(api.updateDesignStatus).mockRejectedValueOnce(new Error('Gagal update'));
        vi.mocked(api.releaseDesign).mockRejectedValueOnce(new Error('Gagal lepas'));
        const claimed = [{ ...baseItem, design_status: 0, designer_id: 'u-1', designer: { id: 'u-1', name: 'Dewi' } }];

        renderQueue(claimed);
        button('Mulai INV-001 Spanduk Flexy').onClick?.();
        await vi.waitFor(() => expect(notices.at(-1)?.message).toBe('Gagal update'));

        button('Lepas INV-001 Spanduk Flexy').onClick?.();
        renderQueue(claimed);
        confirmProps.at(-1)!.onConfirm();
        await vi.waitFor(() => expect(notices.at(-1)?.message).toBe('Gagal lepas'));

        expect(invalidate).toHaveBeenCalledTimes(2);
        expect(invalidate).toHaveBeenCalledWith({ queryKey: ['design'] });
    });

    it('reports both claim notices from the mutation callbacks', async () => {
        auth.current = designer();

        renderQueue();
        button('Ambil desain INV-001 Spanduk Flexy').onClick?.();
        await vi.waitFor(() => expect(notices.at(-1)?.message).toBe(
            'Desain diambil. Status berubah menjadi Sedang Desain.'
        ));

        renderQueue([{ ...baseItem, id: 'order-2', invoice_number: 'INV-002', design_status: 1 }]);
        button('Ambil desain INV-002 Spanduk Flexy').onClick?.();
        await vi.waitFor(() => expect(notices.at(-1)?.message).toBe(
            'Desain diambil. Pesanan kini terkunci untuk Anda.'
        ));
        expect(notices.at(-1)?.tone).toBe('success');
    });

    it('reports the release notice from the mutation callback', async () => {
        auth.current = owner();

        renderQueue([{ ...baseItem, designer_id: 'u-1', designer: { id: 'u-1', name: 'Dewi' } }]);
        button('Lepas INV-001 Spanduk Flexy').onClick?.();
        renderQueue([{ ...baseItem, designer_id: 'u-1', designer: { id: 'u-1', name: 'Dewi' } }]);
        confirmProps.at(-1)!.onConfirm();

        await vi.waitFor(() => expect(notices.at(-1)?.message).toBe(
            'Klaim desain dilepas. Pesanan kembali ke antrean.'
        ));
        expect(notices.at(-1)?.tone).toBe('success');
    });

    it('reports that approval was cancelled when releasing an approved row', async () => {
        auth.current = owner();
        const claimed = [{ ...baseItem, design_status: 2, designer_id: 'u-1', designer: { id: 'u-1', name: 'Dewi' } }];

        renderQueue(claimed);
        button('Lepas INV-001 Spanduk Flexy').onClick?.();
        renderQueue(claimed);
        confirmProps.at(-1)!.onConfirm();

        await vi.waitFor(() => expect(notices.at(-1)?.message).toBe(
            'Persetujuan desain dibatalkan. Pesanan kembali ke antrean menunggu desain.'
        ));
    });

    it('reports both design status notices from the mutation callbacks', async () => {
        renderQueue([
            { ...baseItem, design_status: 0 },
            { ...baseItem, id: 'order-2', invoice_number: 'INV-002', design_status: 1 },
        ]);
        button('Mulai INV-001 Spanduk Flexy').onClick?.();
        await vi.waitFor(() => expect(notices.at(-1)?.message).toBe('Desain mulai dikerjakan.'));

        button('Setujui INV-002 Spanduk Flexy').onClick?.();
        await vi.waitFor(() => expect(notices.at(-1)?.message).toBe('Desain disetujui.'));
        expect(notices.at(-1)?.tone).toBe('success');
    });

    it('leads action labels with the product name when a file is attached', () => {
        auth.current = designer();
        renderQueue();

        expect(button('Ambil desain INV-001 Spanduk Flexy')).toBeDefined();
        expect(buttons.some((props) => props['aria-label'] === 'Ambil desain INV-001 spanduk_toko.pdf')).toBe(false);
    });

    it('does not offer Ambil Desain to the claimant at status 0', () => {
        auth.current = designer();
        const html = renderQueue([
            { ...baseItem, design_status: 0, designer_id: 'u-1', designer: { id: 'u-1', name: 'Dewi' } },
        ]);

        expect(html).not.toContain('Ambil Desain');
        expect(html).not.toContain('Setujui');
    });

    it('keeps the release target for the row loading state until the mutation settles', () => {
        auth.current = owner();
        const claimed = [{ ...baseItem, designer_id: 'u-1', designer: { id: 'u-1', name: 'Dewi' } }];

        buttons.length = 0;
        renderQueue(claimed);
        button('Lepas INV-001 Spanduk Flexy').onClick?.();

        buttons.length = 0;
        renderQueue(claimed);
        confirmProps.at(-1)!.onConfirm();

        mutationState.isPending = true;
        buttons.length = 0;
        renderQueue(claimed);
        expect(button('Lepas INV-001 Spanduk Flexy').loading).toBe(true);
        expect(confirmProps.at(-1)!.open).toBe(false);

        mutations.at(-1)!.onSettled?.();
        mutationState.isPending = false;
        buttons.length = 0;
        renderQueue(claimed);
        expect(button('Lepas INV-001 Spanduk Flexy').loading).toBe(false);
    });

    it('offers Lepas to the claimant designer on an unstarted, in-progress claim', () => {
        auth.current = designer();
        const claimed = {
            ...baseItem,
            status: 0,
            design_status: 1,
            designer_id: 'u-1',
            designer: { id: 'u-1', name: 'Dewi' },
        };

        renderQueue([claimed]);
        button('Lepas INV-001 Spanduk Flexy').onClick?.();
        renderQueue([claimed]);
        confirmProps.at(-1)!.onConfirm();
        expect(api.releaseDesign).toHaveBeenCalledWith('order-1');
    });

    it('hides Lepas from the claimant once production starts or the design is approved', () => {
        auth.current = designer();
        const base = {
            ...baseItem,
            design_status: 1,
            designer_id: 'u-1',
            designer: { id: 'u-1', name: 'Dewi' },
        };

        renderQueue([{ ...base, status: 1 }]);
        expect(buttons.some((props) => props['aria-label']?.startsWith('Lepas '))).toBe(false);

        buttons.length = 0;
        renderQueue([{ ...base, status: 0, design_status: 2 }]);
        expect(buttons.some((props) => props['aria-label']?.startsWith('Lepas '))).toBe(false);
    });

    it('keeps Lepas hidden from a designer on another designers claim', () => {
        auth.current = designer();
        const html = renderQueue([
            { ...baseItem, design_status: 1, designer_id: 'u-2', designer: { id: 'u-2', name: 'Sari' } },
        ]);

        expect(html).toContain('Dikerjakan oleh Sari');
        expect(buttons.some((props) => props['aria-label']?.startsWith('Lepas '))).toBe(false);
    });

    it('shows the branch-neutral design queue subtitle', () => {
        const html = renderQueue();

        expect(html).toContain('Antrean desain diurutkan berdasarkan prioritas dan tenggat.');
    });
});

describe('DesignQueuePage effective deadline and WhatsApp ACC', () => {
    it('renders the effective deadline override instead of the stored item deadline', () => {
        const html = renderQueue([
            { ...baseItem, deadline: '2026-12-02', effective_deadline: '2026-11-28' },
        ]);

        expect(html).toContain(formatDate('2026-11-28'));
        expect(html).not.toContain(formatDate('2026-12-02'));
    });

    it('falls back to the stored deadline when effective_deadline is absent or null', () => {
        const html = renderQueue([
            { ...baseItem, deadline: '2026-12-02', effective_deadline: null },
        ]);

        expect(html).toContain(formatDate('2026-12-02'));
    });

    it('renders a WhatsApp ACC link for in-progress designs when the customer has a phone', () => {
        const html = renderQueue([
            {
                ...baseItem,
                design_status: 1,
                customer_phone: '081234567890',
            },
        ]);
        const match = /https:\/\/wa\.me\/6281234567890\?text=([^"]+)/.exec(html);

        expect(html).toContain('target="_blank"');
        expect(html).toContain('rel="noopener noreferrer"');
        expect(html).toContain('ACC Desain');
        expect(match).not.toBeNull();
        const message = decodeURIComponent(match![1]);

        expect(message).toContain('INV-001');
        expect(message).toContain('Toko Sinar');
        expect(message).toContain('Spanduk Flexy');
    });

    it('uses the file name in the ACC message when there is no product name', () => {
        const html = renderQueue([
            {
                ...baseItem,
                product_name: null,
                design_status: 1,
                customer_phone: '081234567890',
            },
        ]);
        const match = /https:\/\/wa\.me\/6281234567890\?text=([^"]+)/.exec(html);

        expect(match).not.toBeNull();
        expect(decodeURIComponent(match![1])).toContain('spanduk_toko.pdf');
    });

    it('hides the WhatsApp ACC link when the design is not in progress', () => {
        for (const designStatus of [0, 2]) {
            const html = renderQueue([
                { ...baseItem, design_status: designStatus, customer_phone: '081234567890' },
            ]);

            expect(html).not.toContain('https://wa.me/');
            expect(html).not.toContain('ACC Desain');
        }
    });

    it('hides the WhatsApp ACC link when the customer has no phone', () => {
        const html = renderQueue([
            { ...baseItem, design_status: 1, customer_phone: null },
        ]);

        expect(html).not.toContain('https://wa.me/');
        expect(html).not.toContain('ACC Desain');
    });
});
