import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';

import { api } from '../../api/queries';
import type { Invoice } from '../../api/types';
import { Button } from '../../components/ui/Button';
import { Input } from '../../components/ui/Input';
import { Modal } from '../../components/ui/Modal';
import { Textarea } from '../../components/ui/Textarea';
import { errorMessage, mapApiErrors } from '../../lib/errors';
import { formatMoney } from '../../lib/money';

const MIN_REASON = 3;
const MAX_REASON = 255;

/** Owner/Manager audited manual discount; the amount replaces the stored invoice discount. */
export function InvoiceDiscountDialog({
    invoice,
    onClose,
}: {
    invoice: Invoice;
    onClose: () => void;
}) {
    const queryClient = useQueryClient();
    const [amount, setAmount] = useState(invoice.discount);
    const [reason, setReason] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [notice, setNotice] = useState<string | null>(null);

    const trimmedAmount = amount.trim();
    const discountValue = Number(trimmedAmount);
    const amountValid = trimmedAmount !== '' && Number.isFinite(discountValue) && discountValue >= 0;
    const trimmedReason = reason.trim();
    const reasonValid = trimmedReason.length >= MIN_REASON && trimmedReason.length <= MAX_REASON;
    const canSubmit = amountValid && reasonValid;
    // grand_total already reflects the stored discount, so add it back before applying the replacement.
    const belowCost =
        amountValid &&
        Number(invoice.grand_total) + Number(invoice.discount) - discountValue <
            Number(invoice.total_cost ?? 0);

    const mutation = useMutation({
        mutationFn: () =>
            api.applyInvoiceDiscount(invoice.id, {
                discount: discountValue,
                reason: trimmedReason,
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
            title="Atur Diskon"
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
                        className="rounded-button border border-error/20 bg-error-container px-3 py-2 text-body-sm text-on-error-container"
                    >
                        {notice}
                    </p>
                ) : null}

                <p className="text-on-surface-variant text-sm">
                    Diskon manual menggantikan diskon invoice yang tersimpan.
                </p>

                <Input
                    label="Diskon"
                    type="number"
                    min="0"
                    inputMode="numeric"
                    className="text-right tabular-nums"
                    value={amount}
                    error={errors.discount}
                    hint={`Total saat ini ${formatMoney(invoice.grand_total)}.`}
                    onChange={(event) => {
                        setAmount(event.target.value);
                        setErrors((current) => ({ ...current, discount: '' }));
                        setNotice(null);
                    }}
                />

                {belowCost ? (
                    <p
                        role="status"
                        className="rounded-button border border-warning/20 bg-warning-container px-3 py-2 text-body-sm text-on-warning-container"
                    >
                        Total setelah diskon lebih kecil dari biaya dasar
                    </p>
                ) : null}

                <Textarea
                    label="Alasan"
                    required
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
