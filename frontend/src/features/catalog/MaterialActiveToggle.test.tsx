import { act, useEffect, type ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';

import { installMiniDom, type MiniDom, type MiniElement } from '../../test/miniDom';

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
    mutationFn: (target?: unknown) => Promise<unknown>;
    onSuccess: (data?: unknown, variables?: unknown, context?: unknown) => void;
    onError: (error: unknown, variables?: unknown, context?: unknown) => void;
    onSettled?: (data: unknown, error: unknown, variables: unknown, context: unknown) => void;
};

type MutationCall = {
    variables: unknown;
    config: MutationConfig;
    resolve: (value: unknown) => void;
    reject: (error: unknown) => void;
};

let buttonProps: CapturedButtonProps;
let confirmProps: CapturedConfirmProps;
let mutationConfig: MutationConfig;
let mutate: ReturnType<typeof vi.fn>;
let isPending: boolean;
let lastVariables: unknown;
let mutationCalls: MutationCall[];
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

        return { mutate, isPending, variables: lastVariables };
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

import { Power, PowerOff } from 'lucide-react';

import { api } from '../../api/queries';
import {
    MaterialActiveToggle,
    materialActiveToggleListRowAction,
    materialActiveToggleRowAction,
    useMaterialActiveToggle,
    useMaterialActiveToggleController,
    type MaterialActiveToggleController,
    type MaterialActiveToggleListController,
    type MaterialActiveToggleOptions,
    type MaterialActiveToggleProps,
    type MaterialToggleRequest,
} from './MaterialActiveToggle';

function settleCall(index: number, outcome: 'success' | 'error', error?: Error) {
    const call = mutationCalls[index];
    expect(call, `mutation call ${index}`).toBeDefined();

    if (outcome === 'success') {
        call.config.onSuccess({}, call.variables, undefined);
        call.config.onSettled?.({}, null, call.variables, undefined);
        call.resolve({});
    } else {
        const failure = error ?? new Error('Gagal total');
        call.config.onError(failure, call.variables, undefined);
        call.config.onSettled?.(undefined, failure, call.variables, undefined);
        call.reject(failure);
    }
}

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
        lastVariables = undefined;
        mutationCalls = [];
        mutate = vi.fn((variables?: unknown) => {
            lastVariables = variables;
            let resolve!: (value: unknown) => void;
            let reject!: (error: unknown) => void;
            const promise = new Promise<unknown>((res, rej) => {
                resolve = res;
                reject = rej;
            });
            promise.catch(() => undefined);
            mutationCalls.push({ variables, config: mutationConfig, resolve, reject });
        });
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

    it('test_global_nonaktifkan_descriptor_is_destructive_with_existing_aria_label', () => {
        const action = materialActiveToggleRowAction({
            scope: 'global',
            isActive: true,
            materialName: 'Vinyl',
            onSelect: () => undefined,
        });

        expect(action.label).toBe('Nonaktifkan global');
        expect(action.ariaLabel).toBe('Nonaktifkan global: Vinyl');
        expect(action.icon).toBe(PowerOff);
        expect(action.destructive).toBe(true);
    });

    it('test_branch_aktifkan_descriptor_is_non_destructive', () => {
        const action = materialActiveToggleRowAction({
            scope: 'branch',
            isActive: false,
            branchName: 'Cabang A',
            pending: true,
            onSelect: () => undefined,
        });

        expect(action.label).toBe('Aktifkan');
        expect(action.ariaLabel).toBe('Aktifkan Cabang A');
        expect(action.icon).toBe(Power);
        expect(action.destructive).toBeUndefined();
        expect(action.loading).toBe(true);
    });

});

