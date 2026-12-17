import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { type ReactNode } from 'react';
import { act } from 'react';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';

import { clickElement, installMiniDom, type MiniDom, type MiniElement, type MiniNode } from '../../test/miniDom';

type CapturedButtonProps = {
    'aria-label'?: string;
    onClick?: () => void;
    children: ReactNode;
    [key: string]: unknown;
};

type CapturedConfirmProps = {
    open: boolean;
    onClose: () => void;
    onConfirm: () => void;
    title: string;
    description?: string;
    confirmLabel: string;
    loading?: boolean;
    children?: ReactNode;
};

type MutationConfig = { mutationFn: (variables: string) => Promise<unknown> };

const buttonProps: CapturedButtonProps[] = [];
const mutates: Array<ReturnType<typeof vi.fn>> = [];
let confirmProps: CapturedConfirmProps;

vi.mock('@tanstack/react-query', async (importOriginal) => {
    const actual = await importOriginal<typeof import('@tanstack/react-query')>();

    return {
        ...actual,
        useMutation: (config: MutationConfig) => {
            const mutate = vi.fn((variables: string) => config.mutationFn(variables));
            mutates.push(mutate);

            return { mutate, isPending: false };
        },
    };
});

vi.mock('../ui/Modal', () => ({
    Modal: ({ children, title }: { children: ReactNode; title: string }) => <div>{title}{children}</div>,
}));

vi.mock('../ui/Button', () => ({
    Button: (props: CapturedButtonProps) => {
        buttonProps.push(props);

        return (
            <button type="button" aria-label={props['aria-label']} onClick={props.onClick}>
                {props.children}
            </button>
        );
    },
}));

vi.mock('../ui/ConfirmDialog', () => ({
    ConfirmDialog: (props: CapturedConfirmProps) => {
        confirmProps = props;

        return <div>{props.title}{props.description}</div>;
    },
}));

import { CrudPage } from './CrudPage';

interface Row { id: string; name: string }
const row: Row = { id: 'r1', name: 'Spanduk' };

function walk(node: MiniNode, predicate: (element: MiniElement) => boolean): MiniElement[] {
    const matches: MiniElement[] = [];
    const queue: MiniNode[] = [node];

    while (queue.length > 0) {
        const current = queue.shift();

        if (!current) {
            continue;
        }

        if (current instanceof Object && 'tagName' in current && (current as MiniElement).localName) {
            const element = current as MiniElement;

            if (predicate(element)) {
                matches.push(element);
            }
        }

        queue.push(...current.childNodes);
    }

    return matches;
}

function textOf(element: MiniElement): string {
    return element.childNodes.map((child) => ('textContent' in child ? String(child.textContent ?? '') : '')).join('');
}

describe('CrudPage delete confirmation', () => {
    let dom: MiniDom;
    let container: MiniElement;
    let root: import('react-dom/client').Root;
    let createRootFn: typeof import('react-dom/client').createRoot;

    beforeAll(async () => {
        dom = installMiniDom();
        const reactDomClient = await import('react-dom/client');
        createRootFn = reactDomClient.createRoot;
    });

    beforeEach(() => {
        buttonProps.length = 0;
        mutates.length = 0;
        confirmProps = undefined as unknown as CapturedConfirmProps;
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
    });

    async function renderPage(extra: Record<string, unknown> = {}) {
        const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
        client.setQueryData(['items', '', '', 1], {
            data: [row],
            links: { first: null, last: null, prev: null, next: null },
            meta: { current_page: 1, last_page: 1, per_page: 15, total: 1 },
        });

        await act(async () => {
            root.render(
                <QueryClientProvider client={client}>
                    <CrudPage
                        eyebrow="Admin"
                        title="Daftar item"
                        queryKey={['items']}
                        queryFn={({ page }) => Promise.resolve({ data: [row], links: { first: null, last: null, prev: null, next: null }, meta: { current_page: page, last_page: 1, per_page: 15, total: 1 } })}
                        columns={[{ header: 'Nama', cell: (item: Row) => item.name }]}
                        fields={[{ key: 'name', label: 'Nama' }]}
                        hideBanner
                        {...(extra as object)}
                    />
                </QueryClientProvider>
            );
        });
    }

    function findTrigger(): MiniElement {
        const trigger = walk(container, (element) => element.getAttribute('aria-haspopup') === 'menu')[0];
        expect(trigger, 'overflow trigger').toBeDefined();
        return trigger;
    }

    function findMenuItem(label: string): MiniElement {
        const items = walk(dom.document.body, (element) => element.getAttribute('role') === 'menuitem');
        const item = items.find((element) => textOf(element).trim() === label);
        expect(item, `menuitem ${label}`).toBeDefined();
        return item!;
    }

    async function openDeleteMenu() {
        await act(async () => {
            clickElement(findTrigger());
        });
    }

    it('test_hapus_lives_only_in_the_overflow_menu_with_destructive_tokens', async () => {
        const remove = vi.fn().mockResolvedValue(undefined);
        await renderPage({ remove });

        expect(findTrigger().getAttribute('aria-label')).toBe('Aksi lainnya untuk Spanduk');
        expect(walk(dom.document.body, (element) => element.getAttribute('role') === 'menuitem')).toHaveLength(0);

        await openDeleteMenu();

        const hapus = findMenuItem('Hapus');
        expect(hapus.className).toContain('text-error');
        expect(buttonProps.some((props) => props.variant === 'danger-outline')).toBe(false);
    });

    it('test_delete_menuitem_does_not_remove_before_confirmation', async () => {
        const remove = vi.fn().mockResolvedValue(undefined);
        await renderPage({ remove });
        await openDeleteMenu();

        await act(async () => {
            clickElement(findMenuItem('Hapus'));
        });

        expect(remove).not.toHaveBeenCalled();
        expect(confirmProps.open).toBe(true);
        expect(confirmProps.title).toBe('Hapus Spanduk?');
        expect(confirmProps.description).toBe('Data yang dihapus tidak dapat dikembalikan.');
        expect(confirmProps.confirmLabel).toBe('Hapus');
    });

    it('test_confirm_calls_remove_with_row_id', async () => {
        const remove = vi.fn().mockResolvedValue(undefined);
        await renderPage({ remove });
        await openDeleteMenu();

        await act(async () => {
            clickElement(findMenuItem('Hapus'));
        });
        confirmProps.onConfirm();

        expect(remove).toHaveBeenCalledTimes(1);
        expect(remove).toHaveBeenCalledWith('r1');
    });

    it('test_cancel_does_not_remove', async () => {
        const remove = vi.fn().mockResolvedValue(undefined);
        await renderPage({ remove });
        await openDeleteMenu();

        await act(async () => {
            clickElement(findMenuItem('Hapus'));
        });
        confirmProps.onClose();

        expect(remove).not.toHaveBeenCalled();
    });

    it('test_no_overflow_trigger_without_remove', async () => {
        await renderPage();

        expect(walk(container, (element) => element.getAttribute('aria-haspopup') === 'menu')).toHaveLength(0);
    });
});
