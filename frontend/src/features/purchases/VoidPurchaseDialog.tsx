import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';

import { api } from '../../api/queries';
import type { Purchase } from '../../api/types';
import { Button } from '../../components/ui/Button';
import { Modal } from '../../components/ui/Modal';
import { Textarea } from '../../components/ui/Textarea';
import { errorMessage, mapApiErrors } from '../../lib/errors';
import { formatMoney } from '../../lib/money';

// oxlint-disable-next-line react/only-export-components
export function validateVoidPurchaseReason(reason: string): string | null {
    const trimmed = reason.trim();

    return trimmed.length < 3 || trimmed.length > 255
        ? 'Alasan wajib 3-255 karakter.'
        : null;
}

export function VoidPurchaseDialog({
    purchase,
    onClose,
}: {
    purchase: Purchase;
    onClose: () => void;
}) {
    const queryClient = useQueryClient();
    const [reason, setReason] = useState('');
    const [error, setError] = useState<string | null>(null);
    const [notice, setNotice] = useState<string | null>(null);

    const mutation = useMutation({
        mutationFn: (value: string) => api.voidPurchase(purchase.id, { reason: value }),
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
        onError: (mutationError) => {
            const fieldErrors = mapApiErrors(mutationError);

            setError(fieldErrors.reason ?? null);
            setNotice(errorMessage(mutationError));
        },
    });

    const submit = () => {
        const trimmed = reason.trim();
        const validationError = validateVoidPurchaseReason(reason);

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
            title="Batalkan Pembelian"
            description={purchase.supplier ?? undefined}
            footer={
                <>
                    <Button variant="secondary" disabled={mutation.isPending} onClick={onClose}>
                        Kembali
                    </Button>
                    <Button variant="danger" loading={mutation.isPending} onClick={submit}>
                        Batalkan Pembelian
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

                <p className="text-light-muted-strong text-sm break-words dark:text-gray-400">
                    {`Pembatalan pembelian ${purchase.supplier ?? '-'}${purchase.invoice_number ? ` (${purchase.invoice_number})` : ''} sebesar ${formatMoney(purchase.total_amount)} akan mengembalikan stok bahan dan tercatat di riwayat audit.`}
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
