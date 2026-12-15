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
import { todayIso } from '../../lib/dates';
import { errorMessage, mapApiErrors } from '../../lib/errors';
import { paymentMethodLabel } from '../../lib/labels';
import { formatMoney } from '../../lib/money';
import { purchaseBaseQuantity, purchaseLineSubtotal, purchaseTotal } from '../../lib/purchase';
import { purchaseUnitOptions, quantityWithUnit } from '../../lib/units';

const MAX_LINES = 50;

interface PurchaseLine {
    material_id: string;
    purchase_unit: string;
    purchase_quantity: string;
    purchase_unit_cost: string;
    conversion_factor: string;
}

function emptyLine(): PurchaseLine {
    return {
        material_id: '',
        purchase_unit: '',
        purchase_quantity: '1',
        purchase_unit_cost: '',
        conversion_factor: '1.0000',
    };
}

function materialDefaults(
    material: Material | undefined
): Pick<PurchaseLine, 'purchase_unit' | 'conversion_factor'> {
    if (!material) {
        return { purchase_unit: '', conversion_factor: '1.0000' };
    }

    if (material.purchase_unit) {
        return {
            purchase_unit: material.purchase_unit,
            conversion_factor: material.conversion_factor || '1.0000',
        };
    }

    return { purchase_unit: material.unit, conversion_factor: '1.0000' };
}

function lineSubtotal(line: PurchaseLine): string | null {
    if (
        !line.material_id ||
        line.purchase_quantity === '' ||
        line.purchase_unit_cost === ''
    ) {
        return null;
    }

    try {
        return purchaseLineSubtotal(line.purchase_quantity, line.purchase_unit_cost);
    } catch {
        return null;
    }
}

function lineBaseQuantity(line: PurchaseLine): string | null {
    if (
        !line.material_id ||
        line.purchase_quantity === '' ||
        line.conversion_factor === ''
    ) {
        return null;
    }

    try {
        const base = purchaseBaseQuantity(line.purchase_quantity, line.conversion_factor);

        return Number.parseFloat(base) > 0 ? base : null;
    } catch {
        return null;
    }
}

function lineReady(line: PurchaseLine): boolean {
    return (
        line.material_id !== '' &&
        line.purchase_unit !== '' &&
        line.purchase_quantity !== '' &&
        line.purchase_unit_cost !== '' &&
        line.conversion_factor !== '' &&
        lineSubtotal(line) !== null &&
        lineBaseQuantity(line) !== null
    );
}

