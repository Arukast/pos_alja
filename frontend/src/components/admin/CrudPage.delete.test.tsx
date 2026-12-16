import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { type ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { beforeEach, describe, expect, it, vi } from 'vitest';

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

function renderPage(extra: Record<string, unknown> = {}) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    client.setQueryData(['items', '', '', 1], {
        data: [row],
        links: { first: null, last: null, prev: null, next: null },
        meta: { current_page: 1, last_page: 1, per_page: 15, total: 1 },
    });

    renderToStaticMarkup(
        <QueryClientProvider client={client}>
            <CrudPage
                eyebrow="Admin"
                title="Daftar item"
                queryKey={['items']}
                queryFn={({ page }) => Promise.resolve({ data: [row], links: { first: null, last: null, prev: null, next: null }, meta: { current_page: page, last_page: 1, per_page: 15, total: 1 } })}
                columns={[{ header: 'Nama', cell: (item: Row) => item.name }]}
                fields={[{ key: 'name', label: 'Nama' }]}
                hideBanner
                {...extra}
            />
        </QueryClientProvider>
    );
}

function deleteButtonProps(): CapturedButtonProps {
    const button = buttonProps.find((props) => props.children === 'Hapus');

    if (!button) {
        throw new Error('Hapus button was not rendered');
    }

    return button;
}

describe('CrudPage delete confirmation', () => {
    beforeEach(() => {
        buttonProps.length = 0;
        mutates.length = 0;
        confirmProps = undefined as unknown as CapturedConfirmProps;
    });

    it('test_delete_button_does_not_remove_before_confirmation', () => {
        const remove = vi.fn().mockResolvedValue(undefined);
        renderPage({ remove });

        deleteButtonProps().onClick?.();

        expect(remove).not.toHaveBeenCalled();
        expect(confirmProps.title).toBe('Hapus item?');
        expect(confirmProps.description).toBe('Data yang dihapus tidak dapat dikembalikan.');
    });

    it('test_confirm_calls_remove_with_row_id', () => {
        const remove = vi.fn().mockResolvedValue(undefined);
        renderPage({ remove });

        deleteButtonProps().onClick?.();
        confirmProps.onConfirm();

        expect(remove).toHaveBeenCalledTimes(1);
        expect(remove).toHaveBeenCalledWith('r1');
    });

    it('test_cancel_does_not_remove', () => {
        const remove = vi.fn().mockResolvedValue(undefined);
        renderPage({ remove });

        deleteButtonProps().onClick?.();
        confirmProps.onClose();

        expect(remove).not.toHaveBeenCalled();
    });

    it('test_delete_button_uses_danger_outline_not_solid_danger', () => {
        const remove = vi.fn().mockResolvedValue(undefined);
        renderPage({ remove });

        expect(deleteButtonProps().variant).toBe('danger-outline');
    });

    it('test_delete_button_absent_without_remove', () => {
        renderPage();

        expect(buttonProps.some((props) => props.children === 'Hapus')).toBe(false);
    });
});
