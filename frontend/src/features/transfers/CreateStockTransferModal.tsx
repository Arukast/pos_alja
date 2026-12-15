import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';

import { api } from '../../api/queries';
import type { Material } from '../../api/types';
import { useAuth } from '../../auth/useAuth';
import { Button } from '../../components/ui/Button';
import { EmptyState } from '../../components/ui/EmptyState';
import { Input } from '../../components/ui/Input';
import { Modal } from '../../components/ui/Modal';
import { Select } from '../../components/ui/Select';
import { Spinner } from '../../components/ui/Spinner';
import { Textarea } from '../../components/ui/Textarea';
import { useBranches } from '../../hooks/useBranches';
import { errorMessage, mapApiErrors } from '../../lib/errors';

const MAX_LINES = 50;
const MAX_QUANTITY = 999999.99;

interface TransferLine {
    material_id: string;
    quantity: string;
}

interface TransferFormState {
    source_branch_id: string;
    destination_branch_id: string;
    notes: string;
}

function emptyLine(): TransferLine {
    return { material_id: '', quantity: '1' };
}

function validateTransfer(
    sourceBranchId: string,
    form: TransferFormState,
    lines: TransferLine[],
    isOwner: boolean
): Record<string, string> {
    const errors: Record<string, string> = {};

    if (sourceBranchId.trim() === '') {
        errors.source_branch_id = isOwner
            ? 'Cabang asal wajib dipilih.'
            : 'Cabang asal pengguna tidak ditemukan.';
    }

    const destination = form.destination_branch_id.trim();

    if (destination === '') {
        errors.destination_branch_id = 'Cabang tujuan wajib dipilih.';
    } else if (destination === sourceBranchId) {
        errors.destination_branch_id = 'Cabang tujuan harus berbeda dari cabang asal.';
    }

    if (lines.length === 0) {
        errors.items = 'Tambahkan minimal satu bahan.';
    } else if (lines.length > MAX_LINES) {
        errors.items = 'Maksimal 50 baris bahan.';
    }

    const seenMaterials = new Set<string>();

    lines.forEach((line, index) => {
        if (line.material_id === '') {
            errors[`items.${index}.material_id`] = 'Bahan wajib dipilih.';
        } else if (seenMaterials.has(line.material_id)) {
            errors[`items.${index}.material_id`] = 'Bahan tidak boleh duplikat.';
        }

        if (line.material_id !== '') {
            seenMaterials.add(line.material_id);
        }

        const raw = line.quantity.trim();
        const numeric = Number(raw);

        if (raw === '' || !Number.isFinite(numeric) || numeric <= 0) {
            errors[`items.${index}.quantity`] = 'Jumlah wajib lebih dari 0.';
        } else if (numeric > MAX_QUANTITY) {
            errors[`items.${index}.quantity`] = 'Jumlah maksimal 999999.99.';
        } else if (!/^\d+(\.\d{1,2})?$/.test(raw)) {
            errors[`items.${index}.quantity`] = 'Jumlah maksimal 2 angka desimal.';
        }
    });

    if (form.notes.trim().length > 1000) {
        errors.notes = 'Catatan maksimal 1000 karakter.';
    }

    return errors;
}

function invalidateStockTransferQueries(queryClient: ReturnType<typeof useQueryClient>) {
    void queryClient.invalidateQueries({ queryKey: ['stock-transfers'] });
    void queryClient.invalidateQueries({ queryKey: ['materials'] });
    void queryClient.invalidateQueries({ queryKey: ['owner', 'materials'] });
    void queryClient.invalidateQueries({ queryKey: ['manager', 'materials'] });
    void queryClient.invalidateQueries({ queryKey: ['owner', 'ledgers'] });
    void queryClient.invalidateQueries({ queryKey: ['manager', 'ledgers'] });
    void queryClient.invalidateQueries({ queryKey: ['dashboard'] });
    void queryClient.invalidateQueries({ queryKey: ['inventory-valuation'] });
}

