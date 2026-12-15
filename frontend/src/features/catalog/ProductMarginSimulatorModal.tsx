import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';

import { api } from '../../api/queries';
import type { ProductSimulationCell, ProductSimulationRow } from '../../api/types';
import type { FormValues } from '../../components/admin/CrudPage';
import { Button } from '../../components/ui/Button';
import { EmptyState } from '../../components/ui/EmptyState';
import { Input } from '../../components/ui/Input';
import { Modal } from '../../components/ui/Modal';
import { Spinner } from '../../components/ui/Spinner';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeaderCell,
    TableRow,
} from '../../components/ui/Table';
import { cn } from '../../lib/cn';
import { errorMessage } from '../../lib/errors';
import { formatMoney, formatQuantity } from '../../lib/money';

const SIMULATOR_FIELDS = [
    'price',
    'cost',
    'setup_fee',
    'setup_cost',
    'min_charge_amount',
    'min_charge_unit',
    'min_charge_mode',
    'double_sided_price_multiplier',
    'pages_per_sheet',
] as const;

const TIER_FIELDS = [
    'min_qty',
    'tier_basis',
    'pricing_mode',
    'discount_percent',
    'unit_price',
] as const;

export function simulatorDraftFromValues(values: FormValues): Record<string, unknown> {
    const draft: Record<string, unknown> = {};

    for (const key of SIMULATOR_FIELDS) {
        if (Object.prototype.hasOwnProperty.call(values, key) && values[key] !== undefined) {
            draft[key] = values[key];
        }
    }

    if (Object.prototype.hasOwnProperty.call(values, 'tiers') && Array.isArray(values.tiers)) {
        const tiers = values.tiers as Array<Record<string, unknown>>;
        draft.tiers = tiers.map((row) => {
            const tier: Record<string, unknown> = {};

            for (const key of TIER_FIELDS) {
                if (Object.prototype.hasOwnProperty.call(row, key) && row[key] !== undefined) {
                    tier[key] = row[key];
                }
            }

            return tier;
        });
    }

    return draft;
}

function simulationCell(
    customerType: 'Reguler' | 'Reseller',
    quantity: number,
    cell: ProductSimulationCell
) {
    const negative = cell.negative_margin;

    return (
        <div
            role={negative ? 'status' : undefined}
            aria-label={
                negative
                    ? `Margin negatif ${customerType} untuk jumlah ${quantity}`
                    : undefined
            }
            className={cn(
                'min-w-[180px] space-y-1 rounded-xl border p-2 text-xs sm:p-3',
                negative
                    ? 'border-red-300 bg-red-50 text-red-700 dark:border-red-500/50 dark:bg-red-500/10 dark:text-red-300'
                    : 'border-light-border bg-light-surface-2/40 dark:border-surface-300 dark:bg-surface-600/40'
            )}
        >
            <dl className="space-y-0.5">
                <div className="flex items-baseline justify-between gap-2">
                    <dt className="text-light-muted dark:text-gray-400">Subtotal</dt>
                    <dd className="font-semibold">{formatMoney(cell.subtotal)}</dd>
                </div>
                <div className="flex items-baseline justify-between gap-2">
                    <dt className="text-light-muted dark:text-gray-400">Biaya</dt>
                    <dd>{formatMoney(cell.cost)}</dd>
                </div>
                <div className="flex items-baseline justify-between gap-2">
                    <dt className="text-light-muted dark:text-gray-400">Laba</dt>
                    <dd>{formatMoney(cell.profit)}</dd>
                </div>
                <div className="flex items-baseline justify-between gap-2">
                    <dt className="text-light-muted dark:text-gray-400">Margin</dt>
                    <dd>{formatQuantity(cell.margin_percent)}%</dd>
                </div>
                <div className="flex items-baseline justify-between gap-2">
                    <dt className="text-light-muted dark:text-gray-400">Harga satuan</dt>
                    <dd>{formatMoney(cell.unit_price)}</dd>
                </div>
            </dl>
            {negative ? <p className="font-semibold">Margin negatif</p> : null}
        </div>
    );
}

function SimulationMatrix({
    productName,
    rows,
}: {
    productName: string;
    rows: ProductSimulationRow[];
}) {
    return (
        <Table ariaLabel={`Simulasi margin ${productName}`}>
            <TableHead>
                <TableRow>
                    <TableHeaderCell>Jumlah</TableHeaderCell>
                    <TableHeaderCell>Reguler</TableHeaderCell>
                    <TableHeaderCell>Reseller</TableHeaderCell>
                </TableRow>
            </TableHead>
            <TableBody>
                {rows.map((row) => (
                    <TableRow key={row.quantity}>
                        <TableCell className="align-top font-medium whitespace-nowrap">
                            {formatQuantity(row.quantity)}
                        </TableCell>
                        <TableCell className="align-top">
                            {simulationCell('Reguler', row.quantity, row.reguler)}
                        </TableCell>
                        <TableCell className="align-top">
                            {simulationCell('Reseller', row.quantity, row.reseller)}
                        </TableCell>
                    </TableRow>
                ))}
            </TableBody>
        </Table>
    );
}

