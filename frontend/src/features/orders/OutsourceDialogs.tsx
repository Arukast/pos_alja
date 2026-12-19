import { useMutation, useQuery, useQueryClient, type QueryClient } from '@tanstack/react-query';
import { useState } from 'react';

import {
    api,
    type AssignOutsourcePayload,
    type ReceiveOutsourcePayload,
} from '../../api/queries';
import type { Order } from '../../api/types';
import { Button } from '../../components/ui/Button';
import { ConfirmDialog } from '../../components/ui/ConfirmDialog';
import { Input } from '../../components/ui/Input';
import { Modal } from '../../components/ui/Modal';
import { Select } from '../../components/ui/Select';
import { Textarea } from '../../components/ui/Textarea';
import { errorMessage, mapApiErrors } from '../../lib/errors';

export interface AssignOutsourceFormValues {
    supplierId: string;
    vendorName: string;
    outsourceCost: string;
    notes: string;
}

export function validateAssignOutsourceForm(
    values: AssignOutsourceFormValues
): Record<string, string> {
    const errors: Record<string, string> = {};

    if (values.supplierId.trim() === '' && values.vendorName.trim() === '') {
        errors.vendor_name = 'Pilih pemasok atau isi nama vendor.';
    }

    const trimmedCost = values.outsourceCost.trim();
    const cost = Number(trimmedCost);

    if (trimmedCost === '' || !Number.isFinite(cost) || cost < 0) {
        errors.outsource_cost = 'Biaya makloon wajib berupa angka 0 atau lebih.';
    }

    return errors;
}

export function buildAssignOutsourcePayload(
    values: AssignOutsourceFormValues
): AssignOutsourcePayload {
    const payload: AssignOutsourcePayload = {
        outsource_cost: Number(values.outsourceCost.trim()),
    };
    const supplierId = values.supplierId.trim();

    if (supplierId !== '') {
        payload.supplier_id = supplierId;
    } else {
        payload.vendor_name = values.vendorName.trim();
    }

    const notes = values.notes.trim();

    if (notes !== '') {
        payload.notes = notes;
    }

    return payload;
}

export function validateReceiveOutsourceForm(actualCost: string): Record<string, string> {
    const trimmed = actualCost.trim();

    if (trimmed === '') {
        return {};
    }

    const value = Number(trimmed);

    return Number.isFinite(value) && value >= 0
        ? {}
        : { actual_cost: 'Biaya aktual harus berupa angka 0 atau lebih.' };
}

export function buildReceiveOutsourcePayload(
    actualCost: string,
    notes: string
): ReceiveOutsourcePayload {
    const payload: ReceiveOutsourcePayload = {};
    const trimmedCost = actualCost.trim();

    if (trimmedCost !== '') {
        payload.actual_cost = Number(trimmedCost);
    }

    const trimmedNotes = notes.trim();

    if (trimmedNotes !== '') {
        payload.notes = trimmedNotes;
    }

    return payload;
}

function invalidateOrderQueries(queryClient: QueryClient): void {
    void queryClient.invalidateQueries({ queryKey: ['orders'] });
    void queryClient.invalidateQueries({ queryKey: ['invoice'] });
    void queryClient.invalidateQueries({ queryKey: ['invoices'] });
    void queryClient.invalidateQueries({ queryKey: ['outsource'] });
    void queryClient.invalidateQueries({ queryKey: ['dashboard'] });
    void queryClient.invalidateQueries({ queryKey: ['cashier', 'pickup'] });
}

