import { useMutation, useQueryClient } from '@tanstack/react-query';
import { PackagePlus } from 'lucide-react';
import { useState } from 'react';

import { api } from '../../api/queries';
import type { Material } from '../../api/types';
import { useAuth } from '../../auth/useAuth';
import { Button } from '../../components/ui/Button';
import { Input } from '../../components/ui/Input';
import { Modal } from '../../components/ui/Modal';
import type { RowAction } from '../../components/ui/RowActions';
import { Select } from '../../components/ui/Select';
import { useBranches } from '../../hooks/useBranches';
import { errorMessage } from '../../lib/errors';
import { unitLabel } from '../../lib/units';

const MAX_RESTOCK = 999999.99;

export function restockMaterialRowAction({
    materialName,
    onSelect,
    key,
}: {
    materialName: string;
    onSelect: () => void;
    key?: string;
}): RowAction {
    return {
        key: key ?? 'tambah-stok',
        label: 'Tambah Stok',
        ariaLabel: `Tambah stok ${materialName}`,
        icon: PackagePlus,
        onSelect,
    };
}

export function RestockMaterialButton({
    material,
    hideTrigger = false,
    open: controlledOpen,
    onOpenChange,
}: {
    material: Material;
    /** Render only the modal; the row trigger comes from RowActions via restockMaterialRowAction. */
    hideTrigger?: boolean;
    open?: boolean;
    onOpenChange?: (open: boolean) => void;
}) {
    const { user } = useAuth();
    const queryClient = useQueryClient();
    const isOwner = user?.role === 'owner';
    const branches = useBranches(isOwner);
    const [internalOpen, setInternalOpen] = useState(false);
    const open = controlledOpen ?? internalOpen;
    const setOpen = (next: boolean) => {
        if (onOpenChange) {
            onOpenChange(next);
        } else {
            setInternalOpen(next);
        }
    };

    const [quantity, setQuantity] = useState('1');
    const [branchId, setBranchId] = useState('');
    const [notice, setNotice] = useState<string | null>(null);
    const [prevOpen, setPrevOpen] = useState(open);

    if (open && !prevOpen) {
        setPrevOpen(true);
        setNotice(null);
    } else if (!open && prevOpen) {
        setPrevOpen(false);
    }

    const branchList = branches.data?.data ?? [];
    const activeBranches = branchList.filter((branch) => branch.is_active);
    const activeBranchIds = new Set(activeBranches.map((branch) => branch.id));
    const branchById = new Map(branchList.map((branch) => [branch.id, branch]));
    const stockBranchOptions = material.stocks
        .filter((stock) => !activeBranchIds.has(stock.branch_id))
        .flatMap((stock) => {
            const match = branchById.get(stock.branch_id);

            if (!match) {
                return [];
            }

            return [{
                id: stock.branch_id,
                name: match.name,
                inactive: !match.is_active,
            }];
        });

    const restock = useMutation({
        mutationFn: () =>
            api.admin.restockMaterial(material.id, {
                ...(isOwner ? { branch_id: branchId } : {}),
                quantity: Number(quantity),
                notes: 'Restocked from admin screen',
            }),
        onSuccess: () => {
            void queryClient.invalidateQueries({ queryKey: ['materials'] });
            void queryClient.invalidateQueries({ queryKey: ['owner', 'materials'] });
            void queryClient.invalidateQueries({ queryKey: ['manager', 'materials'] });
            void queryClient.invalidateQueries({ queryKey: ['manager', 'materials', 'ledgers'] });
            void queryClient.invalidateQueries({ queryKey: ['manager', 'ledgers'] });
            void queryClient.invalidateQueries({ queryKey: ['dashboard'] });
            setOpen(false);
        },
        onError: (error) => setNotice(errorMessage(error)),
    });

    const parsedQuantity = Number(quantity);
    const canSubmit =
        parsedQuantity > 0 &&
        parsedQuantity <= MAX_RESTOCK &&
        (!isOwner || branchId !== '');

    const close = () => {
        if (!restock.isPending) {
            setOpen(false);
        }
    };

    return (
        <>
            {hideTrigger ? null : (
                <Button
                    size="sm"
                    variant="secondary"
                    aria-label={`Tambah stok ${material.name}`}
                    onClick={() => {
                        setNotice(null);
                        setOpen(true);
                    }}
                >
                    Tambah Stok
                </Button>
            )}
            <Modal
                open={open}
                onClose={close}
                title={`Tambah Stok ${material.name}`}
                footer={
                    <>
                        <Button variant="secondary" disabled={restock.isPending} onClick={close}>
                            Batal
                        </Button>
                        <Button
                            loading={restock.isPending}
                            disabled={!canSubmit}
                            onClick={() => restock.mutate()}
                        >
                            Tambah Stok
                        </Button>
                    </>
                }
            >
                <div className="space-y-4">
                    {notice ? (
                        <p
                            role="alert"
                            className="rounded-button border border-error/20 bg-error-container px-3 py-2 text-body-sm text-on-error-container"
                        >
                            {notice}
                        </p>
                    ) : null}
                    {isOwner ? (
                        <Select
                            label="Cabang"
                            value={branchId}
                            onChange={(event) => setBranchId(event.target.value)}
                        >
                            <option value="">Pilih cabang</option>
                            {activeBranches.map((branch) => (
                                <option key={branch.id} value={branch.id}>
                                    {branch.name}
                                </option>
                            ))}
                            {stockBranchOptions.map((branch) => (
                                <option key={branch.id} value={branch.id}>
                                    {branch.name}
                                    {branch.inactive ? ' (nonaktif)' : ''}
                                </option>
                            ))}
                        </Select>
                    ) : null}
                    <Input
                        label={`Jml (${unitLabel(material.unit)})`}
                        type="number"
                        step="0.01"
                        min="0.01"
                        max={String(MAX_RESTOCK)}
                        value={quantity}
                        onChange={(event) => setQuantity(event.target.value)}
                    />
                </div>
            </Modal>
        </>
    );
}
