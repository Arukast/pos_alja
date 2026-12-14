import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';

import { api } from '../../api/queries';
import type { StockTransfer } from '../../api/types';
import { Button } from '../../components/ui/Button';
import { Modal } from '../../components/ui/Modal';
import { Textarea } from '../../components/ui/Textarea';
import { errorMessage, mapApiErrors } from '../../lib/errors';

// oxlint-disable-next-line react/only-export-components
export function validateStockTransferCancelReason(reason: string): string | null {
    const trimmed = reason.trim();

    return trimmed.length < 3 || trimmed.length > 255
        ? 'Alasan wajib 3-255 karakter.'
        : null;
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

export function CancelStockTransferDialog({
    transfer,
    onClose,
}: {
    transfer: StockTransfer;
    onClose: () => void;
}) {
    const queryClient = useQueryClient();
    const [reason, setReason] = useState('');
    const [error, setError] = useState<string | null>(null);
    const [notice, setNotice] = useState<string | null>(null);

    const mutation = useMutation({
        mutationFn: (value: string) =>
            api.cancelStockTransfer(transfer.id, { reason: value }),
        onSuccess: () => {
            invalidateStockTransferQueries(queryClient);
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
        const validationError = validateStockTransferCancelReason(reason);

        if (validationError) {
            setError(validationError);
            setNotice(null);

            return;
        }

        setError(null);
        setNotice(null);
        mutation.mutate(trimmed);
    };

    const reasonInvalid = validateStockTransferCancelReason(reason) !== null;

    return (
        <Modal
            open
            onClose={onClose}
            title="Batalkan Mutasi Stok"
            description={transfer.transfer_number}
            footer={
                <>
                    <Button variant="secondary" disabled={mutation.isPending} onClick={onClose}>
                        Kembali
                    </Button>
                    <Button
                        variant="danger"
                        loading={mutation.isPending}
                        disabled={reasonInvalid}
                        onClick={submit}
                    >
                        Batalkan Mutasi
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
                    {`Mutasi ${transfer.transfer_number} dari ${transfer.source_branch?.name ?? '-'} ke ${transfer.destination_branch?.name ?? '-'}. Stok sumber akan dikembalikan.`}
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
