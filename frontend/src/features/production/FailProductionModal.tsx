import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';

import { api } from '../../api/queries';
import type { ProductionQueueItem } from '../../api/types';
import { Button } from '../../components/ui/Button';
import { Input } from '../../components/ui/Input';
import { Modal } from '../../components/ui/Modal';
import { Select } from '../../components/ui/Select';
import { Textarea } from '../../components/ui/Textarea';
import { errorMessage, mapApiErrors } from '../../lib/errors';

export type WasteMode = 'none' | 'full' | 'partial';

export interface WasteRow {
    material_id: string;
    quantity: string;
}

type WasteMaterial = Awaited<ReturnType<typeof api.wasteOptions>>['materials'][number];

const wasteModes: Array<{ value: WasteMode; label: string }> = [
    { value: 'none', label: 'Bahan masih bisa dipakai (kembalikan stok)' },
    { value: 'full', label: 'Semua bahan rusak (catat sebagai waste)' },
    { value: 'partial', label: 'Sebagian bahan rusak' },
];

export function wasteItemsPayload(rows: WasteRow[]): Array<{ material_id: string; quantity: number }> {
    return rows
        .filter((row) => row.material_id !== '' && Number(row.quantity) > 0)
        .map((row) => ({ material_id: row.material_id, quantity: Number(row.quantity) }));
}

export function canSubmitFail(note: string, mode: WasteMode | null, rows: WasteRow[]): boolean {
    if (note.trim().length < 3 || mode === null) {
        return false;
    }

    // Every visible row must be complete so its index matches the submitted waste_items index.
    return (
        mode !== 'partial' ||
        (rows.length > 0 &&
            rows.every((row) => row.material_id !== '' && Number(row.quantity) > 0))
    );
}

export function failPayload(note: string, mode: WasteMode, rows: WasteRow[]) {
    const data: {
        note: string;
        waste_mode: WasteMode;
        waste_items?: Array<{ material_id: string; quantity: number }>;
    } = {
        note: note.trim(),
        waste_mode: mode,
    };

    if (mode === 'partial') {
        data.waste_items = wasteItemsPayload(rows);
    }

    return data;
}

export function PartialWasteFields({
    materials,
    rows,
    errors = {},
    onChange,
}: {
    materials: WasteMaterial[];
    rows: WasteRow[];
    errors?: Record<string, string>;
    onChange: (rows: WasteRow[]) => void;
}) {
    const replace = (index: number, patch: Partial<WasteRow>) => {
        onChange(rows.map((row, position) => (position === index ? { ...row, ...patch } : row)));
    };

    return (
        <div className="space-y-3">
            {rows.map((row, index) => (
                <div key={index} className="grid gap-3 sm:grid-cols-[1fr_7rem_auto] sm:items-end">
                    <Select
                        label={`Bahan ${index + 1}`}
                        value={row.material_id}
                        error={errors[`waste_items.${index}.material_id`]}
                        onChange={(event) => replace(index, { material_id: event.target.value })}
                    >
                        <option value="">Pilih bahan</option>
                        {materials.map((material) => (
                            <option key={material.id} value={material.id}>
                                {material.name}
                            </option>
                        ))}
                    </Select>
                    <Input
                        label="Jumlah"
                        type="number"
                        min="0.01"
                        step="any"
                        value={row.quantity}
                        error={errors[`waste_items.${index}.quantity`]}
                        onChange={(event) => replace(index, { quantity: event.target.value })}
                    />
                    <Button
                        variant="secondary"
                        size="sm"
                        disabled={rows.length === 1}
                        onClick={() => onChange(rows.filter((_, position) => position !== index))}
                    >
                        Hapus
                    </Button>
                </div>
            ))}
            <Button
                variant="secondary"
                size="sm"
                onClick={() => onChange([...rows, { material_id: '', quantity: '' }])}
            >
                Tambah bahan
            </Button>
        </div>
    );
}

