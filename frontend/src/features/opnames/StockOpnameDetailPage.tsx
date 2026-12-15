import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { Link, useParams } from 'react-router';

import { api } from '../../api/queries';
import type { StockOpname, StockOpnameItem } from '../../api/types';
import { useAuth } from '../../auth/useAuth';
import { PageBanner } from '../../components/PageBanner';
import { Badge, type BadgeTone } from '../../components/ui/Badge';
import { Button } from '../../components/ui/Button';
import { Card, CardBody, CardHeader } from '../../components/ui/Card';
import { ConfirmDialog } from '../../components/ui/ConfirmDialog';
import { EmptyState } from '../../components/ui/EmptyState';
import { Input } from '../../components/ui/Input';
import { Spinner } from '../../components/ui/Spinner';
import {
    Table,
    TableBody,
    TableCell,
    TableEmpty,
    TableHead,
    TableHeaderCell,
    TableRow,
} from '../../components/ui/Table';
import { Textarea } from '../../components/ui/Textarea';
import { formatDate } from '../../lib/dates';
import { errorMessage, mapApiErrors } from '../../lib/errors';
import { opnameStatusLabel } from '../../lib/labels';
import { formatMoney } from '../../lib/money';
import { quantityWithUnit } from '../../lib/units';

interface DetailDraftState {
    physical: Record<string, string>;
    itemNotes: Record<string, string>;
    notes: string;
    finalizeOpen: boolean;
    cancelOpen: boolean;
    errors: Record<string, string>;
    notice: string | null;
    finalizeError: string | null;
    cancelError: string | null;
}

function initialDraft(opname: StockOpname): DetailDraftState {
    const items = opname.items ?? [];

    return {
        physical: Object.fromEntries(
            items.map((item) => [item.id, item.physical_quantity ?? ''])
        ),
        itemNotes: Object.fromEntries(items.map((item) => [item.id, item.notes ?? ''])),
        notes: opname.notes ?? '',
        finalizeOpen: false,
        cancelOpen: false,
        errors: {},
        notice: null,
        finalizeError: null,
        cancelError: null,
    };
}

function opnameStatusTone(status: StockOpname['status']): BadgeTone {
    if (status === 'finalized') {
        return 'success';
    }

    if (status === 'cancelled') {
        return 'danger';
    }

    return 'warning';
}

function previewVariance(
    item: StockOpnameItem,
    rawPhysical: string
): { quantity: number; value: number } | null {
    const raw = rawPhysical.trim();

    if (raw === '') {
        return null;
    }

    const physical = Number(raw);
    const system = Number(item.system_quantity);

    if (!Number.isFinite(physical) || !Number.isFinite(system)) {
        return null;
    }

    const quantity = Math.round((physical - system) * 100) / 100;
    const unitCost = Number(item.unit_cost);
    const value = Number.isFinite(unitCost)
        ? Math.round(quantity * unitCost * 100) / 100
        : 0;

    return { quantity, value };
}

function invalidateFinalizeQueries(
    queryClient: ReturnType<typeof useQueryClient>,
    opnameId: string
): void {
    void queryClient.invalidateQueries({ queryKey: ['stock-opnames'] });
    void queryClient.invalidateQueries({ queryKey: ['stock-opname', opnameId] });
    void queryClient.invalidateQueries({ queryKey: ['materials'] });
    void queryClient.invalidateQueries({ queryKey: ['owner', 'materials'] });
    void queryClient.invalidateQueries({ queryKey: ['manager', 'materials'] });
    void queryClient.invalidateQueries({ queryKey: ['owner', 'ledgers'] });
    void queryClient.invalidateQueries({ queryKey: ['manager', 'ledgers'] });
    void queryClient.invalidateQueries({ queryKey: ['dashboard'] });
    void queryClient.invalidateQueries({ queryKey: ['inventory-valuation'] });
}