function dimensionNumber(value: string): number {
    const numeric = Number(value);

    return Number.isFinite(numeric) ? numeric : 0;
}

function formatRollWidth(value: string | number): string {
    const numeric = typeof value === 'number' ? value : Number(value);

    return Number.isFinite(numeric) ? String(numeric) : String(value);
}

export function ProductMarginSimulatorModal({
    productId,
    productName,
    draft = null,
    sellingUnit = 'pcs',
    fixedRollWidth = null,
    onClose,
}: {
    productId: string;
    productName: string;
    draft?: Record<string, unknown> | null;
    sellingUnit?: string;
    fixedRollWidth?: string | number | null;
    onClose: () => void;
}) {
    const [widthInput, setWidthInput] = useState('1');
    const [lengthInput, setLengthInput] = useState('1');
    const isM2 = sellingUnit === 'm2';
    const isMeterLari = sellingUnit === 'meter_lari';
    const hasDimensionInputs = isM2 || isMeterLari;
    const dimensions = isM2
        ? { width: dimensionNumber(widthInput), length: dimensionNumber(lengthInput) }
        : isMeterLari
          ? { length: dimensionNumber(lengthInput) }
          : {};
    const request = draft ? { draft, ...dimensions } : { ...dimensions };
    const rollWidthDisplay =
        isMeterLari
        && fixedRollWidth !== null
        && fixedRollWidth !== undefined
        && String(fixedRollWidth).trim() !== ''
            ? formatRollWidth(fixedRollWidth)
            : null;
    const simulation = useQuery({
        queryKey: ['product-margin-simulator', productId, draft ?? null, dimensions],
        queryFn: () => api.simulateProduct(productId, request),
        retry: false,
    });
    const data = simulation.data;
    const rows = data?.rows ?? [];

    return (
        <Modal
            open
            onClose={onClose}
            size="xl"
            title="Simulasi Margin"
            description={productName}
            footer={
                <Button variant="secondary" onClick={onClose}>
                    Tutup
                </Button>
            }
        >
            <div className="space-y-4">
                {hasDimensionInputs ? (
                    <div className="space-y-2">
                        <div className={isM2 ? 'grid gap-3 sm:grid-cols-2' : 'grid gap-3 sm:max-w-xs'}>
                            {isM2 ? (
                                <Input
                                    label="Lebar (m)"
                                    type="number"
                                    min={0.0001}
                                    max={999}
                                    step="any"
                                    value={widthInput}
                                    onChange={(event) => setWidthInput(event.target.value)}
                                />
                            ) : null}
                            <Input
                                label="Panjang (m)"
                                type="number"
                                min={0.0001}
                                max={999}
                                step="any"
                                value={lengthInput}
                                onChange={(event) => setLengthInput(event.target.value)}
                            />
                        </div>
                        {rollWidthDisplay !== null ? (
                            <p className="text-light-muted text-xs dark:text-gray-400">
                                Lebar roll: {rollWidthDisplay} m
                            </p>
                        ) : null}
                    </div>
                ) : null}
                {simulation.isLoading ? (
                    <div className="flex flex-col items-center justify-center gap-3 py-10">
                        <Spinner className="text-brand-primary h-6 w-6" />
                        <p className="text-light-muted text-sm dark:text-gray-400">
                            Memuat simulasi margin...
                        </p>
                    </div>
                ) : simulation.isError ? (
                    <EmptyState
                        title="Simulasi margin gagal dimuat"
                        description={errorMessage(simulation.error)}
                        action={
                            <Button variant="secondary" onClick={() => void simulation.refetch()}>
                                Coba lagi
                            </Button>
                        }
                    />
                ) : (
                    <div className="space-y-4">
                        {data?.has_negative_margin ? (
                            <div
                                role="alert"
                                className="rounded-xl border border-red-300 bg-red-50 px-3 py-2 text-sm text-red-700 dark:border-red-500/50 dark:bg-red-500/10 dark:text-red-300"
                            >
                                Terdapat margin negatif pada salah satu sel simulasi. Periksa kembali
                                harga, tier, atau diskon reseller.
                            </div>
                        ) : null}
                        {rows.length === 0 ? (
                            <EmptyState
                                title="Belum ada data simulasi"
                                description="Tidak ada sampel jumlah untuk ditampilkan."
                            />
                        ) : (
                            <SimulationMatrix productName={productName} rows={rows} />
                        )}
                    </div>
                )}
            </div>
        </Modal>
    );
}
