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

type MutationConfig = {
    mutationFn: () => Promise<unknown>;
    onSuccess: () => void;
    onError: (error: unknown) => void;
};

let buttonProps: CapturedButtonProps;
let confirmProps: CapturedConfirmProps;
let mutationConfig: MutationConfig;
let mutate: ReturnType<typeof vi.fn>;
let isPending: boolean;
let invalidateQueries: ReturnType<typeof vi.fn>;

const globalTitle = 'Nonaktifkan Vinyl secara global?';
const globalDescription =
    'Bahan tidak akan tersedia untuk pesanan baru di semua cabang sampai diaktifkan kembali.';
const branchTitle = 'Nonaktifkan bahan di cabang Cabang A?';
const branchDescription =
    'Bahan tidak akan tersedia untuk pesanan baru di cabang ini sampai diaktifkan kembali.';

vi.mock('@tanstack/react-query', () => ({
    useQueryClient: () => ({ invalidateQueries }),
    useMutation: (config: MutationConfig) => {
        mutationConfig = config;

        return { mutate, isPending };
    },
}));

vi.mock('../../api/queries', () => ({
    api: {
        admin: {
            setMaterialActive: vi.fn().mockResolvedValue({}),
            setMaterialBranchAvailability: vi.fn().mockResolvedValue({}),
        },
    },
}));

vi.mock('../../components/ui/Button', () => ({
    Button: (props: CapturedButtonProps) => {
        buttonProps = props;

        return (
            <button type="button" aria-label={props['aria-label']} onClick={props.onClick}>
                {props.children}
            </button>
        );
    },
}));

vi.mock('../../components/ui/ConfirmDialog', () => ({
    ConfirmDialog: (props: CapturedConfirmProps) => {
        confirmProps = props;

        return <div>{props.title}{props.description}</div>;
    },
}));

import { api } from '../../api/queries';
import { MaterialActiveToggle, type MaterialActiveToggleProps } from './MaterialActiveToggle';

function renderToggle(props: Partial<MaterialActiveToggleProps> = {}, pending = false) {
    isPending = pending;

    renderToStaticMarkup(
        <MaterialActiveToggle
            materialId={props.materialId ?? 'm1'}
            scope={props.scope ?? 'global'}
            isActive={props.isActive ?? true}
            branchId={props.branchId}
            branchName={props.branchName}
            materialName={props.materialName}
        />
    );
}

describe('MaterialActiveToggle', () => {
    beforeEach(() => {
        buttonProps = undefined as unknown as CapturedButtonProps;
        confirmProps = undefined as unknown as CapturedConfirmProps;
        mutationConfig = undefined as unknown as MutationConfig;
        mutate = vi.fn();
        isPending = false;
        invalidateQueries = vi.fn();
        vi.mocked(api.admin.setMaterialActive).mockClear();
        vi.mocked(api.admin.setMaterialBranchAvailability).mockClear();
    });

    it('test_global_deactivation_waits_for_confirmation', async () => {
        renderToggle({ scope: 'global', isActive: true, materialName: 'Vinyl' });

        buttonProps.onClick?.();

        expect(mutate).not.toHaveBeenCalled();
        expect(confirmProps.title).toBe(globalTitle);
        expect(confirmProps.description).toBe(globalDescription);
        expect(confirmProps.confirmLabel).toBe('Nonaktifkan');

        confirmProps.onConfirm();

        expect(mutate).toHaveBeenCalledTimes(1);

        await mutationConfig.mutationFn();

        expect(api.admin.setMaterialActive).toHaveBeenCalledWith('m1', { is_active: false });
    });

    it('test_branch_deactivation_uses_branch_id_and_scope_copy', async () => {
        renderToggle({ scope: 'branch', isActive: true, branchId: 'b1', branchName: 'Cabang A' });

        buttonProps.onClick?.();
        confirmProps.onConfirm();

        expect(mutate).toHaveBeenCalledTimes(1);
        expect(confirmProps.title).toBe(branchTitle);
        expect(confirmProps.description).toBe(branchDescription);

        await mutationConfig.mutationFn();

        expect(api.admin.setMaterialBranchAvailability).toHaveBeenCalledWith('m1', {
            branch_id: 'b1',
            is_active: false,
        });
    });

    it('test_activation_is_immediate', () => {
        renderToggle({ isActive: false });

        buttonProps.onClick?.();

        expect(mutate).toHaveBeenCalledTimes(1);
        expect(confirmProps.open).toBe(false);
    });

    it('test_cancel_is_noop', () => {
        renderToggle({ scope: 'global', isActive: true, materialName: 'Vinyl' });

        buttonProps.onClick?.();
        confirmProps.onClose();

        expect(mutate).not.toHaveBeenCalled();
    });

    it('test_success_still_invalidates_all_keys', () => {
        renderToggle();

        mutationConfig.onSuccess();

        expect(invalidateQueries).toHaveBeenCalledWith({ queryKey: ['materials'] });
        expect(invalidateQueries).toHaveBeenCalledWith({ queryKey: ['owner', 'materials'] });
        expect(invalidateQueries).toHaveBeenCalledWith({ queryKey: ['manager', 'materials'] });
        expect(invalidateQueries).toHaveBeenCalledWith({ queryKey: ['quote-options'] });
        expect(invalidateQueries).toHaveBeenCalledWith({ queryKey: ['dashboard'] });
    });

    it('test_pending_disables_toggle_and_dialog', () => {
        renderToggle({ scope: 'global', isActive: true, materialName: 'Vinyl' }, true);

        expect(buttonProps.loading).toBe(true);
        expect(confirmProps.loading).toBe(true);
    });
});