describe('MaterialActiveToggle interactive confirm-open', () => {
    let dom: MiniDom;
    let container: MiniElement;
    let root: import('react-dom/client').Root;
    let createRootFn: typeof import('react-dom/client').createRoot;
    const instanceSink: { current: MaterialActiveToggleController | null } = { current: null };
    const listSink: { current: MaterialActiveToggleListController | null } = { current: null };

    function InstanceProbe(props: MaterialActiveToggleOptions) {
        const controller = useMaterialActiveToggle(props);
        useEffect(() => {
            instanceSink.current = controller;
        });
        return <>{controller.dialog}</>;
    }

    function ListProbe() {
        const controller = useMaterialActiveToggleController();
        useEffect(() => {
            listSink.current = controller;
        });
        return <>{controller.dialog}</>;
    }

    beforeAll(async () => {
        dom = installMiniDom();
        const reactDomClient = await import('react-dom/client');
        createRootFn = reactDomClient.createRoot;
    });

    beforeEach(() => {
        buttonProps = undefined as unknown as CapturedButtonProps;
        confirmProps = undefined as unknown as CapturedConfirmProps;
        mutationConfig = undefined as unknown as MutationConfig;
        lastVariables = undefined;
        mutationCalls = [];
        mutate = vi.fn((variables?: unknown) => {
            lastVariables = variables;
            let resolve!: (value: unknown) => void;
            let reject!: (error: unknown) => void;
            const promise = new Promise<unknown>((res, rej) => {
                resolve = res;
                reject = rej;
            });
            promise.catch(() => undefined);
            mutationCalls.push({ variables, config: mutationConfig, resolve, reject });
        });
        isPending = false;
        invalidateQueries = vi.fn();
        instanceSink.current = null;
        listSink.current = null;
        vi.mocked(api.admin.setMaterialActive).mockClear();
        vi.mocked(api.admin.setMaterialBranchAvailability).mockClear();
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

    async function renderInteractive(node: ReactNode) {
        await act(async () => {
            root.render(node);
        });
    }

    it('test_standalone_trigger_opens_confirm_dialog_for_active_material', async () => {
        await renderInteractive(
            <MaterialActiveToggle materialId="m1" scope="global" isActive={true} materialName="Vinyl" />
        );

        expect(confirmProps.open).toBe(false);

        await act(async () => {
            buttonProps.onClick?.();
        });

        expect(mutate).not.toHaveBeenCalled();
        expect(confirmProps.open).toBe(true);
        expect(confirmProps.title).toBe(globalTitle);
        expect(confirmProps.description).toBe(globalDescription);
        expect(confirmProps.confirmLabel).toBe('Nonaktifkan');

        await act(async () => {
            confirmProps.onConfirm();
        });

        expect(mutate).toHaveBeenCalledTimes(1);
        expect(confirmProps.open).toBe(false);
    });

    it('test_instance_controller_inactive_mutates_immediately_active_opens_confirm', async () => {
        await renderInteractive(
            <InstanceProbe materialId="m1" scope="global" isActive={false} materialName="Vinyl" />
        );
        expect(instanceSink.current).not.toBeNull();

        await act(async () => {
            instanceSink.current!.requestToggle();
        });

        expect(mutate).toHaveBeenCalledTimes(1);
        expect(confirmProps.open).toBe(false);

        await mutationConfig.mutationFn();
        expect(api.admin.setMaterialActive).toHaveBeenCalledWith('m1', { is_active: true });
    });

    it('test_instance_controller_active_requestToggle_actually_opens_confirm', async () => {
        await renderInteractive(
            <InstanceProbe materialId="m1" scope="global" isActive={true} materialName="Vinyl" />
        );

        await act(async () => {
            instanceSink.current!.requestToggle();
        });

        expect(mutate).not.toHaveBeenCalled();
        expect(confirmProps.open).toBe(true);
        expect(confirmProps.title).toBe(globalTitle);
    });

    it('test_list_controller_targets_rows_with_per_row_pending_and_single_dialog', async () => {
        const targetM1: MaterialToggleRequest = {
            materialId: 'm1',
            scope: 'global',
            isActive: true,
            materialName: 'Vinyl',
        };
        const targetM2: MaterialToggleRequest = {
            materialId: 'm2',
            scope: 'global',
            isActive: false,
            materialName: 'Kain',
        };

        await renderInteractive(<ListProbe />);
        expect(listSink.current).not.toBeNull();

        // Inactive row (m2): descriptor onSelect activates immediately, no confirm.
        const m2Action = materialActiveToggleListRowAction(listSink.current!, targetM2);
        expect(m2Action.label).toBe('Aktifkan global');
        expect(m2Action.ariaLabel).toBe('Aktifkan global: Kain');

        await act(async () => {
            m2Action.onSelect?.();
        });

        expect(mutate).toHaveBeenCalledTimes(1);
        expect(mutate).toHaveBeenCalledWith(targetM2);
        expect(confirmProps.open).toBe(false);

        await mutationConfig.mutationFn(targetM2);
        expect(api.admin.setMaterialActive).toHaveBeenCalledWith('m2', { is_active: true });

        // Per-row pending: only the in-flight row (m2, not yet settled) is pending/loading.
        expect(listSink.current!.pending('m2')).toBe(true);
        expect(listSink.current!.pending('m1')).toBe(false);
        expect(materialActiveToggleListRowAction(listSink.current!, targetM2).loading).toBe(true);
        expect(materialActiveToggleListRowAction(listSink.current!, targetM1).loading).toBe(false);

        await act(async () => {
            settleCall(0, 'success');
        });

        expect(listSink.current!.pending('m2')).toBe(false);

        // Active row (m1): descriptor onSelect opens the single confirm for m1.
        const m1Action = materialActiveToggleListRowAction(listSink.current!, targetM1);
        expect(m1Action.destructive).toBe(true);

        await act(async () => {
            m1Action.onSelect?.();
        });

        expect(mutate).toHaveBeenCalledTimes(1);
        expect(confirmProps.open).toBe(true);
        expect(confirmProps.title).toBe(globalTitle);
        expect(confirmProps.description).toBe(globalDescription);
        expect(confirmProps.confirmLabel).toBe('Nonaktifkan');
        expect(container.textContent.split(globalTitle)).toHaveLength(2);

        await act(async () => {
            confirmProps.onConfirm();
        });

        expect(mutate).toHaveBeenCalledTimes(2);
        expect(mutate).toHaveBeenLastCalledWith(targetM1);
        expect(confirmProps.open).toBe(false);

        await mutationConfig.mutationFn(targetM1);
        expect(api.admin.setMaterialActive).toHaveBeenCalledWith('m1', { is_active: false });
    });

    it('test_list_controller_overlapping_mutations_pending_independently_and_dialog_loading_scoped', async () => {
        const targetM1: MaterialToggleRequest = {
            materialId: 'm1',
            scope: 'global',
            isActive: true,
            materialName: 'Vinyl',
        };
        const targetM2: MaterialToggleRequest = {
            materialId: 'm2',
            scope: 'global',
            isActive: false,
            materialName: 'Kain',
        };
        const targetM3: MaterialToggleRequest = {
            materialId: 'm3',
            scope: 'global',
            isActive: false,
            materialName: 'Spanduk',
        };

        await renderInteractive(<ListProbe />);

        // Start row B (m2) then row C (m3) before either settles.
        await act(async () => {
            listSink.current!.requestToggle(targetM2);
        });
        await act(async () => {
            listSink.current!.requestToggle(targetM3);
        });

        expect(mutate).toHaveBeenCalledTimes(2);
        expect(mutationCalls.map((call) => (call.variables as MaterialToggleRequest).materialId)).toEqual(['m2', 'm3']);

        // Starting m3 must not flip m2's pending off (single-observer regression).
        expect(listSink.current!.pending('m2')).toBe(true);
        expect(listSink.current!.pending('m3')).toBe(true);
        expect(listSink.current!.pending('m1')).toBe(false);
        expect(materialActiveToggleListRowAction(listSink.current!, targetM2).loading).toBe(true);
        expect(materialActiveToggleListRowAction(listSink.current!, targetM3).loading).toBe(true);
        expect(materialActiveToggleListRowAction(listSink.current!, targetM1).loading).toBe(false);

        // Duplicate start for a still-pending row is a no-op.
        await act(async () => {
            listSink.current!.requestToggle(targetM2);
        });
        expect(mutate).toHaveBeenCalledTimes(2);

        // Dialog loading is scoped to the confirm target (m1), unaffected by m2/m3 pending.
        await act(async () => {
            listSink.current!.requestToggle(targetM1);
        });

        expect(confirmProps.open).toBe(true);
        expect(confirmProps.title).toBe(globalTitle);
        expect(confirmProps.loading).toBe(false);

        // Settling m2 clears only m2; m3 (and the open m1 confirm) are unaffected.
        await act(async () => {
            settleCall(0, 'success');
        });

        expect(listSink.current!.pending('m2')).toBe(false);
        expect(listSink.current!.pending('m3')).toBe(true);
        expect(confirmProps.open).toBe(true);
        expect(confirmProps.loading).toBe(false);

        await act(async () => {
            confirmProps.onConfirm();
        });

        expect(mutate).toHaveBeenCalledTimes(3);
        expect(mutate).toHaveBeenLastCalledWith(targetM1);
        expect(listSink.current!.pending('m1')).toBe(true);
        expect(listSink.current!.pending('m3')).toBe(true);

        await act(async () => {
            settleCall(2, 'success');
        });

        expect(listSink.current!.pending('m1')).toBe(false);
        expect(listSink.current!.pending('m3')).toBe(true);

        await act(async () => {
            settleCall(1, 'success');
        });

        expect(listSink.current!.pending('m3')).toBe(false);
    });

    it('test_list_controller_error_is_row_scoped_older_settle_keeps_newer_error', async () => {
        const targetM2: MaterialToggleRequest = {
            materialId: 'm2',
            scope: 'global',
            isActive: false,
            materialName: 'Kain',
        };
        const targetM3: MaterialToggleRequest = {
            materialId: 'm3',
            scope: 'global',
            isActive: false,
            materialName: 'Spanduk',
        };

        await renderInteractive(<ListProbe />);

        await act(async () => {
            listSink.current!.requestToggle(targetM2);
            listSink.current!.requestToggle(targetM3);
        });

        // Newer row (m3) fails first.
        await act(async () => {
            settleCall(1, 'error', new Error('Gagal m3'));
        });

        expect(listSink.current!.error).toBe('Gagal m3');
        expect(listSink.current!.pending('m3')).toBe(false);
        expect(listSink.current!.pending('m2')).toBe(true);

        // Older row (m2) then succeeds: must not clear m3's error.
        await act(async () => {
            settleCall(0, 'success');
        });

        expect(listSink.current!.error).toBe('Gagal m3');
        expect(listSink.current!.pending('m2')).toBe(false);
    });

    it('test_list_controller_branch_target_keeps_branch_confirm_copy_and_mutation', async () => {
        await renderInteractive(<ListProbe />);

        const branchTarget: MaterialToggleRequest = {
            materialId: 'm3',
            scope: 'branch',
            isActive: true,
            branchId: 'b1',
            branchName: 'Cabang A',
        };

        await act(async () => {
            listSink.current!.requestToggle(branchTarget);
        });

        expect(mutate).not.toHaveBeenCalled();
        expect(confirmProps.open).toBe(true);
        expect(confirmProps.title).toBe(branchTitle);
        expect(confirmProps.description).toBe(branchDescription);

        await act(async () => {
            confirmProps.onConfirm();
        });

        expect(mutate).toHaveBeenCalledTimes(1);
        expect(mutate).toHaveBeenCalledWith(branchTarget);

        await mutationConfig.mutationFn(branchTarget);
        expect(api.admin.setMaterialBranchAvailability).toHaveBeenCalledWith('m3', {
            branch_id: 'b1',
            is_active: false,
        });
    });
});
