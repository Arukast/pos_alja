import { useMutation, useQueryClient } from '@tanstack/react-query';
import { Power, PowerOff } from 'lucide-react';
import { useRef, useState, type ReactNode } from 'react';

import { api } from '../../api/queries';
import { Button } from '../../components/ui/Button';
import { ConfirmDialog } from '../../components/ui/ConfirmDialog';
import type { RowAction } from '../../components/ui/RowActions';
import { errorMessage } from '../../lib/errors';

export interface MaterialActiveToggleOptions {
    materialId: string;
    scope: 'global' | 'branch';
    isActive: boolean;
    branchId?: string;
    branchName?: string;
    materialName?: string;
}

export type MaterialActiveToggleProps = MaterialActiveToggleOptions;

/** One row's toggle target, built inside `rowActions(material)` closures (Task 7). */
export interface MaterialToggleRequest {
    materialId: string;
    scope: 'global' | 'branch';
    isActive: boolean;
    branchId?: string;
    branchName?: string;
    materialName?: string;
}

function materialToggleMutationFn(target: MaterialToggleRequest): Promise<unknown> {
    return target.scope === 'global'
        ? api.admin.setMaterialActive(target.materialId, { is_active: !target.isActive })
        : api.admin.setMaterialBranchAvailability(target.materialId, {
              branch_id: target.branchId,
              is_active: !target.isActive,
          });
}

function materialToggleConfirmCopy(target: MaterialToggleRequest | null): {
    title: string;
    description: string;
} {
    return {
        title:
            target?.scope === 'branch'
                ? `Nonaktifkan ${target.materialName ?? 'bahan'} di cabang ${target.branchName ?? 'ini'}?`
                : `Nonaktifkan ${target?.materialName ?? 'bahan'} secara global?`,
        description:
            target?.scope === 'branch'
                ? 'Bahan tidak akan tersedia untuk pesanan baru di cabang ini sampai diaktifkan kembali.'
                : 'Bahan tidak akan tersedia untuk pesanan baru di semua cabang sampai diaktifkan kembali.',
    };
}

function invalidateMaterialToggleQueries(
    queryClient: ReturnType<typeof useQueryClient>
): void {
    void queryClient.invalidateQueries({ queryKey: ['materials'] });
    void queryClient.invalidateQueries({ queryKey: ['owner', 'materials'] });
    void queryClient.invalidateQueries({ queryKey: ['manager', 'materials'] });
    void queryClient.invalidateQueries({ queryKey: ['quote-options'] });
    void queryClient.invalidateQueries({ queryKey: ['dashboard'] });
}

export interface MaterialActiveToggleController {
    /**
     * Row-action entry point: an active material opens the existing
     * deactivation ConfirmDialog; an inactive material mutates immediately
     * (no confirmation), exactly like the standalone trigger.
     */
    requestToggle: () => void;
    /** Mutation pending state, for descriptor `loading` / disabled rules. */
    pending: boolean;
    /** Last mutation error message (also rendered as an alert inside `dialog`). */
    error: string | null;
    /** Error alert + deactivation ConfirmDialog; mount once per row/page. */
    dialog: ReactNode;
}

export function useMaterialActiveToggle({
    materialId,
    scope,
    isActive,
    branchId,
    branchName,
    materialName,
}: MaterialActiveToggleOptions): MaterialActiveToggleController {
    const queryClient = useQueryClient();
    const [error, setError] = useState<string | null>(null);
    const [confirmOpen, setConfirmOpen] = useState(false);
    const { title: confirmTitle, description: confirmDescription } = materialToggleConfirmCopy({
        materialId,
        scope,
        isActive,
        branchId,
        branchName,
        materialName,
    });

    const toggle = useMutation({
        mutationFn: () =>
            materialToggleMutationFn({ materialId, scope, isActive, branchId, branchName, materialName }),
        onSuccess: () => {
            setError(null);
            invalidateMaterialToggleQueries(queryClient);
        },
        onError: (mutationError) => setError(errorMessage(mutationError)),
    });

    const requestToggle = () => {
        setError(null);

        if (isActive) {
            setConfirmOpen(true);
        } else {
            toggle.mutate();
        }
    };

    return {
        requestToggle,
        pending: toggle.isPending,
        error,
        dialog: (
            <>
                {error ? (
                    <p role="alert" className="text-xs text-error">
                        {error}
                    </p>
                ) : null}
                <ConfirmDialog
                    open={confirmOpen}
                    onClose={() => setConfirmOpen(false)}
                    onConfirm={() => {
                        setConfirmOpen(false);
                        toggle.mutate();
                    }}
                    title={confirmTitle}
                    description={confirmDescription}
                    confirmLabel="Nonaktifkan"
                    loading={toggle.isPending}
                />
            </>
        ),
    };
}

export interface MaterialActiveToggleListController {
    /**
     * Page-level entry point usable from any row closure: an active target
     * opens the single shared deactivation confirm (for that target); an
     * inactive target mutates immediately with no confirmation.
     */
    requestToggle: (target: MaterialToggleRequest) => void;
    /** True only while the mutation for `materialId` is in flight. */
    pending: (materialId: string) => boolean;
    /** Last mutation error message (also rendered as alert inside `dialog`). */
    error: string | null;
    /** Error alert + the single shared ConfirmDialog; mount once per page. */
    dialog: ReactNode;
}

/**
 * Page-level controller for table rows: call once at the page/component top
 * (never inside a row render), then build per-row descriptors with
 * `materialActiveToggleListRowAction(controller, target)` inside
 * `rowActions(material)` closures and mount `controller.dialog` once.
 */