export function StockOpnameDetailPage() {
    const { id = '' } = useParams();
    const { user } = useAuth();
    const rolePath = user?.role === 'owner' ? '/owner' : '/manager';
    const query = useQuery({
        queryKey: ['stock-opname', id],
        queryFn: () => api.stockOpname(id),
        enabled: id !== '',
    });
    const [updated, setUpdated] = useState<StockOpname | null>(null);

    if (query.isLoading) {
        return (
            <div role="status" className="flex min-h-48 items-center justify-center">
                <Spinner className="text-brand-primary h-6 w-6" />
            </div>
        );
    }

    const serverOpname = query.data?.opname;

    if (query.isError || !serverOpname) {
        return (
            <EmptyState
                title="Stok opname tidak dapat dimuat"
                description="Periksa koneksi dan hak akses, lalu coba lagi."
                action={
                    <div className="flex flex-wrap items-center justify-center gap-3">
                        <Button variant="secondary" onClick={() => query.refetch()}>
                            Coba lagi
                        </Button>
                        <Link
                            className="text-brand-fill-hover font-semibold hover:underline dark:text-brand-primary-light"
                            to={`${rolePath}/stock-opnames`}
                        >
                            Kembali
                        </Link>
                    </div>
                }
            />
        );
    }

    const opname =
        updated !== null && updated.id === serverOpname.id ? updated : serverOpname;

    return (
        <StockOpnameDetail
            key={`${opname.id}:${opname.status}`}
            opname={opname}
            onUpdated={setUpdated}
        />
    );
}