export function OutsourceAssignDialog({
    order,
    onClose,
}: {
    order: Order;
    onClose: () => void;
}) {
    const queryClient = useQueryClient();
    const [supplierId, setSupplierId] = useState('');
    const [vendorName, setVendorName] = useState('');
    const [outsourceCost, setOutsourceCost] = useState('');
    const [notes, setNotes] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [notice, setNotice] = useState<string | null>(null);

    const suppliersQuery = useQuery({
        queryKey: ['suppliers', 'outsource-options'],
        queryFn: () => api.suppliers({ is_active: 1, per_page: 100 }),
    });
    const suppliers = (suppliersQuery.data?.data ?? []).filter(
        (supplier) => supplier.is_active !== false
    );

    const mutation = useMutation({
        mutationFn: (payload: AssignOutsourcePayload) => api.assignOutsource(order.id, payload),
        onSuccess: () => {
            invalidateOrderQueries(queryClient);
            onClose();
        },
        onError: (mutationError) => {
            setErrors(mapApiErrors(mutationError));
            setNotice(errorMessage(mutationError));
        },
    });

    const clearError = (field: string) => {
        setErrors((current) => ({ ...current, [field]: '' }));
        setNotice(null);
    };

    const submit = () => {
        const values: AssignOutsourceFormValues = {
            supplierId,
            vendorName,
            outsourceCost,
            notes,
        };
        const validationErrors = validateAssignOutsourceForm(values);

        if (Object.keys(validationErrors).length > 0) {
            setErrors(validationErrors);
            setNotice(null);

            return;
        }

        setErrors({});
        setNotice(null);
        mutation.mutate(buildAssignOutsourcePayload(values));
    };

    return (
        <Modal
            open
            onClose={onClose}
            title="Kirim ke Makloon"
            description={order.product ?? 'Item'}
            footer={
                <>
                    <Button variant="secondary" onClick={onClose}>
                        Batal
                    </Button>
                    <Button loading={mutation.isPending} onClick={submit}>
                        Kirim ke Makloon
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
                    Pesanan makloon dikelola pemilik atau manajer dan tidak masuk antrean produksi
                    internal.
                </p>

                <Select
                    label="Pemasok"
                    value={supplierId}
                    error={errors.supplier_id}
                    hint="Pilih pemasok terdaftar atau isi nama vendor manual."
                    onChange={(event) => {
                        setSupplierId(event.target.value);
                        clearError('vendor_name');
                    }}
                >
                    <option value="">Tanpa pemasok (vendor manual)</option>
                    {suppliers.map((supplier) => (
                        <option key={supplier.id} value={supplier.id}>
                            {supplier.name}
                        </option>
                    ))}
                </Select>

                <Input
                    label="Nama vendor"
                    type="text"
                    maxLength={255}
                    required={supplierId === ''}
                    disabled={supplierId !== ''}
                    value={vendorName}
                    error={errors.vendor_name}
                    hint={
                        supplierId === ''
                            ? 'Isi jika tidak memilih pemasok.'
                            : 'Nama diambil dari pemasok terpilih.'
                    }
                    onChange={(event) => {
                        setVendorName(event.target.value);
                        clearError('vendor_name');
                    }}
                />

                <Input
                    label="Biaya makloon"
                    type="number"
                    min="0"
                    step="0.01"
                    inputMode="decimal"
                    required
                    className="text-right tabular-nums"
                    value={outsourceCost}
                    error={errors.outsource_cost}
                    onChange={(event) => {
                        setOutsourceCost(event.target.value);
                        clearError('outsource_cost');
                    }}
                />

                <Textarea
                    label="Catatan"
                    maxLength={500}
                    hint="Opsional."
                    value={notes}
                    onChange={(event) => {
                        setNotes(event.target.value);
                        setNotice(null);
                    }}
                />
            </div>
        </Modal>
    );
}

export function OutsourceReceiveDialog({
    order,
    onClose,
}: {
    order: Order;
    onClose: () => void;
}) {
    const queryClient = useQueryClient();
    const [actualCost, setActualCost] = useState('');
    const [notes, setNotes] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [notice, setNotice] = useState<string | null>(null);

    const mutation = useMutation({
        mutationFn: (payload: ReceiveOutsourcePayload) => api.receiveOutsource(order.id, payload),
        onSuccess: () => {
            invalidateOrderQueries(queryClient);
            onClose();
        },
        onError: (mutationError) => {
            setErrors(mapApiErrors(mutationError));
            setNotice(errorMessage(mutationError));
        },
    });

    const submit = () => {
        const validationErrors = validateReceiveOutsourceForm(actualCost);

        if (Object.keys(validationErrors).length > 0) {
            setErrors(validationErrors);
            setNotice(null);

            return;
        }

        setErrors({});
        setNotice(null);
        mutation.mutate(buildReceiveOutsourcePayload(actualCost, notes));
    };

    const description = order.outsource_vendor_name
        ? `${order.product ?? 'Item'} — ${order.outsource_vendor_name}`
        : order.product ?? 'Item';

    return (
        <Modal
            open
            onClose={onClose}
            title="Terima dari Vendor"
            description={description}
            footer={
                <>
                    <Button variant="secondary" onClick={onClose}>
                        Batal
                    </Button>
                    <Button loading={mutation.isPending} onClick={submit}>
                        Terima dari Vendor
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
                    Tandai pesanan sudah diterima dari vendor dan selesai diproduksi.
                </p>

                <Input
                    label="Biaya aktual"
                    type="number"
                    min="0"
                    step="0.01"
                    inputMode="decimal"
                    className="text-right tabular-nums"
                    value={actualCost}
                    error={errors.actual_cost}
                    hint="Opsional. Kosongkan jika biaya makloon tidak berubah."
                    onChange={(event) => {
                        setActualCost(event.target.value);
                        setErrors((current) => ({ ...current, actual_cost: '' }));
                        setNotice(null);
                    }}
                />

                <Textarea
                    label="Catatan"
                    maxLength={500}
                    hint="Opsional."
                    value={notes}
                    onChange={(event) => {
                        setNotes(event.target.value);
                        setNotice(null);
                    }}
                />
            </div>
        </Modal>
    );
}

export function OutsourceCancelDialog({
    order,
    onClose,
}: {
    order: Order;
    onClose: () => void;
}) {
    const queryClient = useQueryClient();
    const [notice, setNotice] = useState<string | null>(null);

    const mutation = useMutation({
        mutationFn: () => api.cancelOutsource(order.id),
        onSuccess: () => {
            invalidateOrderQueries(queryClient);
            onClose();
        },
        onError: (mutationError) => setNotice(errorMessage(mutationError)),
    });

    return (
        <ConfirmDialog
            open
            onClose={onClose}
            onConfirm={() => mutation.mutate()}
            title="Batalkan Makloon"
            description={`Kembalikan ${order.product ?? 'Item'} ke antrean produksi internal?`}
            confirmLabel="Batalkan Makloon"
            loading={mutation.isPending}
        >
            {notice ? (
                <p
                    role="alert"
                    className="rounded-button border border-error/20 bg-error-container px-3 py-2 text-body-sm text-on-error-container"
                >
                    {notice}
                </p>
            ) : null}
        </ConfirmDialog>
    );
}
