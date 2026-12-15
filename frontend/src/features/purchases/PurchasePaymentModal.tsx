import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';

import { api } from '../../api/queries';
import type { Purchase } from '../../api/types';
import { Button } from '../../components/ui/Button';
import { Input } from '../../components/ui/Input';
import { Modal } from '../../components/ui/Modal';
import { Select } from '../../components/ui/Select';
import { Textarea } from '../../components/ui/Textarea';
import { todayIso } from '../../lib/dates';
import { errorMessage, mapApiErrors } from '../../lib/errors';
import { paymentMethodLabel } from '../../lib/labels';
import { formatMoney } from '../../lib/money';
import { purchaseRemainingAmount } from '../../lib/purchase';

// oxlint-disable-next-line react/only-export-components
export function validatePurchasePaymentAmount(amount: string, remaining: string): string | null {
    const trimmed = amount.trim();
    const numeric = Number(trimmed);

    if (trimmed === '' || !Number.isFinite(numeric) || numeric <= 0) {
        return 'Jumlah pembayaran wajib lebih dari 0.';
    }

    const remainingNumeric = Number(remaining);

    if (Number.isFinite(remainingNumeric) && numeric > remainingNumeric + 1e-9) {
        return 'Jumlah pembayaran melebihi sisa hutang pembelian.';
    }

    return null;
}

export function PurchasePaymentModal({
    purchase,
    onClose,
}: {
    purchase: Purchase;
    onClose: () => void;
}) {
    const queryClient = useQueryClient();
    const remaining = purchaseRemainingAmount(purchase);
    const [form, setForm] = useState({
        amount: '',
        payment_method: 'Cash',
        paid_at: todayIso(),
        reference_number: '',
        notes: '',
    });
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [notice, setNotice] = useState<string | null>(null);

    const mutation = useMutation({
        mutationFn: (payload: {
            amount: string;
            payment_method: string;
            paid_at: string | null;
            reference_number: string | null;
            notes: string | null;
        }) => api.payPurchase(purchase.id, payload),
        onSuccess: () => {
            void queryClient.invalidateQueries({ queryKey: ['purchases'] });
            void queryClient.invalidateQueries({ queryKey: ['suppliers'] });
            void queryClient.invalidateQueries({ queryKey: ['dashboard'] });
            onClose();
        },
        onError: (error) => {
            setErrors(mapApiErrors(error));
            setNotice(errorMessage(error));
        },
    });

    const submit = () => {
        const amountError = validatePurchasePaymentAmount(form.amount, remaining);

        if (amountError) {
            setErrors({ amount: amountError });
            setNotice(null);

            return;
        }

        setErrors({});
        setNotice(null);
        mutation.mutate({
            amount: form.amount.trim(),
            payment_method: form.payment_method,
            paid_at: form.paid_at || null,
            reference_number: form.reference_number.trim() || null,
            notes: form.notes.trim() || null,
        });
    };

    return (
        <Modal
            open
            onClose={onClose}
            title="Bayar Hutang Pembelian"
            description="Catat pembayaran hutang pembelian tempo."
            footer={
                <>
                    <Button variant="secondary" disabled={mutation.isPending} onClick={onClose}>
                        Batal
                    </Button>
                    <Button loading={mutation.isPending} onClick={submit}>
                        Simpan Pembayaran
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

                <div className="space-y-1 text-sm">
                    <p className="text-light-muted dark:text-gray-400">
                        Sisa hutang:{' '}
                        <span className="text-light-text font-semibold tabular-nums dark:text-gray-100">
                            {formatMoney(remaining)}
                        </span>
                    </p>
                    <p className="text-light-muted-strong break-words dark:text-gray-400">
                        {`${purchase.supplier ?? '-'} · ${purchase.invoice_number ?? '-'} · Total ${formatMoney(purchase.total_amount)}`}
                    </p>
                </div>

                <div className="grid gap-3 sm:grid-cols-2">
                    <Input
                        label="Jumlah Pembayaran"
                        type="number"
                        min="0.01"
                        step="0.01"
                        value={form.amount}
                        error={errors.amount}
                        onChange={(event) => setForm({ ...form, amount: event.target.value })}
                    />
                    <Select
                        label="Metode Pembayaran"
                        value={form.payment_method}
                        error={errors.payment_method}
                        onChange={(event) =>
                            setForm({ ...form, payment_method: event.target.value })
                        }
                    >
                        {(['Cash', 'Transfer', 'QRIS'] as const).map((method) => (
                            <option key={method} value={method}>
                                {paymentMethodLabel(method)}
                            </option>
                        ))}
                    </Select>
                    <Input
                        label="Tanggal Bayar"
                        type="date"
                        max={todayIso()}
                        value={form.paid_at}
                        error={errors.paid_at}
                        onChange={(event) => setForm({ ...form, paid_at: event.target.value })}
                    />
                    <Input
                        label="Nomor Referensi"
                        maxLength={100}
                        value={form.reference_number}
                        error={errors.reference_number}
                        onChange={(event) =>
                            setForm({ ...form, reference_number: event.target.value })
                        }
                    />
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