function StockOpnameDetail({
    opname,
    onUpdated,
}: {
    opname: StockOpname;
    onUpdated: (opname: StockOpname) => void;
}) {
    const { user } = useAuth();
    const rolePath = user?.role === 'owner' ? '/owner' : '/manager';
    const queryClient = useQueryClient();
    const [draft, setDraft] = useState<DetailDraftState>(() => initialDraft(opname));
    const isDraft = opname.status === 'draft';
    const items = opname.items ?? [];

    const save = useMutation({
        mutationFn: () =>
            api.updateStockOpname(opname.id, {
                notes: draft.notes.trim() || null,
                items: items.map((item) => {
                    const raw = (draft.physical[item.id] ?? '').trim();
                    const note = (draft.itemNotes[item.id] ?? '').trim();

                    return {
                        material_id: item.material?.id ?? '',
                        physical_quantity: raw === '' ? null : raw,
                        notes: note || null,
                    };
                }),
            }),
        onSuccess: (response) => {
            void queryClient.invalidateQueries({ queryKey: ['stock-opnames'] });
            void queryClient.invalidateQueries({ queryKey: ['stock-opname', opname.id] });
            onUpdated(response.opname);
            setDraft((current) => ({
                ...current,
                errors: {},
                notice: 'Hitungan berhasil disimpan.',
                finalizeError: null,
            }));
        },
        onError: (error) => {
            setDraft((current) => ({
                ...current,
                errors: mapApiErrors(error),
                notice: errorMessage(error),
            }));
        },
    });

    const finalize = useMutation({
        mutationFn: () => api.finalizeStockOpname(opname.id),
        onSuccess: (response) => {
            invalidateFinalizeQueries(queryClient, opname.id);
            onUpdated(response.opname);
        },
        onError: (error) => {
            setDraft((current) => ({
                ...current,
                finalizeError: errorMessage(error),
            }));
        },
    });

    const cancel = useMutation({
        mutationFn: () => api.cancelStockOpname(opname.id),
        onSuccess: (response) => {
            void queryClient.invalidateQueries({ queryKey: ['stock-opnames'] });
            void queryClient.invalidateQueries({ queryKey: ['stock-opname', opname.id] });
            onUpdated(response.opname);
        },
        onError: (error) => {
            setDraft((current) => ({
                ...current,
                cancelError: errorMessage(error),
            }));
        },
    });

    const submitSave = () => {
        const validationErrors: Record<string, string> = {};

        if (draft.notes.trim().length > 1000) {
            validationErrors.notes = 'Catatan maksimal 1000 karakter.';
        }

        items.forEach((item, index) => {
            const raw = (draft.physical[item.id] ?? '').trim();

            if (raw !== '') {
                const numeric = Number(raw);

                if (
                    !Number.isFinite(numeric) ||
                    numeric < 0 ||
                    numeric > 99999999.99
                ) {
                    validationErrors[`items.${index}.physical_quantity`] =
                        'Jumlah fisik harus antara 0 dan 99999999.99.';
                }
            }

            if ((draft.itemNotes[item.id] ?? '').trim().length > 255) {
                validationErrors[`items.${index}.notes`] =
                    'Catatan bahan maksimal 255 karakter.';
            }
        });

        if (Object.keys(validationErrors).length > 0) {
            setDraft((current) => ({
                ...current,
                errors: validationErrors,
                notice: null,
            }));

            return;
        }

        setDraft((current) => ({ ...current, errors: {}, notice: null }));
        save.mutate();
    };

    const updatePhysical = (itemId: string, value: string) => {
        setDraft((current) => ({
            ...current,
            physical: { ...current.physical, [itemId]: value },
        }));
    };

    const updateItemNote = (itemId: string, value: string) => {
        setDraft((current) => ({
            ...current,
            itemNotes: { ...current.itemNotes, [itemId]: value },
        }));
    };

    const openFinalize = () => {
        setDraft((current) => ({
            ...current,
            finalizeOpen: true,
            finalizeError: null,
        }));
    };

    const closeFinalize = () => {
        if (!finalize.isPending) {
            setDraft((current) => ({
                ...current,
                finalizeOpen: false,
                finalizeError: null,
            }));
        }
    };

    const openCancel = () => {
        setDraft((current) => ({
            ...current,
            cancelOpen: true,
            cancelError: null,
        }));
    };

    const closeCancel = () => {
        if (!cancel.isPending) {
            setDraft((current) => ({
                ...current,
                cancelOpen: false,
                cancelError: null,
            }));
        }
    };

    return (
        <div className="space-y-6">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <Link
                    className="text-brand-fill-hover focus-visible:ring-brand-fill rounded-sm text-sm font-semibold hover:underline focus-visible:ring-2 focus-visible:outline-none dark:text-brand-primary-light"
                    to={`${rolePath}/stock-opnames`}
                >
                    Kembali
                </Link>
            </div>

            <PageBanner
                eyebrow="Stok Opname"
                title={opname.opname_number}
                description={`${opname.branch?.name ?? '-'} · ${opnameStatusLabel(opname.status)}`}
            />

            <Card>
                <CardBody>
                    <dl className="grid gap-4 text-sm sm:grid-cols-2 lg:grid-cols-4">
                        <div>
                            <dt className="text-light-muted text-[10px] font-semibold uppercase tracking-wider dark:text-gray-400">
                                Cabang
                            </dt>
                            <dd className="mt-1 font-medium">
                                {opname.branch?.name ?? '-'}
                            </dd>
                        </div>
                        <div>
                            <dt className="text-light-muted text-[10px] font-semibold uppercase tracking-wider dark:text-gray-400">
                                Status
                            </dt>
                            <dd className="mt-1">
                                <Badge tone={opnameStatusTone(opname.status)}>
                                    {opnameStatusLabel(opname.status)}
                                </Badge>
                            </dd>
                        </div>
                        <div>
                            <dt className="text-light-muted text-[10px] font-semibold uppercase tracking-wider dark:text-gray-400">
                                Dibuat oleh
                            </dt>
                            <dd className="mt-1 font-medium">
                                {opname.created_by?.name ?? '-'}
                            </dd>
                        </div>
                        {opname.finalized_at ? (
                            <div>
                                <dt className="text-light-muted text-[10px] font-semibold uppercase tracking-wider dark:text-gray-400">
                                    Difinalisasi
                                </dt>
                                <dd className="mt-1 font-medium">
                                    {`${formatDate(opname.finalized_at)}${opname.finalized_by ? ` oleh ${opname.finalized_by.name}` : ''}`}
                                </dd>
                            </div>
                        ) : null}
                        <div className="sm:col-span-2">
                            <dt className="text-light-muted text-[10px] font-semibold uppercase tracking-wider dark:text-gray-400">
                                Catatan
                            </dt>
                            <dd className="mt-1 break-words">{opname.notes ?? '-'}</dd>
                        </div>
                        {!isDraft ? (
                            <div>
                                <dt className="text-light-muted text-[10px] font-semibold uppercase tracking-wider dark:text-gray-400">
                                    Total Selisih
                                </dt>
                                <dd className="mt-1 font-semibold tabular-nums">
                                    {formatMoney(opname.total_variance_value)}
                                </dd>
                            </div>
                        ) : null}
                    </dl>
                </CardBody>
            </Card>

            {isDraft ? (
                <>
                    {draft.notice ? (
                        <p
                            role={Object.keys(draft.errors).length > 0 ? 'alert' : 'status'}
                            className={
                                Object.keys(draft.errors).length > 0
                                    ? 'rounded-xl bg-red-50 px-3 py-2 text-sm text-red-700 dark:bg-red-500/10 dark:text-red-300'
                                    : 'rounded-xl bg-emerald-50 px-3 py-2 text-sm text-emerald-700 dark:bg-emerald-500/10 dark:text-emerald-300'
                            }
                        >
                            {draft.notice}
                        </p>
                    ) : null}

                    <Card>
                        <CardHeader>
                            <h2 className="font-semibold">Hitungan Fisik</h2>
                        </CardHeader>
                        <CardBody className="space-y-4">
                            <Table ariaLabel="Item stok opname" className="min-w-[820px]">
                                <TableHead>
                                    <TableRow>
                                        <TableHeaderCell>Bahan</TableHeaderCell>
                                        <TableHeaderCell>Stok Sistem</TableHeaderCell>
                                        <TableHeaderCell>Jumlah Fisik</TableHeaderCell>
                                        <TableHeaderCell>Selisih</TableHeaderCell>
                                        <TableHeaderCell>Nilai Selisih</TableHeaderCell>
                                        <TableHeaderCell>Catatan</TableHeaderCell>
                                    </TableRow>
                                </TableHead>
                                <TableBody>
                                    {items.length === 0 ? (
                                        <TableEmpty colSpan={6}>
                                            Tidak ada bahan pada sesi ini.
                                        </TableEmpty>
                                    ) : (
                                        items.map((item, index) => {
                                            const materialName = item.material?.name ?? '-';
                                            const unit = item.material?.unit;
                                            const rawPhysical = draft.physical[item.id] ?? '';
                                            const preview = previewVariance(
                                                item,
                                                rawPhysical
                                            );

                                            return (
                                                <TableRow key={item.id}>
                                                    <TableCell>
                                                        <span className="font-medium break-words">
                                                            {materialName}
                                                        </span>
                                                    </TableCell>
                                                    <TableCell className="whitespace-nowrap">
                                                        {quantityWithUnit(
                                                            item.system_quantity,
                                                            unit
                                                        )}
                                                    </TableCell>
                                                    <TableCell className="min-w-[10rem]">
                                                        <Input
                                                            type="number"
                                                            min="0"
                                                            max="99999999.99"
                                                            step="0.01"
                                                            aria-label={`Jumlah fisik ${materialName}`}
                                                            value={rawPhysical}
                                                            error={
                                                                draft.errors[
                                                                    `items.${index}.physical_quantity`
                                                                ]
                                                            }
                                                            onChange={(event) =>
                                                                updatePhysical(
                                                                    item.id,
                                                                    event.target.value
                                                                )
                                                            }
                                                        />
                                                    </TableCell>
                                                    <TableCell className="whitespace-nowrap tabular-nums">
                                                        {preview
                                                            ? quantityWithUnit(
                                                                  preview.quantity,
                                                                  unit
                                                              )
                                                            : '-'}
                                                    </TableCell>
                                                    <TableCell className="whitespace-nowrap tabular-nums">
                                                        {preview
                                                            ? formatMoney(preview.value)
                                                            : '-'}
                                                    </TableCell>
                                                    <TableCell className="min-w-[12rem]">
                                                        <Input
                                                            aria-label={`Catatan ${materialName}`}
                                                            maxLength={255}
                                                            value={
                                                                draft.itemNotes[item.id] ??
                                                                ''
                                                            }
                                                            error={
                                                                draft.errors[
                                                                    `items.${index}.notes`
                                                                ]
                                                            }
                                                            onChange={(event) =>
                                                                updateItemNote(
                                                                    item.id,
                                                                    event.target.value
                                                                )
                                                            }
                                                        />
                                                    </TableCell>
                                                </TableRow>
                                            );
                                        })
                                    )}
                                </TableBody>
                            </Table>

                            <Textarea
                                label="Catatan"
                                maxLength={1000}
                                value={draft.notes}
                                error={draft.errors.notes}
                                onChange={(event) =>
                                    setDraft((current) => ({
                                        ...current,
                                        notes: event.target.value,
                                    }))
                                }
                            />

                            <div className="flex flex-wrap items-center justify-end gap-2">
                                <Button
                                    variant="secondary"
                                    loading={save.isPending}
                                    onClick={submitSave}
                                >
                                    Simpan Hitungan
                                </Button>
                                <Button
                                    variant="danger-outline"
                                    onClick={openCancel}
                                >
                                    Batalkan
                                </Button>
                                <Button onClick={openFinalize}>Finalisasi</Button>
                            </div>
                        </CardBody>
                    </Card>

                    {draft.finalizeOpen ? (
                        <ConfirmDialog
                            open
                            onClose={closeFinalize}
                            onConfirm={() => finalize.mutate()}
                            title="Finalisasi Stok Opname"
                            description={opname.opname_number}
                            confirmLabel="Ya, Finalisasi"
                            confirmVariant="primary"
                            loading={finalize.isPending}
                        >
                            <div className="space-y-3">
                                <p className="text-light-muted-strong text-sm break-words dark:text-gray-400">
                                    Stok akan disesuaikan dengan jumlah fisik dan ledger
                                    stok akan diposting. Tindakan ini tidak dapat
                                    dibatalkan.
                                </p>
                                {draft.finalizeError ? (
                                    <p
                                        role="alert"
                                        className="rounded-xl bg-red-50 px-3 py-2 text-sm text-red-700 dark:bg-red-500/10 dark:text-red-300"
                                    >
                                        {draft.finalizeError}
                                    </p>
                                ) : null}
                            </div>
                        </ConfirmDialog>
                    ) : null}

                    {draft.cancelOpen ? (
                        <ConfirmDialog
                            open
                            onClose={closeCancel}
                            onConfirm={() => cancel.mutate()}
                            title="Batalkan Stok Opname"
                            description={opname.opname_number}
                            confirmLabel="Batalkan Opname"
                            confirmVariant="danger"
                            loading={cancel.isPending}
                        >
                            <div className="space-y-3">
                                <p className="text-light-muted-strong text-sm break-words dark:text-gray-400">
                                    Data hitungan draf akan diabaikan dan sesi tidak
                                    dapat dilanjutkan.
                                </p>
                                {draft.cancelError ? (
                                    <p
                                        role="alert"
                                        className="rounded-xl bg-red-50 px-3 py-2 text-sm text-red-700 dark:bg-red-500/10 dark:text-red-300"
                                    >
                                        {draft.cancelError}
                                    </p>
                                ) : null}
                            </div>
                        </ConfirmDialog>
                    ) : null}
                </>
            ) : (
                <Card>
                    <CardHeader>
                        <h2 className="font-semibold">Ringkasan Selisih</h2>
                        <span className="text-sm font-semibold tabular-nums">
                            {formatMoney(opname.total_variance_value)}
                        </span>
                    </CardHeader>
                    <CardBody>
                        <Table ariaLabel="Ringkasan stok opname" className="min-w-[820px]">
                            <TableHead>
                                <TableRow>
                                    <TableHeaderCell>Bahan</TableHeaderCell>
                                    <TableHeaderCell>Stok Sistem</TableHeaderCell>
                                    <TableHeaderCell>Jumlah Fisik</TableHeaderCell>
                                    <TableHeaderCell>Selisih</TableHeaderCell>
                                    <TableHeaderCell>Harga Satuan</TableHeaderCell>
                                    <TableHeaderCell>Nilai Selisih</TableHeaderCell>
                                    <TableHeaderCell>Catatan</TableHeaderCell>
                                </TableRow>
                            </TableHead>
                            <TableBody>
                                {items.length === 0 ? (
                                    <TableEmpty colSpan={7}>
                                        Tidak ada bahan pada sesi ini.
                                    </TableEmpty>
                                ) : (
                                    items.map((item) => {
                                        const unit = item.material?.unit;

                                        return (
                                            <TableRow key={item.id}>
                                                <TableCell>
                                                    <span className="font-medium break-words">
                                                        {item.material?.name ?? '-'}
                                                    </span>
                                                </TableCell>
                                                <TableCell className="whitespace-nowrap">
                                                    {quantityWithUnit(
                                                        item.system_quantity,
                                                        unit
                                                    )}
                                                </TableCell>
                                                <TableCell className="whitespace-nowrap">
                                                    {quantityWithUnit(
                                                        item.physical_quantity,
                                                        unit
                                                    )}
                                                </TableCell>
                                                <TableCell className="whitespace-nowrap tabular-nums">
                                                    {quantityWithUnit(
                                                        item.variance_quantity,
                                                        unit
                                                    )}
                                                </TableCell>
                                                <TableCell className="whitespace-nowrap tabular-nums">
                                                    {formatMoney(item.unit_cost)}
                                                </TableCell>
                                                <TableCell className="whitespace-nowrap tabular-nums">
                                                    {formatMoney(item.variance_value)}
                                                </TableCell>
                                                <TableCell className="min-w-[10rem] break-words">
                                                    {item.notes ?? '-'}
                                                </TableCell>
                                            </TableRow>
                                        );
                                    })
                                )}
                            </TableBody>
                        </Table>
                    </CardBody>
                </Card>
            )}
        </div>
    );
}
