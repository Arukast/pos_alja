import { useMutation, useQuery, useQueryClient, type QueryClient } from '@tanstack/react-query';
import { useState } from 'react';

import {
    api,
    type CloseCashierShiftPayload,
    type OpenCashierShiftPayload,
} from '../../api/queries';
import type { CashierShift } from '../../api/types';
import { Badge } from '../../components/ui/Badge';
import { Button } from '../../components/ui/Button';
import { Card, CardBody } from '../../components/ui/Card';
import { Input } from '../../components/ui/Input';
import { Modal } from '../../components/ui/Modal';
import { Spinner } from '../../components/ui/Spinner';
import { Textarea } from '../../components/ui/Textarea';
import { cn } from '../../lib/cn';
import { formatDateTime } from '../../lib/dates';
import { errorMessage, mapApiErrors } from '../../lib/errors';
import { formatMoney } from '../../lib/money';

export type ShiftVarianceLabel = 'Kurang' | 'Lebih' | 'Pas';

export interface ShiftVariancePreview {
    variance: number;
    label: ShiftVarianceLabel;
    amount: string;
    className: string;
}

export function parseShiftAmount(value: string): number | null {
    const trimmed = value.trim();

    if (trimmed === '') {
        return null;
    }

    const numeric = Number(trimmed);

    return Number.isFinite(numeric) && numeric >= 0 ? numeric : null;
}

export function validateShiftAmount(
    value: string,
    field: 'opening_cash' | 'counted_cash'
): string | null {
    if (parseShiftAmount(value) !== null) {
        return null;
    }

    return field === 'opening_cash'
        ? 'Saldo awal wajib berupa angka 0 atau lebih.'
        : 'Kas fisik wajib berupa angka 0 atau lebih.';
}

export function formatSignedMoney(value: string | number | null | undefined): string {
    if (value === null || value === undefined) {
        return '-';
    }

    const numeric = typeof value === 'number' ? value : Number.parseFloat(value);

    if (!Number.isFinite(numeric) || numeric === 0) {
        return formatMoney(0);
    }

    const rounded = Math.round(numeric * 100) / 100;

    return rounded > 0 ? `+${formatMoney(rounded)}` : formatMoney(rounded);
}

export function varianceTextClass(value: string | number | null | undefined): string {
    const numeric =
        typeof value === 'number' ? value : Number.parseFloat(String(value ?? ''));

    if (!Number.isFinite(numeric) || numeric === 0) {
        return 'text-light-text dark:text-gray-100';
    }

    return numeric < 0
        ? 'text-red-600 dark:text-red-400'
        : 'text-amber-600 dark:text-amber-400';
}

export function variancePreview(
    countedCash: string,
    expectedCash: string
): ShiftVariancePreview | null {
    const counted = parseShiftAmount(countedCash);
    const expected = Number.parseFloat(expectedCash);

    if (counted === null || !Number.isFinite(expected)) {
        return null;
    }

    const variance = Math.round((counted - expected) * 100) / 100;
    const className = varianceTextClass(variance);

    if (variance < 0) {
        return {
            variance,
            label: 'Kurang',
            amount: formatSignedMoney(variance),
            className,
        };
    }

    if (variance > 0) {
        return {
            variance,
            label: 'Lebih',
            amount: formatSignedMoney(variance),
            className,
        };
    }

    return {
        variance: 0,
        label: 'Pas',
        amount: formatSignedMoney(0),
        className,
    };
}

export function invalidateShiftQueries(queryClient: QueryClient): void {
    void queryClient.invalidateQueries({ queryKey: ['cashier-shifts'] });
    void queryClient.invalidateQueries({ queryKey: ['dashboard'] });
    void queryClient.invalidateQueries({ queryKey: ['cashier'] });
    void queryClient.invalidateQueries({ queryKey: ['reports'] });
}

export function ShiftStatusBadge({ status }: { status: CashierShift['status'] }) {
    return status === 'open' ? (
        <Badge tone="warning">Buka</Badge>
    ) : (
        <Badge tone="neutral">Ditutup</Badge>
    );
}

