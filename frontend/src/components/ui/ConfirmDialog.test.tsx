import { type ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { beforeEach, describe, expect, it, vi } from 'vitest';

type CapturedModalProps = {
    open: boolean;
    onClose: () => void;
    title: string;
    description?: string;
    children: ReactNode;
    footer?: ReactNode;
    size?: string;
    initialFocusSelector?: string;
};

type CapturedButtonProps = {
    variant?: string;
    loading?: boolean;
    disabled?: boolean;
    onClick?: () => void;
    children: ReactNode;
    [key: string]: unknown;
};

let modalProps: CapturedModalProps;
let buttonProps: CapturedButtonProps[];

vi.mock('./Modal', () => ({
    Modal: (props: CapturedModalProps) => {
        modalProps = props;

        return <div>{props.title}{props.description}{props.children}{props.footer}</div>;
    },
}));

vi.mock('./Button', () => ({
    Button: (props: CapturedButtonProps) => {
        buttonProps.push(props);

        return (
            <button
                type="button"
                data-variant={props.variant}
                disabled={props.disabled || props.loading}
                onClick={props.onClick}
            >
                {props.children}
            </button>
        );
    },
}));

import { ConfirmDialog, type ConfirmDialogProps } from './ConfirmDialog';

function renderDialog(props: Partial<ConfirmDialogProps> = {}): string {
    return renderToStaticMarkup(
        <ConfirmDialog
            open
            onClose={vi.fn()}
            onConfirm={vi.fn()}
            title="Hapus data ini?"
            description="Data yang dihapus tidak dapat dikembalikan."
            confirmLabel="Hapus"
            {...props}
        />
    );
}

describe('ConfirmDialog', () => {
    beforeEach(() => {
        buttonProps = [];
    });

    it('test_confirm_dialog_defaults_to_danger_and_focuses_cancel', () => {
        const html = renderDialog();

        expect(modalProps.size).toBe('sm');
        expect(modalProps.title).toBe('Hapus data ini?');
        expect(modalProps.description).toBe('Data yang dihapus tidak dapat dikembalikan.');
        expect(modalProps.initialFocusSelector).toBe('[data-confirm-cancel]');
        expect(buttonProps[0].variant).toBe('secondary');
        expect(buttonProps[0].children).toBe('Batal');
        expect(buttonProps[0]['data-confirm-cancel']).toBe('');
        expect(html).toContain('>Batal</button>');
        expect(buttonProps[1].variant).toBe('danger');
        expect(buttonProps[1].children).toBe('Hapus');
        expect(html).toContain('>Hapus</button>');
    });

    it('test_cancel_and_escape_close_without_confirming', () => {
        const onClose = vi.fn();
        const onConfirm = vi.fn();
        renderDialog({ onClose, onConfirm });

        buttonProps[0].onClick?.();
        modalProps.onClose();

        expect(onClose).toHaveBeenCalledTimes(2);
        expect(onConfirm).not.toHaveBeenCalled();
    });

    it('test_confirm_invokes_on_confirm', () => {
        const onClose = vi.fn();
        const onConfirm = vi.fn();
        renderDialog({ onClose, onConfirm });

        buttonProps[1].onClick?.();

        expect(onConfirm).toHaveBeenCalledTimes(1);
        expect(onClose).not.toHaveBeenCalled();
    });

    it('test_loading_disables_both_buttons', () => {
        const html = renderDialog({ loading: true });

        expect(html.match(/disabled/g)).toHaveLength(2);
        expect(buttonProps[0].disabled).toBe(true);
        expect(buttonProps[1].loading).toBe(true);
    });

    it('test_confirm_variant_primary_override_and_children', () => {
        const html = renderDialog({ confirmVariant: 'primary', children: <p>Alasan</p> });

        expect(buttonProps[1].variant).toBe('primary');
        expect(html).toContain('Alasan');
    });

    it('test_description_is_optional', () => {
        renderToStaticMarkup(
            <ConfirmDialog
                open
                onClose={vi.fn()}
                onConfirm={vi.fn()}
                title="Hapus data ini?"
                confirmLabel="Hapus"
            />
        );

        expect(modalProps.description).toBeUndefined();
    });
});
