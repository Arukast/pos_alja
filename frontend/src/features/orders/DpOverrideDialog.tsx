import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';

import { api } from '../../api/queries';
import type { Invoice } from '../../api/types';
import { Button } from '../../components/ui/Button';
import { Input } from '../../components/ui/Input';
import { Modal } from '../../components/ui/Modal';
import { Textarea } from '../../components/ui/Textarea';
import { errorMessage, mapApiErrors } from '../../lib/errors';

const MIN_REASON = 3;
const MAX_REASON = 255;

/** Owner/Manager authorization for a per-invoice minimum DP; an empty percent clears it. */
export function DpOverrideDialog({
    invoice,
    onClose,
}: {
    invoice: Invoice;
    onClose: () => void;
}) {
    const queryClient = useQueryClient();
    const [percent, setPercent] = useState(invoice.min_dp_override_percent ?? '');
    const [reason, setReason] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [notice, setNotice] = useState<string | null>(null);

    const trimmedPercent = percent.trim();
    const value = trimmedPercent === '' ? null : Number(trimmedPercent);
    const percentValid = value === null || (Number.isFinite(value) && value >= 0 && value <= 100);
    const trimmedReason = reason.trim();
    const reasonValid =
        value === null || (trimmedReason.length >= MIN_REASON && trimmedReason.length <= MAX_REASON);
    const canSubmit = percentValid && reasonValid;

    const mutation = useMutation({
        mutationFn: () =>
            api.overrideInvoiceDp(invoice.id, {
                min_dp_percent: value,
                ...(value === null ? {} : { reason: trimmedReason }),
            }),
        onSuccess: () => {
            void queryClient.invalidateQueries({ queryKey: ['invoice'] });
            void queryClient.invalidateQueries({ queryKey: ['invoices'] });
            void queryClient.invalidateQueries({ queryKey: ['orders'] });
            void queryClient.invalidateQueries({ queryKey: ['cashier', 'invoices'] });
            void queryClient.invalidateQueries({ queryKey: ['dashboard'] });
            onClose();
        },
        onError: (mutationError) => {
            const fieldErrors = mapApiErrors(mutationError);

            setErrors(fieldErrors);
            setNotice(fieldErrors.invoice ?? errorMessage(mutationError));
        },
    });

    const submit = () => {
        if (!canSubmit) {
            return;
        }

        setErrors({});
        setNotice(null);
        mutation.mutate();
    };

    return (
        <Modal
            open
            onClose={onClose}
            title="Atur Minimal DP"
            description={invoice.invoice_number}
            footer={
                <>
                    <Button variant="secondary" onClick={onClose}>
                        Batal
                    </Button>
                    <Button loading={mutation.isPending} disabled={!canSubmit} onClick={submit}>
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

                <p className="text-light-muted-strong text-sm dark:text-gray-400">
                    Berlaku sebelum pembayaran pertama.
                </p>

                <Input
                    label="Minimal DP (%)"
                    type="number"
                    min="0"
                    max="100"
                    step="0.01"
                    inputMode="decimal"
                    className="text-right tabular-nums"
                    value={percent}
                    error={errors.min_dp_percent}
                    hint="Kosongkan untuk memakai ketentuan cabang."
                    onChange={(event) => {
                        setPercent(event.target.value);
                        setErrors((current) => ({ ...current, min_dp_percent: '' }));
                        setNotice(null);
                    }}
                />

                <Textarea
                    label="Alasan"
                    required={trimmedPercent !== ''}
                    maxLength={MAX_REASON}
                    hint="3-255 karakter. Alasan disimpan di riwayat audit."
                    value={reason}
                    error={errors.reason}
                    onChange={(event) => {
                        setReason(event.target.value);
                        setErrors((current) => ({ ...current, reason: '' }));
                        setNotice(null);
                    }}
                />
            </div>
        </Modal>
    );
}
