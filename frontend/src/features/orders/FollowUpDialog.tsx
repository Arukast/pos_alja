import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';

import { api } from '../../api/queries';
import type { Invoice } from '../../api/types';
import { Button } from '../../components/ui/Button';
import { Checkbox } from '../../components/ui/Checkbox';
import { Modal } from '../../components/ui/Modal';
import { Textarea } from '../../components/ui/Textarea';
import { errorMessage } from '../../lib/errors';

/** The server treats a blank note as absent, so the payload keeps the note optional. */
export function buildFollowUpPayload(
    followUp: boolean,
    note: string
): { follow_up: boolean; follow_up_note?: string } {
    const trimmed = note.trim();

    return {
        follow_up: followUp,
        follow_up_note: trimmed === '' ? undefined : trimmed,
    };
}

export function FollowUpDialog({
    invoice,
    onClose,
}: {
    invoice: Invoice;
    onClose: () => void;
}) {
    const queryClient = useQueryClient();
    const [followUp, setFollowUp] = useState(invoice.follow_up);
    const [note, setNote] = useState(invoice.follow_up_note ?? '');
    const [notice, setNotice] = useState<string | null>(null);

    const mutation = useMutation({
        mutationFn: () => api.followUpInvoice(invoice.id, buildFollowUpPayload(followUp, note)),
        onSuccess: () => {
            void queryClient.invalidateQueries({ queryKey: ['invoices'] });
            void queryClient.invalidateQueries({ queryKey: ['invoice'] });
            void queryClient.invalidateQueries({ queryKey: ['orders'] });
            void queryClient.invalidateQueries({ queryKey: ['dashboard'] });
            onClose();
        },
        onError: (error) => setNotice(errorMessage(error)),
    });

    return (
        <Modal
            open
            onClose={onClose}
            title={`Tindak lanjut ${invoice.invoice_number}`}
            description={invoice.customer?.name ?? undefined}
            footer={
                <>
                    <Button variant="secondary" onClick={onClose}>
                        Batal
                    </Button>
                    <Button loading={mutation.isPending} onClick={() => mutation.mutate()}>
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

                <Checkbox
                    label="Tandai perlu tindak lanjut"
                    checked={followUp}
                    onChange={(event) => setFollowUp(event.target.checked)}
                />

                <Textarea
                    label="Catatan tindak lanjut"
                    hint="Opsional, misalnya kapan pelanggan akan dihubungi."
                    maxLength={1000}
                    value={note}
                    onChange={(event) => setNote(event.target.value)}
                />
            </div>
        </Modal>
    );
}