export function FailProductionModal({
    order,
    onClose,
    onFailed,
}: {
    order: ProductionQueueItem | null;
    onClose: () => void;
    onFailed: (order: ProductionQueueItem) => void;
}) {
    const queryClient = useQueryClient();
    const [note, setNote] = useState('');
    const [wasteMode, setWasteMode] = useState<WasteMode | null>(null);
    const [wasteItems, setWasteItems] = useState<WasteRow[]>([]);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [notice, setNotice] = useState<string | null>(null);

    const orderId = order?.id ?? null;

    const optionsQuery = useQuery({
        queryKey: ['waste', 'options'],
        queryFn: api.wasteOptions,
        enabled: orderId !== null && wasteMode === 'partial',
    });

    const fail = useMutation({
        mutationFn: () => {
            if (!orderId) {
                throw new Error('Tidak ada pesanan dipilih.');
            }

            if (!wasteMode) {
                throw new Error('Pilih kondisi bahan.');
            }

            return api.failOrder(orderId, failPayload(note, wasteMode, wasteItems));
        },
        onSuccess: (data) => {
            void queryClient.invalidateQueries({ queryKey: ['production'] });
            void queryClient.invalidateQueries({ queryKey: ['waste'] });
            void queryClient.invalidateQueries({ queryKey: ['dashboard'] });
            void queryClient.invalidateQueries({ queryKey: ['materials'] });
            void queryClient.invalidateQueries({ queryKey: ['manager', 'materials', 'ledgers'] });
            void queryClient.invalidateQueries({ queryKey: ['manager', 'ledgers'] });
            onFailed(data.order);
        },
        onError: (error) => {
            setErrors(mapApiErrors(error));
            setNotice(errorMessage(error));
        },
    });

    const canSubmit = canSubmitFail(note, wasteMode, wasteItems);

    const selectMode = (mode: WasteMode) => {
        setWasteMode(mode);

        if (mode === 'partial' && wasteItems.length === 0) {
            setWasteItems([{ material_id: order?.material_id ?? '', quantity: '' }]);
        }
    };

    const close = () => {
        if (!fail.isPending) {
            onClose();
        }
    };

    return (
        <Modal
            open={order !== null}
            onClose={close}
            title="Tandai Pesanan Gagal"
            description={
                order?.invoice
                    ? `Invoice ${order.invoice.invoice_number}${
                          order.file_name ? ` · ${order.file_name}` : ''
                      }`
                    : undefined
            }
            initialFocusSelector="textarea"
            footer={
                <>
                    <Button variant="secondary" disabled={fail.isPending} onClick={close}>
                        Batal
                    </Button>
                    <Button
                        variant="danger"
                        disabled={!canSubmit}
                        loading={fail.isPending}
                        onClick={() => fail.mutate()}
                    >
                        Tandai Gagal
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
                <Textarea
                    label="Catatan"
                    hint="Minimal 3 karakter."
                    maxLength={255}
                    value={note}
                    error={errors.note}
                    onChange={(event) => setNote(event.target.value)}
                />
                <fieldset className="space-y-1">
                    <legend className="text-light-muted block text-[10px] font-semibold tracking-wider uppercase dark:text-gray-400">
                        Kondisi bahan
                    </legend>
                    {wasteModes.map((mode) => (
                        <label key={mode.value} className="flex min-h-10 items-center gap-3 text-sm">
                            <input
                                type="radio"
                                name="waste_mode"
                                value={mode.value}
                                checked={wasteMode === mode.value}
                                onChange={() => selectMode(mode.value)}
                                className="text-brand-fill focus:ring-brand-fill/40 border-light-muted h-4 w-4 focus:border-brand-fill focus:ring-2 dark:bg-surface-700"
                            />
                            <span className="text-light-text dark:text-gray-200">{mode.label}</span>
                        </label>
                    ))}
                    {errors.waste_items ? (
                        <p className="text-xs text-red-600 dark:text-red-400">{errors.waste_items}</p>
                    ) : null}
                </fieldset>
                {wasteMode === 'partial' ? (
                    <PartialWasteFields
                        materials={optionsQuery.data?.materials ?? []}
                        rows={wasteItems}
                        errors={errors}
                        onChange={setWasteItems}
                    />
                ) : null}
            </div>
        </Modal>
    );
}