function ShiftSummaryGrid({ shift }: { shift: CashierShift }) {
    const items: Array<{ label: string; value: string }> = [
        { label: 'Saldo Awal', value: formatMoney(shift.opening_cash) },
        { label: 'Kas Masuk Tunai', value: formatMoney(shift.cash_payments_total) },
        { label: 'Pengeluaran Tunai', value: formatMoney(shift.cash_expenses_total) },
        { label: 'Refund Tunai', value: formatMoney(shift.cash_refunds_total) },
        { label: 'Kas Diharapkan', value: formatMoney(shift.expected_cash) },
    ];

    return (
        <dl className="grid grid-cols-2 gap-x-4 gap-y-2 text-sm sm:grid-cols-3 xl:grid-cols-5">
            {items.map((item) => (
                <div key={item.label} className="min-w-0">
                    <dt className="text-light-muted text-[10px] font-semibold uppercase tracking-wider dark:text-gray-400">
                        {item.label}
                    </dt>
                    <dd className="text-light-text mt-0.5 font-semibold tabular-nums dark:text-gray-100">
                        {item.value}
                    </dd>
                </div>
            ))}
        </dl>
    );
}

function OpenShiftModal({ onClose }: { onClose: () => void }) {
    const queryClient = useQueryClient();
    const [openingCash, setOpeningCash] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [notice, setNotice] = useState<string | null>(null);

    const mutation = useMutation({
        mutationFn: (payload: OpenCashierShiftPayload) => api.openCashierShift(payload),
        onSuccess: () => {
            invalidateShiftQueries(queryClient);
            onClose();
        },
        onError: (mutationError) => {
            setErrors(mapApiErrors(mutationError));
            setNotice(errorMessage(mutationError));
        },
    });

    const submit = () => {
        const validationError = validateShiftAmount(openingCash, 'opening_cash');

        if (validationError) {
            setErrors({ opening_cash: validationError });
            setNotice(null);

            return;
        }

        setErrors({});
        setNotice(null);
        mutation.mutate({ opening_cash: Number(openingCash.trim()) });
    };

    return (
        <Modal
            open
            onClose={onClose}
            title="Buka Kasir"
            description="Catat saldo awal laci kasir sebelum melayani transaksi."
            footer={
                <>
                    <Button variant="secondary" onClick={onClose}>
                        Batal
                    </Button>
                    <Button loading={mutation.isPending} onClick={submit}>
                        Buka Kasir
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

                <Input
                    label="Saldo Awal"
                    type="number"
                    min="0"
                    step="0.01"
                    inputMode="decimal"
                    required
                    className="text-right tabular-nums"
                    value={openingCash}
                    error={errors.opening_cash}
                    hint="Masukkan jumlah uang tunai di laci kasir saat shift dimulai."
                    onChange={(event) => {
                        setOpeningCash(event.target.value);
                        setErrors((current) => ({ ...current, opening_cash: '' }));
                        setNotice(null);
                    }}
                />
            </div>
        </Modal>
    );
}

export function CloseShiftModal({
    shift,
    title = 'Tutup Kasir',
    description = 'Hitung kas fisik laci kasir dan catat selisihnya.',
    confirmLabel = 'Tutup Kasir',
    onClose,
}: {
    shift: CashierShift;
    title?: string;
    description?: string;
    confirmLabel?: string;
    onClose: () => void;
}) {
    const queryClient = useQueryClient();
    const [countedCash, setCountedCash] = useState('');
    const [notes, setNotes] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [notice, setNotice] = useState<string | null>(null);
    const preview = variancePreview(countedCash, shift.expected_cash);

    const mutation = useMutation({
        mutationFn: (payload: CloseCashierShiftPayload) =>
            api.closeCashierShift(shift.id, payload),
        onSuccess: () => {
            invalidateShiftQueries(queryClient);
            onClose();
        },
        onError: (mutationError) => {
            setErrors(mapApiErrors(mutationError));
            setNotice(errorMessage(mutationError));
        },
    });

    const submit = () => {
        const validationError = validateShiftAmount(countedCash, 'counted_cash');

        if (validationError) {
            setErrors({ counted_cash: validationError });
            setNotice(null);

            return;
        }

        setErrors({});
        setNotice(null);

        const payload: CloseCashierShiftPayload = {
            counted_cash: Number(countedCash.trim()),
        };
        const trimmedNotes = notes.trim();

        if (trimmedNotes !== '') {
            payload.notes = trimmedNotes;
        }

        mutation.mutate(payload);
    };

    return (
        <Modal
            open
            onClose={onClose}
            title={title}
            description={description}
            footer={
                <>
                    <Button variant="secondary" onClick={onClose}>
                        Batal
                    </Button>
                    <Button loading={mutation.isPending} onClick={submit}>
                        {confirmLabel}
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

                <ShiftSummaryGrid shift={shift} />

                <Input
                    label="Kas Fisik"
                    type="number"
                    min="0"
                    step="0.01"
                    inputMode="decimal"
                    required
                    className="text-right tabular-nums"
                    value={countedCash}
                    error={errors.counted_cash}
                    hint="Jumlah uang tunai yang dihitung secara fisik di laci kasir."
                    onChange={(event) => {
                        setCountedCash(event.target.value);
                        setErrors((current) => ({ ...current, counted_cash: '' }));
                        setNotice(null);
                    }}
                />

                <div className="border-light-border bg-light-surface-2/60 rounded-xl border px-3 py-2.5 dark:border-surface-300 dark:bg-surface-600/40">
                    <p className="text-light-muted text-[10px] font-semibold uppercase tracking-wider dark:text-gray-400">
                        Selisih Kas
                    </p>
                    {preview ? (
                        <p
                            className={cn(
                                'mt-1 flex flex-wrap items-center gap-2 text-base font-bold tabular-nums',
                                preview.className
                            )}
                        >
                            <span>{preview.amount}</span>
                            <span className="text-xs font-semibold">{preview.label}</span>
                        </p>
                    ) : (
                        <p className="text-light-muted mt-1 text-sm dark:text-gray-400">
                            Masukkan kas fisik untuk melihat selisih.
                        </p>
                    )}
                </div>

                <Textarea
                    label="Catatan"
                    maxLength={1000}
                    hint="Opsional."
                    value={notes}
                    error={errors.notes}
                    onChange={(event) => {
                        setNotes(event.target.value);
                        setErrors((current) => ({ ...current, notes: '' }));
                        setNotice(null);
                    }}
                />
            </div>
        </Modal>
    );
}

export function CashierShiftPanel() {
    const [modal, setModal] = useState<'open' | 'close' | null>(null);
    const query = useQuery({
        queryKey: ['cashier-shifts', 'current'],
        queryFn: () => api.currentCashierShift(),
    });
    const shift = query.data?.shift ?? null;

    if (query.isLoading) {
        return (
            <Card>
                <CardBody>
                    <div role="status" className="flex justify-center py-4">
                        <Spinner className="text-brand-primary h-5 w-5" />
                    </div>
                </CardBody>
            </Card>
        );
    }

    if (query.isError) {
        return (
            <Card>
                <CardBody className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <p role="alert" className="text-sm text-red-600 dark:text-red-400">
                        {errorMessage(query.error)}
                    </p>
                    <Button variant="secondary" size="sm" onClick={() => void query.refetch()}>
                        Coba lagi
                    </Button>
                </CardBody>
            </Card>
        );
    }

    return (
        <>
            <Card>
                <CardBody className="flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
                    {shift ? (
                        <>
                            <div className="min-w-0 flex-1 space-y-3">
                                <div className="flex flex-wrap items-center gap-2">
                                    <Badge tone="success">Shift Aktif</Badge>
                                    <span className="text-light-muted text-xs dark:text-gray-400">
                                        Dibuka {formatDateTime(shift.opened_at)}
                                    </span>
                                </div>
                                <ShiftSummaryGrid shift={shift} />
                            </div>
                            <Button
                                className="w-full sm:w-auto"
                                onClick={() => setModal('close')}
                            >
                                Lihat / Tutup Kasir
                            </Button>
                        </>
                    ) : (
                        <>
                            <div className="flex min-w-0 flex-1 flex-wrap items-center gap-2">
                                <Badge tone="warning">Shift Belum Dibuka</Badge>
                                <p className="text-light-muted-strong text-sm dark:text-gray-400">
                                    Buka shift untuk mencatat saldo awal kasir.
                                </p>
                            </div>
                            <Button
                                className="w-full sm:w-auto"
                                onClick={() => setModal('open')}
                            >
                                Buka Kasir
                            </Button>
                        </>
                    )}
                </CardBody>
            </Card>

            {modal === 'open' ? <OpenShiftModal onClose={() => setModal(null)} /> : null}
            {modal === 'close' && shift ? (
                <CloseShiftModal shift={shift} onClose={() => setModal(null)} />
            ) : null}
        </>
    );
}
