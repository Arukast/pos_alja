import { useMutation } from '@tanstack/react-query';
import { useState } from 'react';

import { api } from '../../api/queries';
import type {
    BulkPriceField,
    BulkPriceMode,
    BulkPriceRounding,
    BulkPriceTargetType,
    BulkPriceUpdatePayload,
    BulkPriceUpdateResponse,
} from '../../api/types';
import { Badge } from '../../components/ui/Badge';
import { Button } from '../../components/ui/Button';
import { Input } from '../../components/ui/Input';
import { Modal } from '../../components/ui/Modal';
import { Select } from '../../components/ui/Select';
import {
    Table,
    TableBody,
    TableCell,
    TableEmpty,
    TableHead,
    TableHeaderCell,
    TableRow,
} from '../../components/ui/Table';
import { useBranches } from '../../hooks/useBranches';
import { errorMessage } from '../../lib/errors';
import { formatMoney } from '../../lib/money';

const GLOBAL_BRANCH = 'global';

const FIELD_OPTIONS: Array<{ value: BulkPriceField; label: string }> = [
    { value: 'price', label: 'Harga' },
    { value: 'cost', label: 'Biaya' },
    { value: 'both', label: 'Harga & Biaya' },
];

const MODE_OPTIONS: Array<{ value: BulkPriceMode; label: string }> = [
    { value: 'percent', label: 'Persen (%)' },
    { value: 'flat', label: 'Nominal (Rp)' },
];

const ROUNDING_OPTIONS = [
    { value: '', label: 'Tanpa pembulatan' },
    { value: '1', label: 'Pembulatan Rp 1' },
    { value: '100', label: 'Pembulatan Rp 100' },
    { value: '500', label: 'Pembulatan Rp 500' },
    { value: '1000', label: 'Pembulatan Rp 1.000' },
];

export interface BulkPriceUpdateModalProps {
    targetType: BulkPriceTargetType;
    ids: string[];
    isOwner: boolean;
    defaultBranchId?: string;
    onClose: () => void;
    onDone: () => void;
}

function validateBulkPriceValue(mode: BulkPriceMode, value: string): string | null {
    const trimmed = value.trim();

    if (trimmed === '') {
        return 'Nilai perubahan wajib diisi.';
    }

    const numeric = Number(trimmed);

    if (!Number.isFinite(numeric)) {
        return 'Nilai perubahan harus berupa angka.';
    }

    if (mode === 'percent' && (numeric < -100 || numeric > 1000)) {
        return 'Persentase harus di antara -100 dan 1000.';
    }

    if (mode === 'flat' && (numeric < -999999999 || numeric > 999999999)) {
        return 'Nominal harus di antara -999999999 dan 999999999.';
    }

    return null;
}

function bulkPriceInvalidationKeys(
    targetType: BulkPriceTargetType,
    queryKeyPrefix: 'owner' | 'manager'
): Array<readonly unknown[]> {
    if (targetType === 'products') {
        return [
            ['products'],
            ['owner', 'products'],
            ['manager', 'products'],
            [queryKeyPrefix, 'products'],
            ['categories'],
            ['owner', 'categories'],
            ['manager', 'categories'],
            ['quote-options'],
        ];
    }

    if (targetType === 'attributes') {
        return [
            ['attributes'],
            ['owner', 'attributes'],
            ['manager', 'attributes'],
            [queryKeyPrefix, 'attributes'],
            ['attribute-types'],
            ['attribute-types', 'product-options'],
            ['quote-options'],
        ];
    }

    return [
        ['materials'],
        ['materials', 'all-options'],
        ['owner', 'materials'],
        ['manager', 'materials'],
        [queryKeyPrefix, 'materials'],
        ['products'],
        ['owner', 'products'],
        ['manager', 'products'],
        ['quote-options'],
    ];
}

export function invalidateBulkPriceQueries(
    queryClient: {
        invalidateQueries: (filters: { queryKey: readonly unknown[] }) => Promise<unknown> | void;
    },
    targetType: BulkPriceTargetType,
    queryKeyPrefix: 'owner' | 'manager'
): Promise<unknown> {
    return Promise.all(
        bulkPriceInvalidationKeys(targetType, queryKeyPrefix).map((queryKey) =>
            queryClient.invalidateQueries({ queryKey })
        )
    );
}

