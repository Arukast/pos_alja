import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';

import { api } from '../../api/queries';
import type { Expense } from '../../api/types';
import { Button } from '../../components/ui/Button';
import { Modal } from '../../components/ui/Modal';
import { Textarea } from '../../components/ui/Textarea';
import { errorMessage, mapApiErrors } from '../../lib/errors';
import { expenseCategoryLabel, paymentMethodLabel } from '../../lib/labels';
import { formatMoney } from '../../lib/money';

export function validateVoidReason(reason: string): string | null {
    const trimmed = reason.trim();

    return trimmed.length < 3 || trimmed.length > 255
        ? 'Alasan wajib 3-255 karakter.'
        : null;
}

export function VoidExpenseDialog({
    expense,
    onClose,
    onVoided,
}: {
    expense: Expense;
    onClose: () => void;
    onVoided?: () => void;
}) {
    const queryClient = useQueryClient();
    const [reason, setReason] = useState('');
    const [error, setError] = useState<string | null>(null);
    const [notice, setNotice] = useState<string | null>(null);

    const mutation = useMutation({
        mutationFn: (value: string) => api.voidExpense(expense.id, { reason: value }),
        onSuccess: () => {
            void queryClient.invalidateQueries({ queryKey: ['expenses'] });
            void queryClient.invalidateQueries({ queryKey: ['report', 'expenses'] });
            void queryClient.invalidateQueries({ queryKey: ['report', 'net-profit'] });
            void queryClient.invalidateQueries({ queryKey: ['dashboard'] });
            onVoided?.();
            onClose();
        },
        onError: (mutationError) => {
            const fieldErrors = mapApiErrors(mutationError);

            setError(fieldErrors.reason ?? null);
            setNotice(errorMessage(mutationError));
        },
    });

    const submit = () => {
        const trimmed = reason.trim();
        const validationError = validateVoidReason(reason);

        if (validationError) {
            setError(validationError);
            setNotice(null);

            return;
        }

        setError(null);
        setNotice(null);
        mutation.mutate(trimmed);
    };

    return (
        <Modal
            open
            onClose={onClose}
            title="Batalkan Pengeluaran"
            description={expense.description ?? undefined}
            footer={
                <>
                    <Button variant="secondary" onClick={onClose}>
                        Kembali
                    </Button>
                    <Button variant="danger" loading={mutation.isPending} onClick={submit}>
                        Batalkan Pengeluaran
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

                <p className="text-light-muted-strong text-sm dark:text-gray-400">
                    {formatMoney(expense.amount)} · {expenseCategoryLabel(expense.category)} ·{' '}
                    {paymentMethodLabel(expense.payment_method)}
                </p>

                <Textarea
                    label="Alasan pembatalan"
                    required
                    maxLength={255}
                    hint="3-255 karakter. Alasan disimpan di riwayat audit."
                    value={reason}
                    error={error ?? undefined}
                    onChange={(event) => setReason(event.target.value)}
                />
            </div>
        </Modal>
    );
}