export function CreateStockTransferModal({ onClose }: { onClose: () => void }) {
    const { user } = useAuth();
    const queryClient = useQueryClient();
    const isOwner = user?.role === 'owner';
    const ownBranch = user?.branch ?? null;
    const [form, setForm] = useState<TransferFormState>({
        source_branch_id: '',
        destination_branch_id: '',
        notes: '',
    });
    const [lines, setLines] = useState<TransferLine[]>([emptyLine()]);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [notice, setNotice] = useState<string | null>(null);

    const branchesQuery = useBranches(isOwner);
    const sourceBranchId = isOwner ? form.source_branch_id : ownBranch?.id ?? '';

    const branchOptionsQuery = useQuery({
        queryKey: ['stock-transfers', 'branch-options'],
        queryFn: () => api.stockTransferBranchOptions(),
    });

    const materialsQuery = useQuery({
        queryKey: ['stock-transfers', 'materials', sourceBranchId || 'none'],
        queryFn: () =>
            api.materials({
                branch_id: sourceBranchId,
                page: 1,
                per_page: 100,
            }),
        enabled: sourceBranchId !== '',
    });

    const branchOptions = Array.isArray(branchOptionsQuery.data)
        ? branchOptionsQuery.data
        : [];
    const destinationOptions = branchOptions.filter(
        (option) => option.id !== sourceBranchId
    );
    const sourceOptions = (branchesQuery.data?.data ?? []).filter(
        (branch) => branch.is_active
    );
    const materials: Material[] = materialsQuery.data?.data ?? [];

    const updateLine = (index: number, patch: Partial<TransferLine>) => {
        setLines((current) =>
            current.map((line, lineIndex) =>
                lineIndex === index ? { ...line, ...patch } : line
            )
        );
    };

    const changeSource = (value: string) => {
        setForm((current) => ({
            ...current,
            source_branch_id: value,
            destination_branch_id:
                current.destination_branch_id === value
                    ? ''
                    : current.destination_branch_id,
        }));
        setLines([emptyLine()]);
        setErrors({});
    };

    const addLine = () => {
        setLines((current) =>
            current.length >= MAX_LINES ? current : [...current, emptyLine()]
        );
    };

    const removeLine = (index: number) => {
        setLines((current) =>
            current.length === 1
                ? current
                : current.filter((_, lineIndex) => lineIndex !== index)
        );
    };

    const create = useMutation({
        mutationFn: () =>
            api.createStockTransfer({
                source_branch_id: sourceBranchId,
                destination_branch_id: form.destination_branch_id,
                notes: form.notes.trim() || null,
                items: lines.map((line) => ({
                    material_id: line.material_id,
                    quantity: line.quantity.trim(),
                })),
            }),
        onSuccess: () => {
            invalidateStockTransferQueries(queryClient);
            onClose();
        },
        onError: (error) => {
            setErrors(mapApiErrors(error));
            setNotice(errorMessage(error));
        },
    });

    const submit = () => {
        const validationErrors = validateTransfer(
            sourceBranchId,
            form,
            lines,
            isOwner
        );

        if (Object.keys(validationErrors).length > 0) {
            setErrors(validationErrors);
            setNotice(null);

            return;
        }

        setErrors({});
        setNotice(null);
        create.mutate();
    };

    const close = () => {
        if (!create.isPending) {
            onClose();
        }
    };

    return (
        <Modal
            open
            onClose={close}
            title="Buat Mutasi Stok"
            description="Kirim stok dari cabang asal ke cabang tujuan."
            size="lg"
            footer={
                <>
                    <Button variant="secondary" disabled={create.isPending} onClick={close}>
                        Batal
                    </Button>
                    <Button loading={create.isPending} onClick={submit}>
                        Buat Mutasi
                    </Button>
                </>
            }
        >
            <div className="space-y-4">
                {notice ? (
                    <p
                        role="alert"
                        className="rounded-xl bg-red-50 px-3 py-2 text-sm text-red-700 dark:bg-red-500/10 dark:text-red-300"
                    >
                        {notice}
                    </p>
                ) : null}

                <div className="grid gap-3 sm:grid-cols-2">
                    {isOwner ? (
                        <Select
                            label="Cabang Asal"
                            required
                            value={form.source_branch_id}
                            error={errors.source_branch_id}
                            disabled={branchesQuery.isLoading}
                            onChange={(event) => changeSource(event.target.value)}
                        >
                            <option value="">
                                {branchesQuery.isLoading
                                    ? 'Memuat cabang...'
                                    : 'Pilih cabang asal'}
                            </option>
                            {sourceOptions.map((branch) => (
                                <option key={branch.id} value={branch.id}>
                                    {branch.name}
                                </option>
                            ))}
                        </Select>
                    ) : (
                        <Input
                            label="Cabang Asal"
                            value={ownBranch?.name ?? '-'}
                            disabled
                            readOnly
                        />
                    )}
                    <Select
                        label="Cabang Tujuan"
                        required
                        value={form.destination_branch_id}
                        error={errors.destination_branch_id}
                        disabled={branchOptionsQuery.isLoading || sourceBranchId === ''}
                        onChange={(event) =>
                            setForm({
                                ...form,
                                destination_branch_id: event.target.value,
                            })
                        }
                    >
                        <option value="">
                            {branchOptionsQuery.isLoading
                                ? 'Memuat cabang...'
                                : sourceBranchId === ''
                                  ? 'Pilih cabang asal dahulu'
                                  : 'Pilih cabang tujuan'}
                        </option>
                        {destinationOptions.map((option) => (
                            <option key={option.id} value={option.id}>
                                {option.name}
                            </option>
                        ))}
                    </Select>
                </div>

                {!isOwner && errors.source_branch_id ? (
                    <p className="text-xs text-red-600 dark:text-red-400">
                        {errors.source_branch_id}
                    </p>
                ) : null}

                {isOwner && branchesQuery.isError ? (
                    <div className="flex flex-wrap items-center gap-2 text-xs text-red-600 dark:text-red-400">
                        <span>Cabang gagal dimuat.</span>
                        <Button
                            variant="secondary"
                            size="sm"
                            onClick={() => branchesQuery.refetch?.()}
                        >
                            Coba lagi
                        </Button>
                    </div>
                ) : null}

                {branchOptionsQuery.isError ? (
                    <div className="flex flex-wrap items-center gap-2 text-xs text-red-600 dark:text-red-400">
                        <span>Cabang tujuan gagal dimuat.</span>
                        <Button
                            variant="secondary"
                            size="sm"
                            onClick={() => branchOptionsQuery.refetch()}
                        >
                            Coba lagi
                        </Button>
                    </div>
                ) : null}

                <Textarea
                    label="Catatan"
                    maxLength={1000}
                    value={form.notes}
                    error={errors.notes}
                    onChange={(event) => setForm({ ...form, notes: event.target.value })}
                />

                {sourceBranchId === '' ? (
                    <p className="text-light-muted text-sm dark:text-gray-400">
                        Pilih cabang asal untuk memuat daftar bahan.
                    </p>
                ) : materialsQuery.isLoading ? (
                    <div role="status" className="flex justify-center py-10">
                        <Spinner className="text-brand-primary h-6 w-6" />
                    </div>
                ) : materialsQuery.isError ? (
                    <EmptyState
                        title="Pilihan bahan gagal dimuat"
                        description="Periksa koneksi lalu coba lagi."
                        action={
                            <Button
                                variant="secondary"
                                onClick={() => materialsQuery.refetch()}
                            >
                                Coba lagi
                            </Button>
                        }
                    />
                ) : materials.length === 0 ? (
                    <EmptyState
                        title="Belum ada bahan"
                        description="Cabang asal belum memiliki bahan aktif untuk dimutasi."
                    />
                ) : (
                    <div className="space-y-3">
                        <div className="flex items-center justify-between gap-2">
                            <h3 className="text-sm font-semibold">Rincian bahan</h3>
                            <Button
                                variant="secondary"
                                size="sm"
                                disabled={lines.length >= MAX_LINES}
                                onClick={addLine}
                            >
                                <Plus className="h-4 w-4" aria-hidden="true" />
                                Tambah baris
                            </Button>
                        </div>

                        {errors.items ? (
                            <p className="text-xs text-red-600 dark:text-red-400">
                                {errors.items}
                            </p>
                        ) : null}

                        {lines.map((line, index) => (
                            <div
                                key={index}
                                className="space-y-3 rounded-xl border border-light-border p-3 dark:border-surface-300"
                            >
                                <div className="flex items-center justify-between gap-2">
                                    <p className="text-xs font-semibold">
                                        Baris {index + 1}
                                    </p>
                                    <Button
                                        size="sm"
                                        variant="ghost"
                                        aria-label={`Hapus baris ${index + 1}`}
                                        disabled={lines.length === 1}
                                        onClick={() => removeLine(index)}
                                    >
                                        <Trash2 className="h-4 w-4" aria-hidden="true" />
                                    </Button>
                                </div>
                                <div className="grid gap-3 sm:grid-cols-2">
                                    <Select
                                        label="Bahan"
                                        value={line.material_id}
                                        error={errors[`items.${index}.material_id`]}
                                        onChange={(event) =>
                                            updateLine(index, {
                                                material_id: event.target.value,
                                            })
                                        }
                                    >
                                        <option value="">Pilih bahan</option>
                                        {materials.map((materialOption) => (
                                            <option
                                                key={materialOption.id}
                                                value={materialOption.id}
                                            >
                                                {materialOption.name}
                                            </option>
                                        ))}
                                    </Select>
                                    <Input
                                        label="Jumlah"
                                        type="number"
                                        min="0.01"
                                        max={MAX_QUANTITY}
                                        step="0.01"
                                        value={line.quantity}
                                        error={errors[`items.${index}.quantity`]}
                                        onChange={(event) =>
                                            updateLine(index, {
                                                quantity: event.target.value,
                                            })
                                        }
                                    />
                                </div>
                            </div>
                        ))}
                    </div>
                )}
            </div>
        </Modal>
    );
}
