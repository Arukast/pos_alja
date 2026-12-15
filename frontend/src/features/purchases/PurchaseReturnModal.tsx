import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';

import { api } from '../../api/queries';
import type { Purchase, PurchaseItem } from '../../api/types';
import { Button } from '../../components/ui/Button';
import { Input } from '../../components/ui/Input';
import { Modal } from '../../components/ui/Modal';
import { Textarea } from '../../components/ui/Textarea';
import { todayIso } from '../../lib/dates';
import { errorMessage, mapApiErrors } from '../../lib/errors';
import { quantityWithUnit } from '../../lib/units';

function remainingQuantity(item: PurchaseItem): string {
    const remaining = Math.max(0, Number(item.quantity) - Number(item.returned_quantity));

    return Number.isFinite(remaining) ? remaining.toFixed(2) : '0.00';
}

export function PurchaseReturnModal({
    purchase,
    onClose,
}: {
    purchase: Purchase;
    onClose: () => void;
}) {
    const queryClient = useQueryClient();
    const [form, setForm] = useState({
        returned_at: todayIso(),
        reason: '',
        notes: '',
        quantities: {} as Record<string, string>,
    });
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [notice, setNotice] = useState<string | null>(null);

    const mutation = useMutation({
        mutationFn: (payload: {
            returned_at: string | null;
            reason: string;
            notes: string | null;
            items: Array<{ purchase_item_id: string; quantity: string }>;
        }) => api.returnPurchase(purchase.id, payload),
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
            onClose();
        },
        onError: (error) => {
            const fieldErrors = mapApiErrors(error);

            setErrors({
                ...(fieldErrors.reason ? { reason: fieldErrors.reason } : {}),
                ...(fieldErrors.returned_at ? { returned_at: fieldErrors.returned_at } : {}),
                ...(fieldErrors.notes ? { notes: fieldErrors.notes } : {}),
                ...(fieldErrors.items ? { items: fieldErrors.items } : {}),
            });
            setNotice(errorMessage(error));
        },
    });

    const submit = () => {
        const nextErrors: Record<string, string> = {};
        const reason = form.reason.trim();

        if (reason.length < 3 || reason.length > 255) {
            nextErrors.reason = 'Alasan wajib 3-255 karakter.';
        }

        const items: Array<{ purchase_item_id: string; quantity: string }> = [];

        for (const item of purchase.items) {
            const raw = (form.quantities[item.id] ?? '').trim();

            if (raw === '') {
                continue;
            }

            const numeric = Number(raw);
            const remaining = Number(remainingQuantity(item));

            if (!Number.isFinite(numeric) || numeric <= 0) {
                nextErrors[`items.${item.id}`] = 'Jumlah retur wajib lebih dari 0.';
                continue;
            }

            if (numeric > remaining + 1e-9) {
                nextErrors[`items.${item.id}`] = 'Jumlah retur melebihi sisa jumlah pembelian.';
                continue;
            }

            items.push({ purchase_item_id: item.id, quantity: raw });
        }

        if (items.length === 0 && !nextErrors.items) {
            nextErrors.items = 'Pilih minimal satu bahan untuk diretur.';
        }

        if (Object.keys(nextErrors).length > 0) {
            setErrors(nextErrors);
            setNotice(null);

            return;
        }

        setErrors({});
        setNotice(null);
        mutation.mutate({
            returned_at: form.returned_at || null,
            reason,
            notes: form.notes.trim() || null,
            items,
        });
    };

    return (
        <Modal
            open
            onClose={onClose}
            title="Retur Pembelian"
            description="Kembalikan bahan ke pemasok dan kurangi stok cabang."
            size="lg"
            footer={
                <>
                    <Button variant="secondary" disabled={mutation.isPending} onClick={onClose}>
                        Batal
                    </Button>
                    <Button loading={mutation.isPending} onClick={submit}>
                        Simpan Retur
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
                    <Input
                        label="Tanggal Retur"
                        type="date"
                        max={todayIso()}
                        value={form.returned_at}
                        error={errors.returned_at}
                        onChange={(event) =>
                            setForm({ ...form, returned_at: event.target.value })
                        }
                    />
                    <Textarea
                        label="Alasan retur"
                        required
                        maxLength={255}
                        hint="3-255 karakter."
                        className="sm:min-h-10"
                        value={form.reason}
                        error={errors.reason}
                        onChange={(event) => setForm({ ...form, reason: event.target.value })}
                    />
                </div>

                <div className="space-y-3">
                    <h3 className="text-sm font-semibold">Bahan yang diretur</h3>
                    {errors.items ? (
                        <p className="text-xs text-red-600 dark:text-red-400">{errors.items}</p>
                    ) : null}
                    {purchase.items.map((item) => {
                        const remaining = remainingQuantity(item);
                        const returnable = Number(remaining) > 0;

                        return (
                            <div
                                key={item.id}
                                className="space-y-3 rounded-xl border border-light-border p-3 dark:border-surface-300"
                            >
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <span className="font-medium break-words">
                                        {item.material?.name ?? '-'}
                                    </span>
                                    <span className="text-light-muted text-xs dark:text-gray-400">
                                        Sisa:{' '}
                                        <span className="text-light-text font-medium tabular-nums dark:text-gray-100">
                                            {quantityWithUnit(remaining, item.material?.unit)}
                                        </span>
                                    </span>
                                </div>
                                <Input
                                    label={`Jumlah retur ${item.material?.name ?? 'bahan'}`}
                                    type="number"
                                    min="0.01"
                                    step="0.01"
                                    max={remaining}
                                    disabled={!returnable}
                                    value={form.quantities[item.id] ?? ''}
                                    error={errors[`items.${item.id}`]}
                                    onChange={(event) =>
                                        setForm({
                                            ...form,
                                            quantities: {
                                                ...form.quantities,
                                                [item.id]: event.target.value,
                                            },
                                        })
                                    }
                                />
                            </div>
                        );
                    })}
                </div>

                <Textarea
                    label="Catatan"
                    maxLength={500}
                    value={form.notes}
                    error={errors.notes}
                    onChange={(event) => setForm({ ...form, notes: event.target.value })}
                />
            </div>
        </Modal>
    );
}