export function PurchaseModal({ onClose }: { onClose: () => void }) {
    const { user } = useAuth();
    const queryClient = useQueryClient();
    const isOwner = user?.role === 'owner';
    const [idempotencyKey, setIdempotencyKey] = useState(() => crypto.randomUUID());
    const [form, setForm] = useState({
        branch_id: '',
        purchased_at: todayIso(),
        supplier_id: '',
        supplier: '',
        invoice_number: '',
        payment_method: 'Cash',
        due_date: '',
        notes: '',
    });
    const [lines, setLines] = useState<PurchaseLine[]>([emptyLine()]);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [notice, setNotice] = useState<string | null>(null);

    const branchesQuery = useBranches(isOwner);

    const suppliersQuery = useQuery({
        queryKey: ['suppliers', 'purchase-options'],
        queryFn: () => api.suppliers({ per_page: 100 }),
    });

    const materialsQuery = useQuery({
        queryKey: ['materials', 'purchase-options', isOwner ? 'all' : user?.branch?.id ?? 'none'],
        queryFn: async () => {
            const params = isOwner ? { branch_id: 'all' } : {};
            const first = await api.materials({ page: 1, per_page: 100, ...params });
            const rest = await Promise.all(
                Array.from({ length: Math.max(first.meta.last_page - 1, 0) }, (_, index) =>
                    api.materials({ page: index + 2, per_page: 100, ...params })
                )
            );

            return [...first.data, ...rest.flatMap((page) => page.data)];
        },
    });

    const suppliers = suppliersQuery.data?.data ?? [];
    const materials: Material[] = materialsQuery.data ?? [];
    const completedLines = lines.filter((line) => lineSubtotal(line) !== null);
    const total = purchaseTotal(
        completedLines.map((line) => ({
            quantity: line.purchase_quantity,
            unit_cost: line.purchase_unit_cost,
        }))
    );
    const canSubmit =
        lines.length > 0 &&
        lines.every((line) => lineReady(line)) &&
        (!isOwner || form.branch_id !== '');

    const updateLine = (index: number, patch: Partial<PurchaseLine>) => {
        setLines((current) =>
            current.map((line, lineIndex) => (lineIndex === index ? { ...line, ...patch } : line))
        );
    };

    const selectMaterial = (index: number, materialId: string) => {
        const material = materials.find((option) => option.id === materialId);

        updateLine(index, {
            material_id: materialId,
            ...materialDefaults(material),
        });
    };

    const addLine = () => {
        setLines((current) =>
            current.length >= MAX_LINES ? current : [...current, emptyLine()]
        );
    };

    const removeLine = (index: number) => {
        setLines((current) =>
            current.length === 1 ? current : current.filter((_, lineIndex) => lineIndex !== index)
        );
    };

    const create = useMutation({
        mutationFn: () =>
            api.createPurchase({
                ...(isOwner ? { branch_id: form.branch_id } : {}),
                purchased_at: form.purchased_at || null,
                supplier_id: form.supplier_id || null,
                supplier: form.supplier_id ? null : form.supplier.trim() || null,
                invoice_number: form.invoice_number.trim() || null,
                payment_method: form.payment_method,
                due_date:
                    form.payment_method === 'Tempo' && form.due_date ? form.due_date : null,
                notes: form.notes.trim() || null,
                idempotency_key: idempotencyKey,
                items: lines.map((line) => ({
                    material_id: line.material_id,
                    purchase_unit: line.purchase_unit,
                    purchase_quantity: line.purchase_quantity,
                    purchase_unit_cost: line.purchase_unit_cost,
                    conversion_factor: line.conversion_factor,
                })),
            }),
        onSuccess: () => {
            void queryClient.invalidateQueries({ queryKey: ['purchases'] });
            void queryClient.invalidateQueries({ queryKey: ['materials'] });
            void queryClient.invalidateQueries({ queryKey: ['owner', 'materials'] });
            void queryClient.invalidateQueries({ queryKey: ['manager', 'materials'] });
            void queryClient.invalidateQueries({ queryKey: ['owner', 'ledgers'] });
            void queryClient.invalidateQueries({ queryKey: ['manager', 'ledgers'] });
            void queryClient.invalidateQueries({ queryKey: ['dashboard'] });
            void queryClient.invalidateQueries({ queryKey: ['suppliers'] });
            void queryClient.invalidateQueries({ queryKey: ['inventory-valuation'] });
            void queryClient.invalidateQueries({ queryKey: ['production'] });
            setIdempotencyKey(crypto.randomUUID());
            onClose();
        },
        onError: (error) => {
            setErrors(mapApiErrors(error));
            setNotice(errorMessage(error));
        },
    });

    const close = () => {
        if (!create.isPending) {
            onClose();
        }
    };

    return (
        <Modal
            open
            onClose={close}
            title="Catat Pembelian"
            description="Pembelian bahan menambah stok cabang."
            size="lg"
            footer={
                <>
                    <Button variant="secondary" disabled={create.isPending} onClick={close}>
                        Batal
                    </Button>
                    <Button
                        loading={create.isPending}
                        disabled={!canSubmit}
                        onClick={() => create.mutate()}
                    >
                        Simpan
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

                {materialsQuery.isLoading ? (
                    <div role="status" className="flex justify-center py-10">
                        <Spinner className="text-brand-primary h-6 w-6" />
                    </div>
                ) : materialsQuery.isError ? (
                    <EmptyState
                        title="Pilihan bahan gagal dimuat"
                        description="Periksa koneksi lalu coba lagi."
                        action={
                            <Button variant="secondary" onClick={() => materialsQuery.refetch()}>
                                Coba lagi
                            </Button>
                        }
                    />
                ) : materials.length === 0 ? (
                    <EmptyState
                        title="Belum ada bahan"
                        description="Tambahkan bahan lewat inventaris sebelum mencatat pembelian."
                    />
                ) : (
                    <>
                        <div className="grid gap-3 sm:grid-cols-2">
                            <Input
                                label="Tanggal"
                                type="date"
                                max={todayIso()}
                                value={form.purchased_at}
                                error={errors.purchased_at}
                                onChange={(event) =>
                                    setForm({ ...form, purchased_at: event.target.value })
                                }
                            />
                            {isOwner ? (
                                <Select
                                    label="Cabang"
                                    value={form.branch_id}
                                    error={errors.branch_id}
                                    required
                                    disabled={branchesQuery.isLoading}
                                    onChange={(event) =>
                                        setForm({ ...form, branch_id: event.target.value })
                                    }
                                >
                                    <option value="">
                                        {branchesQuery.isLoading ? 'Memuat cabang...' : 'Pilih cabang'}
                                    </option>
                                    {(branchesQuery.data?.data ?? []).map((branch) => (
                                        <option key={branch.id} value={branch.id}>
                                            {branch.name}
                                        </option>
                                    ))}
                                </Select>
                            ) : null}
                            <Select
                                label="Pemasok"
                                value={form.supplier_id}
                                error={errors.supplier_id}
                                onChange={(event) =>
                                    setForm({ ...form, supplier_id: event.target.value })
                                }
                            >
                                <option value="">Pilih pemasok (opsional)</option>
                                {suppliers.map((supplier) => (
                                    <option key={supplier.id} value={supplier.id}>
                                        {supplier.name}
                                    </option>
                                ))}
                            </Select>
                            {form.supplier_id === '' ? (
                                <Input
                                    label="Nama pemasok (manual)"
                                    value={form.supplier}
                                    error={errors.supplier}
                                    onChange={(event) =>
                                        setForm({ ...form, supplier: event.target.value })
                                    }
                                />
                            ) : null}
                            <Input
                                label="No. Invoice"
                                maxLength={100}
                                value={form.invoice_number}
                                error={errors.invoice_number}
                                onChange={(event) =>
                                    setForm({ ...form, invoice_number: event.target.value })
                                }
                            />
                            <Select
                                label="Metode Pembayaran"
                                value={form.payment_method}
                                error={errors.payment_method}
                                onChange={(event) =>
                                    setForm({ ...form, payment_method: event.target.value })
                                }
                            >
                                {(['Cash', 'Transfer', 'QRIS', 'Tempo'] as const).map((method) => (
                                    <option key={method} value={method}>
                                        {paymentMethodLabel(method)}
                                    </option>
                                ))}
                            </Select>
                            {form.payment_method === 'Tempo' ? (
                                <Input
                                    label="Jatuh Tempo"
                                    type="date"
                                    min={form.purchased_at || undefined}
                                    value={form.due_date}
                                    error={errors.due_date}
                                    hint="Kosongkan untuk mengikuti termin pembayaran pemasok."
                                    onChange={(event) =>
                                        setForm({ ...form, due_date: event.target.value })
                                    }
                                />
                            ) : null}
                        </div>
                        {isOwner && branchesQuery.isError ? (
                            <div className="flex flex-wrap items-center gap-2 text-xs text-red-600 dark:text-red-400">
                                <span>Cabang gagal dimuat.</span>
                                <Button
                                    variant="secondary"
                                    size="sm"
                                    onClick={() => branchesQuery.refetch()}
                                >
                                    Coba lagi
                                </Button>
                            </div>
                        ) : null}
                        <Textarea
                            label="Catatan"
                            value={form.notes}
                            error={errors.notes}
                            onChange={(event) => setForm({ ...form, notes: event.target.value })}
                        />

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

                            {lines.map((line, index) => {
                                const subtotal = lineSubtotal(line);
                                const baseQuantity = lineBaseQuantity(line);
                                const material = materials.find(
                                    (option) => option.id === line.material_id
                                );

                                return (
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
                                            <div className="sm:col-span-2">
                                                <Select
                                                    label="Bahan"
                                                    value={line.material_id}
                                                    error={
                                                        errors[`items.${index}.material_id`]
                                                    }
                                                    onChange={(event) =>
                                                        selectMaterial(index, event.target.value)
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
                                            </div>
                                            <Select
                                                label="Satuan Beli"
                                                value={line.purchase_unit}
                                                error={errors[`items.${index}.purchase_unit`]}
                                                onChange={(event) =>
                                                    updateLine(index, {
                                                        purchase_unit: event.target.value,
                                                    })
                                                }
                                            >
                                                <option value="">Pilih satuan</option>
                                                {purchaseUnitOptions.map((option) => (
                                                    <option key={option.value} value={option.value}>
                                                        {option.label}
                                                    </option>
                                                ))}
                                            </Select>
                                            <Input
                                                label="Jumlah Beli"
                                                type="number"
                                                min="0.01"
                                                max="999999.99"
                                                step="0.01"
                                                value={line.purchase_quantity}
                                                error={errors[`items.${index}.purchase_quantity`]}
                                                onChange={(event) =>
                                                    updateLine(index, {
                                                        purchase_quantity: event.target.value,
                                                    })
                                                }
                                            />
                                            <Input
                                                label="Harga Satuan Beli"
                                                type="number"
                                                min="0"
                                                max="9999999.99"
                                                step="0.01"
                                                value={line.purchase_unit_cost}
                                                error={
                                                    errors[`items.${index}.purchase_unit_cost`]
                                                }
                                                onChange={(event) =>
                                                    updateLine(index, {
                                                        purchase_unit_cost: event.target.value,
                                                    })
                                                }
                                            />
                                            <Input
                                                label="Konversi"
                                                type="number"
                                                min="0.0001"
                                                max="99999999.9999"
                                                step="0.0001"
                                                value={line.conversion_factor}
                                                error={errors[`items.${index}.conversion_factor`]}
                                                onChange={(event) =>
                                                    updateLine(index, {
                                                        conversion_factor: event.target.value,
                                                    })
                                                }
                                            />
                                        </div>
                                        {material && baseQuantity !== null ? (
                                            <p className="text-light-muted text-xs dark:text-gray-400">
                                                Konversi stok:{' '}
                                                <span className="text-light-text font-medium tabular-nums dark:text-gray-100">
                                                    {quantityWithUnit(baseQuantity, material.unit)}
                                                </span>
                                            </p>
                                        ) : null}
                                        <p className="text-light-muted text-right text-sm dark:text-gray-400">
                                            Subtotal{' '}
                                            <span className="text-light-text tabular-nums dark:text-gray-100">
                                                {subtotal ? formatMoney(subtotal) : '-'}
                                            </span>
                                        </p>
                                    </div>
                                );
                            })}

                            <div className="flex items-center justify-between border-t border-light-border pt-3 font-semibold dark:border-surface-300">
                                <span>Total</span>
                                <span className="tabular-nums">{formatMoney(total)}</span>
                            </div>
                        </div>
                    </>
                )}
            </div>
        </Modal>
    );
}
