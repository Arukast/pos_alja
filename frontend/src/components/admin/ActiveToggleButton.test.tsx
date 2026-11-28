import { type ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { beforeEach, describe, expect, it, vi } from 'vitest';

type CapturedButtonProps = {
    size?: string;
    variant?: string;
    loading?: boolean;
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

const ownerTitle = 'Nonaktifkan Budi?';
const ownerConsequence =
    'Pengguna akan langsung kehilangan akses pada permintaan berikutnya dan tidak dapat masuk sampai diaktifkan kembali.';

let buttonProps: CapturedButtonProps;
let confirmProps: CapturedConfirmProps;

vi.mock('../ui/Button', () => ({
    Button: (props: CapturedButtonProps) => {
        buttonProps = props;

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

import { ActiveToggleButton } from './ActiveToggleButton';

type RenderOptions = {
    active: boolean;
    pending?: boolean;
    confirmTitle?: string;
    confirmDescription?: string;
    ariaLabel?: string;
};

function renderToggle(options: RenderOptions) {
    const onClick = vi.fn();

    renderToStaticMarkup(
        <ActiveToggleButton
            active={options.active}
            pending={options.pending ?? false}
            confirmTitle={options.confirmTitle ?? ownerTitle}
            confirmDescription={options.confirmDescription ?? ownerConsequence}
            ariaLabel={options.ariaLabel ?? 'Ubah status pengguna'}
            onClick={onClick}
        />
    );

    return onClick;
}

describe('ActiveToggleButton', () => {
    beforeEach(() => {
        buttonProps = undefined as unknown as CapturedButtonProps;
        confirmProps = undefined as unknown as CapturedConfirmProps;
    });

    it('test_activation_calls_onclick_without_confirmation', () => {
        const onClick = renderToggle({ active: false });

        buttonProps.onClick?.();

        expect(onClick).toHaveBeenCalledTimes(1);
        expect(confirmProps.open).toBe(false);
    });

    it('test_deactivation_waits_for_confirmation_and_names_the_target', () => {
        const onClick = renderToggle({ active: true });

        buttonProps.onClick?.();

        expect(onClick).not.toHaveBeenCalled();
        expect(confirmProps.title).toBe(ownerTitle);
        expect(confirmProps.description).toBe(ownerConsequence);
        expect(confirmProps.confirmLabel).toBe('Nonaktifkan');
    });

    it('test_confirm_calls_onclick', () => {
        const onClick = renderToggle({ active: true });

        buttonProps.onClick?.();
        confirmProps.onConfirm();

        expect(onClick).toHaveBeenCalledTimes(1);
    });

    it('test_cancel_does_not_call_onclick', () => {
        const onClick = renderToggle({ active: true });

        buttonProps.onClick?.();
        confirmProps.onClose();

        expect(onClick).not.toHaveBeenCalled();
    });

    it('test_pending_is_forwarded_to_button_and_dialog', () => {
        renderToggle({ active: true, pending: true });

        expect(buttonProps.loading).toBe(true);
        expect(confirmProps.loading).toBe(true);
    });
});
