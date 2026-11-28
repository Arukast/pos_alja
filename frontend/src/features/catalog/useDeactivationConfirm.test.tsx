import { type ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { beforeEach, describe, expect, it, vi } from 'vitest';

type CapturedConfirmProps = {
    open: boolean;
    onClose: () => void;
    onConfirm: () => void;
    title: string;
    description?: string;
    confirmLabel: string;
    children?: ReactNode;
};

type Guard = (wasActive: boolean, values: { is_active?: boolean }, save: () => void) => void;

const description = 'Data tetap tersimpan, tetapi tidak akan tersedia untuk pesanan baru sampai diaktifkan kembali.';

let confirmProps: CapturedConfirmProps;
let probeProps: { onClick?: Guard; children: ReactNode };
const stateWrites: unknown[] = [];

// SSR captures props before the state update, so record setter writes to see the transition.
vi.mock('react', async (importOriginal) => {
    const actual = await importOriginal<typeof import('react')>();

    return {
        ...actual,
        useState: (initial: unknown) => {
            const [value, setValue] = actual.useState(initial);

            return [
                value,
                (next: unknown) => {
                    stateWrites.push(next);
                    setValue(next);
                },
            ];
        },
    };
});

vi.mock('../../components/ui/ConfirmDialog', () => ({
    ConfirmDialog: (props: CapturedConfirmProps) => {
        confirmProps = props;

        return <div>{props.title}{props.description}</div>;
    },
}));

vi.mock('../../components/ui/Button', () => ({
    Button: (props: { onClick?: Guard; children: ReactNode }) => {
        probeProps = props;

        return <button type="button">{props.children}</button>;
    },
}));

import { Button } from '../../components/ui/Button';
import { useDeactivationConfirm } from './useDeactivationConfirm';

function Harness() {
    const { guard, dialog } = useDeactivationConfirm('kategori');

    return (
        <>
            <Button onClick={guard as unknown as () => void}>Simpan</Button>
            {dialog}
        </>
    );
}

describe('useDeactivationConfirm', () => {
    beforeEach(() => {
        confirmProps = undefined as unknown as CapturedConfirmProps;
        probeProps = undefined as unknown as { onClick?: Guard; children: ReactNode };
        stateWrites.length = 0;
        renderToStaticMarkup(<Harness />);
    });

    it('test_deactivating_save_waits_for_confirmation', () => {
        const save = vi.fn();

        probeProps.onClick!(true, { is_active: false }, save);

        expect(save).not.toHaveBeenCalled();
        expect(stateWrites).toContain(true);
        expect(confirmProps.description).toBe(description);
        expect(confirmProps.title).toBe('Nonaktifkan kategori?');
        expect(confirmProps.confirmLabel).toBe('Nonaktifkan');

        confirmProps.onConfirm();

        expect(save).toHaveBeenCalledTimes(1);
    });

    it('test_cancel_does_not_run_the_pending_save', () => {
        const save = vi.fn();

        probeProps.onClick!(true, { is_active: false }, save);
        confirmProps.onClose();

        expect(save).not.toHaveBeenCalled();
    });

    it.each([
        ['activation', false, true],
        ['saving an already inactive record', false, false],
        ['saving an active record without deactivating it', true, true],
    ])('test_%s_saves_immediately', (_label, wasActive, isActive) => {
        const save = vi.fn();

        probeProps.onClick!(wasActive, { is_active: isActive }, save);

        expect(save).toHaveBeenCalledTimes(1);
    });
});
