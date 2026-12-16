import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';

import { api, type CancelInvoicePayload } from '../../api/queries';
import type { Invoice } from '../../api/types';
import { Button } from '../../components/ui/Button';
import { Input } from '../../components/ui/Input';
import { Modal } from '../../components/ui/Modal';
import { Select } from '../../components/ui/Select';
import { Textarea } from '../../components/ui/Textarea';
import { errorMessage, mapApiErrors } from '../../lib/errors';
import { formatMoney } from '../../lib/money';

const MIN_REASON = 3;
const MAX_REASON = 255;
const REFUND_METHODS = ['Cash', 'Transfer', 'QRIS'] as const;

export type CancelFault = 'customer_fault' | 'shop_fault';
export type RefundMethod = (typeof REFUND_METHODS)[number];

export interface CancelFormValues {
    isPaid: boolean;
    reason: string;
    fault: CancelFault;
    refundMethod: string;
    refundAmount: string;
    refundNotes: string;
}

export function isPaidInvoice(invoice: Invoice): boolean {
    return Number(invoice.dp_amount) > 0;
}

export function validateCancelForm(
    values: CancelFormValues,
    dpAmount: number
): Record<string, string> {
    const errors: Record<string, string> = {};
    const trimmedReason = values.reason.trim();

    if (trimmedReason.length < MIN_REASON || trimmedReason.length > MAX_REASON) {
        errors.reason = 'Alasan wajib 3-255 karakter.';
    }

    if (values.isPaid && values.fault === 'shop_fault') {
        if (!REFUND_METHODS.includes(values.refundMethod as RefundMethod)) {
            errors.refund_method = 'Metode pengembalian dana wajib dipilih.';
        }

        const trimmedAmount = values.refundAmount.trim();
        const amount = Number(trimmedAmount);

        if (trimmedAmount === '' || !Number.isFinite(amount) || amount <= 0) {
            errors.refund_amount = 'Jumlah pengembalian harus lebih dari 0.';
        } else if (amount > dpAmount) {
            errors.refund_amount = 'Jumlah pengembalian tidak boleh melebihi total pembayaran.';
        }
    }

    return errors;
}

export function buildCancelPayload(values: CancelFormValues): CancelInvoicePayload {
    const payload: CancelInvoicePayload = { reason: values.reason.trim() };

    if (!values.isPaid) {
        return payload;
    }

    payload.fault = values.fault;

    if (values.fault === 'shop_fault') {
        payload.refund_method = values.refundMethod as RefundMethod;
        payload.refund_amount = Number(values.refundAmount.trim());

        const notes = values.refundNotes.trim();

        if (notes !== '') {
            payload.refund_notes = notes;
        }
    }

    return payload;
}