export function useMaterialActiveToggleController(): MaterialActiveToggleListController {
    const queryClient = useQueryClient();
    // Per-row in-flight tracking: a single TanStack observer tracks only the
    // latest mutation, so pending/error must be keyed by materialId here and
    // cleared per request via onSettled(variables) — never via toggle.isPending.
    const pendingRef = useRef<ReadonlySet<string>>(new Set());
    const [pendingIds, setPendingIds] = useState<ReadonlySet<string>>(new Set());
    const [rowErrors, setRowErrors] = useState<Record<string, string>>({});
    const [errorSequence, setErrorSequence] = useState<string[]>([]);
    const [confirmTarget, setConfirmTarget] = useState<MaterialToggleRequest | null>(null);
    const { title: confirmTitle, description: confirmDescription } =
        materialToggleConfirmCopy(confirmTarget);

    const clearRowError = (materialId: string) => {
        setRowErrors((prev) => {
            if (!(materialId in prev)) {
                return prev;
            }

            const next = { ...prev };
            delete next[materialId];
            return next;
        });
        setErrorSequence((prev) => prev.filter((id) => id !== materialId));
    };

    const toggle = useMutation({
        mutationFn: (target: MaterialToggleRequest) => materialToggleMutationFn(target),
        onSuccess: (_data, target) => {
            clearRowError(target.materialId);
            invalidateMaterialToggleQueries(queryClient);
        },
        onError: (mutationError, target) => {
            setRowErrors((prev) => ({ ...prev, [target.materialId]: errorMessage(mutationError) }));
            setErrorSequence((prev) => [...prev.filter((id) => id !== target.materialId), target.materialId]);
        },
        onSettled: (_data, _error, target) => {
            const next = new Set(pendingRef.current);
            next.delete(target.materialId);
            pendingRef.current = next;
            setPendingIds(next);
        },
    });

    const startMutation = (target: MaterialToggleRequest) => {
        if (pendingRef.current.has(target.materialId)) {
            return;
        }

        const next = new Set(pendingRef.current);
        next.add(target.materialId);
        pendingRef.current = next;
        setPendingIds(next);
        clearRowError(target.materialId);
        toggle.mutate(target);
    };

    const requestToggle = (target: MaterialToggleRequest) => {
        if (pendingRef.current.has(target.materialId)) {
            return;
        }

        if (target.isActive) {
            setConfirmTarget(target);
        } else {
            startMutation(target);
        }
    };

    const latestErrorId = errorSequence[errorSequence.length - 1];
    const latestError = latestErrorId ? (rowErrors[latestErrorId] ?? null) : null;
    const dialogError = confirmTarget ? (rowErrors[confirmTarget.materialId] ?? null) : latestError;

    return {
        requestToggle,
        pending: (materialId) => pendingIds.has(materialId),
        error: latestError,
        dialog: (
            <>
                {dialogError ? (
                    <p role="alert" className="text-xs text-error">
                        {dialogError}
                    </p>
                ) : null}
                <ConfirmDialog
                    open={confirmTarget !== null}
                    onClose={() => setConfirmTarget(null)}
                    onConfirm={() => {
                        const target = confirmTarget;
                        setConfirmTarget(null);

                        if (target) {
                            startMutation(target);
                        }
                    }}
                    title={confirmTitle}
                    description={confirmDescription}
                    confirmLabel="Nonaktifkan"
                    loading={confirmTarget ? pendingIds.has(confirmTarget.materialId) : false}
                />
            </>
        ),
    };
}

/** Per-row descriptor adapter: wires one row target to a list controller. */
export function materialActiveToggleListRowAction(
    controller: MaterialActiveToggleListController,
    target: MaterialToggleRequest,
    key?: string
): RowAction {
    return materialActiveToggleRowAction({
        scope: target.scope,
        isActive: target.isActive,
        branchName: target.branchName,
        materialName: target.materialName,
        pending: controller.pending(target.materialId),
        onSelect: () => controller.requestToggle(target),
        key,
    });
}

export function materialActiveToggleRowAction({
    scope,
    isActive,
    branchName,
    materialName,
    pending,
    onSelect,
    key,
}: {
    scope: 'global' | 'branch';
    isActive: boolean;
    branchName?: string;
    materialName?: string;
    pending?: boolean;
    onSelect: () => void;
    key?: string;
}): RowAction {
    const action = isActive ? 'Nonaktifkan' : 'Aktifkan';
    const label = scope === 'global' ? 'global' : (branchName ?? 'cabang');
    const text = scope === 'global' ? `${action} global` : action;

    return {
        key: key ?? (isActive ? 'nonaktifkan' : 'aktifkan'),
        label: text,
        ariaLabel: `${action} ${label}${materialName ? `: ${materialName}` : ''}`,
        icon: isActive ? PowerOff : Power,
        destructive: isActive || undefined,
        loading: pending,
        onSelect,
    };
}

export function MaterialActiveToggle(props: MaterialActiveToggleProps) {
    const { scope, isActive, branchName, materialName } = props;
    const controller = useMaterialActiveToggle(props);
    const action = isActive ? 'Nonaktifkan' : 'Aktifkan';
    const label = scope === 'global' ? 'global' : (branchName ?? 'cabang');
    const text = scope === 'global' ? `${action} global` : action;

    return (
        <div className="space-y-1">
            <Button
                size="sm"
                variant="secondary"
                aria-label={`${action} ${label}${materialName ? `: ${materialName}` : ''}`}
                loading={controller.pending}
                onClick={controller.requestToggle}
            >
                {text}
            </Button>
            {controller.dialog}
        </div>
    );
}