export function BulkPriceUpdateModal({
    targetType,
    ids,
    isOwner,
    defaultBranchId,
    onClose,
    onDone,
}: BulkPriceUpdateModalProps) {
    const branches = useBranches(isOwner);
    const [branchId, setBranchId] = useState(() => {
        if (defaultBranchId) {
            return defaultBranchId;
        }

        return targetType === 'materials' && isOwner ? GLOBAL_BRANCH : '';
    });
    const [field, setField] = useState<BulkPriceField>('price');
    const [mode, setMode] = useState<BulkPriceMode>('percent');
    const [value, setValue] = useState('');
    const [roundTo, setRoundTo] = useState('');
    const [preview, setPreview] = useState<BulkPriceUpdateResponse | null>(null);
    const [error, setError] = useState<string | null>(null);

    const branchOptions = (branches.data?.data ?? [])
        .filter((branch) => branch.is_active)
        .map((branch) => ({
            value: branch.id,
            label: branch.name,
        }));

    const valueError = validateBulkPriceValue(mode, value);
    const branchRequired = isOwner && targetType !== 'materials';
    const branchIsGlobal = targetType === 'materials' && branchId === GLOBAL_BRANCH;
    const branchIsAvailable =
        branchIsGlobal || branchOptions.some((option) => option.value === branchId);
    const branchValid = isOwner ? branchId !== '' && branchIsAvailable : true;
    const canSubmit = ids.length > 0 && branchValid && valueError === null;

    const buildPayload = (dryRun: boolean): BulkPriceUpdatePayload => ({
        target_type: targetType,
        branch_id: isOwner
            ? targetType === 'materials' && branchId === GLOBAL_BRANCH
                ? null
                : branchId
            : defaultBranchId ?? null,
        ids: [...ids],
        field,
        mode,
        value: Number(value),
        round_to: roundTo === '' ? null : (Number(roundTo) as BulkPriceRounding),
        dry_run: dryRun,
    });

    const save = useMutation({
        mutationFn: (dryRun: boolean) => api.bulkUpdatePrice(buildPayload(dryRun)),
        onSuccess: (response, dryRun) => {
            if (dryRun) {
                setPreview(response);
                setError(null);

                return;
            }

            setError(null);
            onDone();
        },
        onError: (mutationError) => {
            setError(errorMessage(mutationError));
        },
    });

    const resetPreview = () => {
        setPreview(null);
        setError(null);
    };

    const changeField = (next: BulkPriceField) => {
        setField(next);
        resetPreview();
    };
    const changeMode = (next: BulkPriceMode) => {
        setMode(next);
        resetPreview();
    };
    const changeValue = (next: string) => {
        setValue(next);
        resetPreview();
    };
    const changeRoundTo = (next: string) => {
        setRoundTo(next);
        resetPreview();
    };
    const changeBranch = (next: string) => {
        setBranchId(next);
        resetPreview();
    };

    const hasCostWarning = preview?.items.some((item) => item.cost_exceeds_price) ?? false;
    const showValidationError = value !== '' && valueError !== null;

    const footer = preview ? (
        <>
            <Button
                variant="secondary"
                disabled={save.isPending}
                onClick={() => {
                    resetPreview();
                }}
            >
                Kembali
            </Button>
            <Button
                loading={save.isPending}
                disabled={!canSubmit}
                onClick={() => save.mutate(false)}
            >
                Konfirmasi Perubahan
            </Button>
        </>
    ) : (
        <>
            <Button
                variant="secondary"
                disabled={save.isPending}
                onClick={() => {
                    if (!save.isPending) {
                        onClose();
                    }
                }}
            >
                Batal
            </Button>
            <Button
                loading={save.isPending}
                disabled={!canSubmit}
                onClick={() => save.mutate(true)}
            >
                Pratinjau
            </Button>
        </>
    );

    return (
        <Modal
            open
            onClose={() => {
                if (!save.isPending) {
                    onClose();
                }
            }}
            size="xl"
            title="Ubah Harga Massal"
            description={`${ids.length} item dipilih.`}
            footer={footer}
        >
            <div className="space-y-4">
                {error ? (
                    <div
                        role="alert"
                        className="rounded-xl border border-red-300 bg-red-50 px-3 py-2 text-sm text-red-700 dark:border-red-500/50 dark:bg-red-500/10 dark:text-red-300"
                    >
                        {error}
                    </div>
                ) : null}

                {preview ? (
                    <div className="space-y-3">
                        <p className="text-sm">
                            Pratinjau {preview.affected_count} item. Periksa kembali sebelum
                            menyimpan.
                        </p>
                        {hasCostWarning ? (
                            <div
                                role="alert"
                                className="rounded-xl border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-800 dark:border-amber-500/50 dark:bg-amber-500/10 dark:text-amber-200"
                            >
                                Terdapat biaya yang melebihi harga setelah perubahan. Periksa
                                kembali sebelum menyimpan.
                            </div>
                        ) : null}
                        <Table ariaLabel="Pratinjau perubahan harga">
                            <TableHead>
                                <TableRow>
                                    <TableHeaderCell>Nama</TableHeaderCell>
                                    <TableHeaderCell className="text-right whitespace-nowrap">
                                        Harga Sebelum
                                    </TableHeaderCell>
                                    <TableHeaderCell className="text-right whitespace-nowrap">
                                        Harga Sesudah
                                    </TableHeaderCell>
                                    <TableHeaderCell className="text-right whitespace-nowrap">
                                        Biaya Sebelum
                                    </TableHeaderCell>
                                    <TableHeaderCell className="text-right whitespace-nowrap">
                                        Biaya Sesudah
                                    </TableHeaderCell>
                                    <TableHeaderCell>Peringatan</TableHeaderCell>
                                </TableRow>
                            </TableHead>
                            <TableBody>
                                {preview.items.length === 0 ? (
                                    <TableEmpty colSpan={6}>Tidak ada item untuk ditampilkan.</TableEmpty>
                                ) : (
                                    preview.items.map((item) => (
                                        <TableRow
                                            key={item.id}
                                            className={
                                                item.cost_exceeds_price
                                                    ? 'bg-amber-50/60 dark:bg-amber-500/10'
                                                    : undefined
                                            }
                                        >
                                            <TableCell className="font-medium">
                                                {item.name}
                                            </TableCell>
                                            <TableCell className="text-right whitespace-nowrap tabular-nums">
                                                {formatMoney(item.price_before)}
                                            </TableCell>
                                            <TableCell className="text-right whitespace-nowrap tabular-nums">
                                                {formatMoney(item.price_after)}
                                            </TableCell>
                                            <TableCell className="text-right whitespace-nowrap tabular-nums">
                                                {formatMoney(item.cost_before)}
                                            </TableCell>
                                            <TableCell className="text-right whitespace-nowrap tabular-nums">
                                                {formatMoney(item.cost_after)}
                                            </TableCell>
                                            <TableCell>
                                                {item.cost_exceeds_price ? (
                                                    <Badge tone="warning">
                                                        Biaya melebihi harga
                                                    </Badge>
                                                ) : (
                                                    '-'
                                                )}
                                            </TableCell>
                                        </TableRow>
                                    ))
                                )}
                            </TableBody>
                        </Table>
                    </div>
                ) : (
                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        {isOwner ? (
                            <div className="sm:col-span-2">
                                <Select
                                    label="Cabang"
                                    value={branchIsAvailable ? branchId : ''}
                                    required={branchRequired}
                                    onChange={(event) => changeBranch(event.target.value)}
                                >
                                    {targetType === 'materials' ? (
                                        <option value={GLOBAL_BRANCH}>
                                            Semua cabang (master)
                                        </option>
                                    ) : (
                                        <option value="">Pilih cabang</option>
                                    )}
                                    {branchOptions.map((option) => (
                                        <option key={option.value} value={option.value}>
                                            {option.label}
                                        </option>
                                    ))}
                                </Select>
                            </div>
                        ) : (
                            <div className="space-y-2 sm:col-span-2">
                                <Select
                                    label="Cabang"
                                    value={branchId}
                                    disabled
                                    onChange={() => undefined}
                                >
                                    <option value={branchId}>
                                        {branchId ? 'Cabang Anda' : 'Cabang tidak tersedia'}
                                    </option>
                                </Select>
                                <p className="text-light-muted text-xs dark:text-gray-400">
                                    Perubahan hanya berlaku untuk cabang Anda.
                                </p>
                            </div>
                        )}
                        <Select
                            label="Kolom"
                            value={field}
                            required
                            onChange={(event) => changeField(event.target.value as BulkPriceField)}
                        >
                            {FIELD_OPTIONS.map((option) => (
                                <option key={option.value} value={option.value}>
                                    {option.label}
                                </option>
                            ))}
                        </Select>
                        <Select
                            label="Mode"
                            value={mode}
                            required
                            onChange={(event) => changeMode(event.target.value as BulkPriceMode)}
                        >
                            {MODE_OPTIONS.map((option) => (
                                <option key={option.value} value={option.value}>
                                    {option.label}
                                </option>
                            ))}
                        </Select>
                        <Input
                            label={mode === 'percent' ? 'Perubahan (%)' : 'Perubahan (Rp)'}
                            type="number"
                            step="0.01"
                            min={mode === 'percent' ? -100 : -999999999}
                            max={mode === 'percent' ? 1000 : 999999999}
                            value={value}
                            error={showValidationError ? valueError ?? undefined : undefined}
                            onChange={(event) => changeValue(event.target.value)}
                        />
                        <Select
                            label="Pembulatan"
                            value={roundTo}
                            onChange={(event) => changeRoundTo(event.target.value)}
                        >
                            {ROUNDING_OPTIONS.map((option) => (
                                <option key={option.value} value={option.value}>
                                    {option.label}
                                </option>
                            ))}
                        </Select>
                    </div>
                )}
            </div>
        </Modal>
    );
}
