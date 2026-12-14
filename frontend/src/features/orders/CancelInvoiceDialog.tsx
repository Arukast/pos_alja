import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';

import { api } from '../../api/queries';
import type { Invoice } from '../../api/types';
import { Button } from '../../components/ui/Button';
import { Modal } from '../../components/ui/Modal';
import { Textarea } from '../../components/ui/Textarea';
import { errorMessage, mapApiErrors } from '../../lib/errors';

export function CancelInvoiceDialog({
    invoice,
    onClose,
}: {
    invoice: Invoice;
    onClose: () => void;
}) {
    const queryClient = useQueryClient();
    const [reason, setReason] = useState('');
    const [error, setError] = useState<string | null>(null);
    const [notice, setNotice] = useState<string | null>(null);

    const mutation = useMutation({
        mutationFn: (value: string) => api.cancelInvoice(invoice.id, { reason: value }),
        onSuccess: () => {
            void queryClient.invalidateQueries({ queryKey: ['invoices'] });
            void queryClient.invalidateQueries({ queryKey: ['designer', 'invoices'] });
            void queryClient.invalidateQueries({ queryKey: ['invoice'] });
            void queryClient.invalidateQueries({ queryKey: ['orders'] });
            void queryClient.invalidateQueries({ queryKey: ['dashboard'] });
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

        if (trimmed.length < 3 || trimmed.length > 255) {
            setError('Alasan wajib 3-255 karakter.');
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
            title={`Batalkan ${invoice.invoice_number}`}
            description={invoice.customer?.name ?? undefined}
            footer={
                <>
                    <Button variant="secondary" onClick={onClose}>
                        Kembali
                    </Button>
                    <Button variant="danger" loading={mutation.isPending} onClick={submit}>
                        Batalkan Invoice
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
                    Invoice hanya dapat dibatalkan jika belum dibayar dan semua pesanan masih
                    menunggu produksi (status Antrean).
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