export function CancelInvoiceDialog({
    invoice,
    onClose,
}: {
    invoice: Invoice;
    onClose: () => void;
}) {
    const queryClient = useQueryClient();
    const isPaid = isPaidInvoice(invoice);
    const dpAmount = Number(invoice.dp_amount);
    const [reason, setReason] = useState('');
    const [fault, setFault] = useState<CancelFault>('customer_fault');
    const [refundMethod, setRefundMethod] = useState<RefundMethod | ''>('');
    const [refundAmount, setRefundAmount] = useState(invoice.dp_amount);
    const [refundNotes, setRefundNotes] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [notice, setNotice] = useState<string | null>(null);

    const mutation = useMutation({
        mutationFn: (payload: CancelInvoicePayload) => api.cancelInvoice(invoice.id, payload),
        onSuccess: () => {
            void queryClient.invalidateQueries({ queryKey: ['invoices'] });
            void queryClient.invalidateQueries({ queryKey: ['designer', 'invoices'] });
            void queryClient.invalidateQueries({ queryKey: ['invoice'] });
            void queryClient.invalidateQueries({ queryKey: ['orders'] });
            void queryClient.invalidateQueries({ queryKey: ['dashboard'] });
            void queryClient.invalidateQueries({ queryKey: ['cashier', 'pickup'] });
            void queryClient.invalidateQueries({ queryKey: ['cashier', 'invoices'] });
            void queryClient.invalidateQueries({ queryKey: ['cashier', 'dashboard'] });
            void queryClient.invalidateQueries({ queryKey: ['cashier', 'shifts'] });
            void queryClient.invalidateQueries({ queryKey: ['shifts'] });
            void queryClient.invalidateQueries({ queryKey: ['reports'] });
            onClose();
        },
        onError: (mutationError) => {
            const fieldErrors = mapApiErrors(mutationError);

            setErrors(fieldErrors);
            setNotice(fieldErrors.invoice ?? fieldErrors.reason ?? errorMessage(mutationError));
        },
    });

    const clearError = (field: string) => {
        setErrors((current) => ({ ...current, [field]: '' }));
        setNotice(null);
    };

    const submit = () => {
        const values: CancelFormValues = {
            isPaid,
            reason,
            fault,
            refundMethod,
            refundAmount,
            refundNotes,
        };
        const validationErrors = validateCancelForm(values, dpAmount);

        if (Object.keys(validationErrors).length > 0) {
            setErrors(validationErrors);
            setNotice(null);

            return;
        }

        setErrors({});
        setNotice(null);
        mutation.mutate(buildCancelPayload(values));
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
                    Invoice dapat dibatalkan selama belum ada item yang diambil. Untuk invoice yang
                    sudah dibayar, pilih penyebab pembatalan untuk menentukan DP hangus atau
                    pengembalian dana.
                </p>

                {isPaid ? (
                    <fieldset className="space-y-2">
                        <legend className="text-light-muted block text-[10px] font-semibold tracking-wider uppercase dark:text-gray-400">
                            Penyebab pembatalan
                        </legend>
                        <label className="flex min-h-10 items-start gap-3 text-sm">
                            <input
                                type="radio"
                                name="cancel_fault"
                                value="customer_fault"
                                checked={fault === 'customer_fault'}
                                onChange={() => {
                                    setFault('customer_fault');
                                    setErrors((current) => ({
                                        ...current,
                                        refund_method: '',
                                        refund_amount: '',
                                    }));
                                    setNotice(null);
                                }}
                                className="text-brand-fill focus:ring-brand-fill/40 border-light-muted mt-1 h-4 w-4 focus:border-brand-fill focus:ring-2 dark:bg-surface-700"
                            />
                            <span>Kesalahan Pelanggan (DP Hangus / Tidak Dikembalikan)</span>
                        </label>
                        <label className="flex min-h-10 items-start gap-3 text-sm">
                            <input
                                type="radio"
                                name="cancel_fault"
                                value="shop_fault"
                                checked={fault === 'shop_fault'}
                                onChange={() => {
                                    setFault('shop_fault');
                                    setNotice(null);
                                }}
                                className="text-brand-fill focus:ring-brand-fill/40 border-light-muted mt-1 h-4 w-4 focus:border-brand-fill focus:ring-2 dark:bg-surface-700"
                            />
                            <span>Kesalahan Percetakan (Pengembalian Dana / Refund)</span>
                        </label>
                    </fieldset>
                ) : null}

                {isPaid && fault === 'shop_fault' ? (
                    <>
                        <Select
                            label="Metode Pengembalian"
                            required
                            value={refundMethod}
                            error={errors.refund_method}
                            onChange={(event) => {
                                setRefundMethod(event.target.value as RefundMethod | '');
                                clearError('refund_method');
                            }}
                        >
                            <option value="">Pilih metode</option>
                            {REFUND_METHODS.map((method) => (
                                <option key={method} value={method}>
                                    {method}
                                </option>
                            ))}
                        </Select>

                        <Input
                            label="Jumlah Pengembalian"
                            type="number"
                            min="0"
                            step="0.01"
                            inputMode="decimal"
                            required
                            className="text-right tabular-nums"
                            value={refundAmount}
                            error={errors.refund_amount}
                            hint={`Maksimal ${formatMoney(invoice.dp_amount)}.`}
                            onChange={(event) => {
                                setRefundAmount(event.target.value);
                                clearError('refund_amount');
                            }}
                        />

                        <Textarea
                            label="Catatan"
                            maxLength={500}
                            hint="Opsional. Catatan disimpan bersama pengembalian dana."
                            value={refundNotes}
                            onChange={(event) => {
                                setRefundNotes(event.target.value);
                                setNotice(null);
                            }}
                        />
                    </>
                ) : null}

                <Textarea
                    label="Alasan pembatalan"
                    required
                    maxLength={MAX_REASON}
                    hint="3-255 karakter. Alasan disimpan di riwayat audit."
                    value={reason}
                    error={errors.reason}
                    onChange={(event) => {
                        setReason(event.target.value);
                        clearError('reason');
                    }}
                />
            </div>
        </Modal>
    );
}
