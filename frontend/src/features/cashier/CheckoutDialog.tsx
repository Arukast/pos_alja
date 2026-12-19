import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useEffect, useRef, useState } from 'react';
import { useNavigate } from 'react-router';

import { api } from '../../api/queries';
import type { Invoice } from '../../api/types';
import { Badge } from '../../components/ui/Badge';
import { Button } from '../../components/ui/Button';
import { Input } from '../../components/ui/Input';
import { Kbd } from '../../components/ui/Kbd';
import { Modal } from '../../components/ui/Modal';
import { Select } from '../../components/ui/Select';
import { errorMessage, mapApiErrors } from '../../lib/errors';
import { paymentMethodLabel } from '../../lib/labels';
import { formatMoney } from '../../lib/money';
import {
    cashReceivedError,
    dpAmountError,
    firstDpMinimum,
    settlementCashField,
    settlementCashPayload,
    settlementCashValue,
    visibleFieldError,
} from './paymentRules';

type Mode = 'down_payment' | 'settlement';

const modes: { value: Mode; label: string }[] = [
    { value: 'down_payment', label: 'DP' },
    { value: 'settlement', label: 'Pelunasan' },
];

export function CheckoutDialog({
    invoice,
    onClose,
}: {
    invoice: Invoice;
    onClose: () => void;
}) {
    const queryClient = useQueryClient();
    const navigate = useNavigate();
    const [mode, setMode] = useState<Mode>(invoice.status === 0 ? 'down_payment' : 'settlement');
    const [amount, setAmount] = useState('');
    const [cashReceived, setCashReceived] = useState('');
    const [method, setMethod] = useState('Cash');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [notice, setNotice] = useState<string | null>(null);
    const containerRef = useRef<HTMLDivElement>(null);
    const postSubmitActionRef = useRef<'close' | 'receipt'>('close');
    const submitRef = useRef<((action: 'close' | 'receipt') => void) | null>(null);

    useEffect(() => {
        const handleKeyDown = (event: KeyboardEvent) => {
            if (
                event.altKey
                || event.metaKey
                || event.ctrlKey
                || event.repeat
                || event.isComposing
                || event.defaultPrevented
            ) {
                return;
            }

            if (event.key === 'F9') {
                event.preventDefault();
                submitRef.current?.('receipt');

                return;
            }

            if (event.key !== 'F8') {
                return;
            }

            const target = containerRef.current?.querySelector<HTMLElement>(
                '[data-shortcut-payment="true"]'
            );

            if (!target) {
                return;
            }

            event.preventDefault();
            target.focus();
        };

        document.addEventListener('keydown', handleKeyDown);

        return () => {
            document.removeEventListener('keydown', handleKeyDown);
        };
    }, []);

    const isFirstDp = Number(invoice.dp_amount) === 0;
    const minPercent = Number(invoice.effective_min_dp_percent ?? 70);
    const minimum = isFirstDp ? firstDpMinimum(invoice.grand_total, minPercent) : 0;
    const isCash = method === 'Cash';

    const refresh = () => {
        void queryClient.invalidateQueries({ queryKey: ['invoices'] });
        void queryClient.invalidateQueries({ queryKey: ['cashier', 'invoices'] });
        void queryClient.invalidateQueries({ queryKey: ['designer', 'invoices'] });
        void queryClient.invalidateQueries({ queryKey: ['cashier', 'pickup'] });
        void queryClient.invalidateQueries({ queryKey: ['dashboard'] });
        void queryClient.invalidateQueries({ queryKey: ['invoice'] });
    };

    const handleApiError = (error: unknown) => {
        postSubmitActionRef.current = 'close';
        const mapped = mapApiErrors(error);
        const visibleError = visibleFieldError(mode, method, mapped);

        setErrors(mapped);
        setNotice(visibleError ? null : errorMessage(error));
    };

    const downPayment = useMutation({
        mutationFn: () =>
            api.downPayment(invoice.id, {
                amount: Number(amount),
                payment_method: method,
                cash_received: cashReceived === '' || method !== 'Cash' ? null : Number(cashReceived),
            }),
        onSuccess: () => {
            const action = postSubmitActionRef.current;
            postSubmitActionRef.current = 'close';
            refresh();
            onClose();
            if (action === 'receipt') {
                navigate(`/orders/${invoice.id}/receipt`);
            }
        },
        onError: handleApiError,
    });

    const settle = useMutation({
        mutationFn: () =>
            api.settle(invoice.id, {
                payment_method: method,
                cash_received: settlementCashPayload(method, cashReceived, settlementAmount),
            }),
        onSuccess: () => {
            const action = postSubmitActionRef.current;
            postSubmitActionRef.current = 'close';
            refresh();
            onClose();
            if (action === 'receipt') {
                navigate(`/orders/${invoice.id}/receipt`);
            }
        },
        onError: handleApiError,
    });

    const submit = (action: 'close' | 'receipt') => {
        if (downPayment.isPending || settle.isPending) {
            return;
        }

        postSubmitActionRef.current = action;

        setErrors({});
        setNotice(null);
        if (mode === 'down_payment') {
            const error = dpAmountError(amount, minimum);

            if (error) {
                postSubmitActionRef.current = 'close';
                setErrors({ amount: error });

                return;
            }

            downPayment.mutate();
        } else {
            const error = isCash ? cashReceivedError(cashReceived, settlementAmount) : null;

            if (error) {
                postSubmitActionRef.current = 'close';
                setErrors({ cash_received: error });

                return;
            }

            settle.mutate();
        }
    };

    useEffect(() => {
        submitRef.current = submit;
    });

    const switchMode = (next: Mode) => {
        setMode(next);
        setErrors({});
        setNotice(null);
    };

    // Display only: the server recomputes the settlement amount from the receivable.
    const receivable = Number(invoice.accounts_receivable);
    const settlementAmount = Math.round(receivable * 100) / 100;
    const field = settlementCashField(method, settlementAmount);
    const cashValue = Number(cashReceived);
    const change =
        cashReceived !== '' && Number.isFinite(cashValue) ? cashValue - settlementAmount : null;

    const methodField = (
        <Select
            label="Metode pembayaran"
            value={method}
            onChange={(event) => {
                setMethod(event.target.value);
                if (event.target.value !== 'Cash') {
                    setCashReceived('');
                }
                setErrors((current) => ({ ...current, cash_received: '' }));
                setNotice(null);
            }}
        >
            <option value="Cash">{paymentMethodLabel('Cash')}</option>
            <option value="Transfer">{paymentMethodLabel('Transfer')}</option>
            <option value="QRIS">{paymentMethodLabel('QRIS')}</option>
        </Select>
    );

    const cashField = (
        <Input
            label="Uang diterima"
            type="number"
            min="0"
            inputMode="numeric"
            className="text-right tabular-nums"
            value={cashReceived}
            error={errors.cash_received}
            onChange={(event) => setCashReceived(event.target.value)}
            hint="Opsional."
        />
    );

    return (
        <Modal
            open
            onClose={onClose}
            title={`Pembayaran ${invoice.invoice_number}`}
            description={invoice.customer?.name ?? undefined}
            footer={
                <>
                    <Button variant="secondary" onClick={onClose}>
                        Batal
                    </Button>
                    <Button
                        variant="secondary"
                        className="coarse:min-h-12"
                        loading={downPayment.isPending || settle.isPending}
                        aria-keyshortcuts="F9"
                        onClick={() => submit('receipt')}
                    >
                        Bayar &amp; Cetak Nota <Kbd label="Pintasan F9">F9</Kbd>
                    </Button>
                    <Button
                        className="coarse:min-h-12"
                        loading={downPayment.isPending || settle.isPending}
                        onClick={() => submit('close')}
                    >
                        Konfirmasi
                    </Button>
                </>
            }
        >
            <div ref={containerRef} className="space-y-4">
                {notice ? (
                    <p
                        role="alert"
                        className="rounded-button border border-error/20 bg-error-container px-3 py-2 text-body-sm text-on-error-container"
                    >
                        {notice}
                    </p>
                ) : null}

                <dl className="space-y-2 rounded-xl border border-outline-variant bg-surface-container px-4 py-3 text-sm">
                    <div className="flex items-center justify-between gap-4">
                        <dt className="text-on-surface-variant">Total</dt>
                        <dd className="text-on-surface font-semibold tabular-nums">
                            {formatMoney(invoice.grand_total)}
                        </dd>
                    </div>
                    {Number(invoice.dp_amount) > 0 ? (
                        <div className="flex items-center justify-between gap-4">
                            <dt className="text-on-surface-variant">DP</dt>
                            <dd className="text-on-surface font-semibold tabular-nums">
                                {formatMoney(invoice.dp_amount)}
                            </dd>
                        </div>
                    ) : null}
                    {Number(invoice.priority_fee) > 0 ? (
                        <div className="flex items-center justify-between gap-4">
                            <dt className="text-on-surface-variant">Biaya prioritas</dt>
                            <dd className="text-on-surface font-semibold tabular-nums">
                                {formatMoney(invoice.priority_fee)}
                            </dd>
                        </div>
                    ) : null}
                    {Number(invoice.discount) > 0 ? (
                        <div className="flex items-center justify-between gap-4">
                            <dt className="text-on-surface-variant">Diskon</dt>
                            <dd className="text-on-surface font-semibold tabular-nums">
                                {formatMoney(invoice.discount)}
                            </dd>
                        </div>
                    ) : null}
                    <div className="flex items-center justify-between gap-4 border-t border-outline-variant pt-2">
                        <dt className="text-on-surface font-medium">Sisa Tagihan</dt>
                        <dd className="text-on-surface font-semibold tabular-nums">
                            {formatMoney(invoice.accounts_receivable)}
                        </dd>
                    </div>
                </dl>

                <div
                    role="group"
                    aria-label="Jenis pembayaran"
                    className="inline-flex rounded-xl border border-outline-variant bg-surface-container p-1"
                >
                    {modes.map((option) => (
                        <button
                            key={option.value}
                            type="button"
                            aria-pressed={mode === option.value}
                            onClick={() => switchMode(option.value)}
                            className={
                                mode === option.value
                                    ? 'bg-surface text-on-surface rounded-lg px-4 py-1.5 text-sm font-semibold'
                                    : 'text-on-surface-variant hover:text-on-surface rounded-lg px-4 py-1.5 text-sm font-medium transition'
                            }
                        >
                            {option.label}
                        </button>
                    ))}
                </div>

                {mode === 'down_payment' ? (
                    <>
                        {invoice.min_dp_override_percent != null ? (
                            <div className="flex flex-wrap items-center gap-2">
                                <Badge tone="warning">Diatur khusus</Badge>
                            </div>
                        ) : null}
                        <Input
                            label="Jumlah Pembayaran"
                            labelAccessory={<Kbd label="Pintasan F8">F8</Kbd>}
                            data-shortcut-payment="true"
                            aria-keyshortcuts="F8"
                            type="number"
                            min={minimum}
                            required
                            inputMode="numeric"
                            className="text-right tabular-nums"
                            value={amount}
                            error={errors.amount}
                            hint={
                                isFirstDp
                                    ? `Minimal ${formatMoney(minimum)} (${minPercent}% dari total pesanan).`
                                    : undefined
                            }
                            onChange={(event) => {
                                setAmount(event.target.value);
                                setErrors((current) => ({ ...current, amount: '' }));
                            }}
                        />
                        {methodField}
                        {method === 'Cash' ? cashField : null}
                    </>
                ) : (
                    <>
                        {methodField}
                        <Input
                            label={field.label}
                            labelAccessory={<Kbd label="Pintasan F8">F8</Kbd>}
                            data-shortcut-payment="true"
                            aria-keyshortcuts="F8"
                            type="number"
                            min="0"
                            inputMode="numeric"
                            className="text-right tabular-nums"
                            value={settlementCashValue(method, cashReceived, settlementAmount)}
                            error={isCash ? errors.cash_received : undefined}
                            onChange={(event) => {
                                setCashReceived(event.target.value);
                                setErrors((current) => ({ ...current, cash_received: '' }));
                            }}
                            required={field.required}
                            readOnly={field.readOnly}
                            hint={field.hint}
                        />
                        {field.showChange && change !== null ? (

                            <div className="flex items-center justify-between rounded-xl border border-outline-variant bg-surface-container px-4 py-2.5 text-sm">
                                <span
                                    className={
                                        change < 0
                                            ? 'text-error'
                                            : 'text-on-surface-variant'
                                    }
                                >
                                    {change < 0 ? 'Kurang' : 'Kembalian'}
                                </span>
                                <span
                                    className={
                                        change < 0
                                            ? 'text-error font-semibold tabular-nums'
                                            : 'text-on-surface font-semibold tabular-nums'
                                    }
                                >
                                    {formatMoney(Math.abs(change))}
                                </span>
                            </div>
                        ) : null}
                    </>
                )}
            </div>
        </Modal>
    );
}
