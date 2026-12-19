import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';

import { api, type ReceivablesAgingParams } from '../../api/queries';
import type {
    ReceivablesAgingBucketKey,
    ReceivablesAgingCustomer,
} from '../../api/types';
import { useAuth } from '../../auth/useAuth';
import { PageBanner } from '../../components/PageBanner';
import { ReportFilterBar, type ReportDraft } from '../../components/ReportFilterBar';
import { whatsAppRowAction } from '../../components/WhatsAppButton';
import { RowActions } from '../../components/ui/RowActions';
import { Badge, type BadgeTone } from '../../components/ui/Badge';
import { Button } from '../../components/ui/Button';
import { Card, CardBody, CardHeader } from '../../components/ui/Card';
import { EmptyState } from '../../components/ui/EmptyState';
import { SearchInput } from '../../components/ui/SearchInput';
import { Pagination } from '../../components/ui/Pagination';
import { Select } from '../../components/ui/Select';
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
import { Toast } from '../../components/ui/Toast';
import { useBranches } from '../../hooks/useBranches';
import { useDebouncedValue } from '../../hooks/useDebouncedValue';
import { useReportExport } from '../../hooks/useReportExport';
import { cn } from '../../lib/cn';
import { formatDate, todayIso } from '../../lib/dates';
import { formatMoney } from '../../lib/money';
import {
    normalizeWhatsAppPhone,
    waPaymentReminderMessage,
} from '../../lib/whatsapp';

const bucketOptions: Array<{ key: ReceivablesAgingBucketKey; label: string }> = [
    { key: '0_7', label: '0–7 Hari' },
    { key: '8_30', label: '8–30 Hari' },
    { key: '31_60', label: '31–60 Hari' },
    { key: 'over_60', label: '> 60 Hari' },
];

const bucketLabels: Record<ReceivablesAgingBucketKey, string> = {
    '0_7': '0–7 Hari',
    '8_30': '8–30 Hari',
    '31_60': '31–60 Hari',
    over_60: '> 60 Hari',
};

const emptyBucket = { count: 0, total: '0.00' };

export interface ReceivablesAgingFilterState {
    branch: string;
    bucket: ReceivablesAgingBucketKey | null;
    overdueOnly: boolean;
    customerId: string | null;
    search: string;
}

// oxlint-disable-next-line react/only-export-components
export function receivablesAgingFilterParams(
    filters: ReceivablesAgingFilterState,
    isOwner: boolean
): ReceivablesAgingParams {
    const search = filters.search.trim();

    return {
        ...(isOwner ? { branch_id: filters.branch || 'all' } : {}),
        ...(filters.bucket ? { bucket: filters.bucket } : {}),
        ...(filters.overdueOnly ? { overdue_only: 1 } : {}),
        ...(filters.customerId ? { customer_id: filters.customerId } : {}),
        ...(search !== '' ? { search } : {}),
    };
}

function invoiceStatusBadge(status: number): { label: string; tone: BadgeTone } {
    if (status === 1) {
        return { label: 'DP', tone: 'info' };
    }

    if (status === 2) {
        return { label: 'Lunas', tone: 'success' };
    }

    if (status === 3) {
        return { label: 'Dibatalkan', tone: 'danger' };
    }

    return { label: 'Belum Lunas', tone: 'warning' };
}

export function ReceivablesAgingPage() {
    const today = todayIso();
    const { user } = useAuth();
    const isOwner = user?.role === 'owner';
    const role = isOwner ? 'owner' : 'manager';
    const branchesQuery = useBranches(isOwner);
    const { exporting, notice, clearNotice, exportReport } = useReportExport('receivables-aging');

    const [draft, setDraft] = useState<ReportDraft>({
        period: 'daily',
        start: today,
        end: today,
        branch: isOwner ? 'all' : '',
    });
    const [appliedBranch, setAppliedBranch] = useState(isOwner ? 'all' : '');
    const [searchInput, setSearchInput] = useState('');
    const [bucket, setBucket] = useState<ReceivablesAgingBucketKey | null>(null);
    const [overdueOnly, setOverdueOnly] = useState(false);
    const [selectedCustomer, setSelectedCustomer] = useState<{
        id: string;
        name: string;
    } | null>(null);
    const [page, setPage] = useState(1);
    const debouncedSearch = useDebouncedValue(searchInput, 300);

    const filterParams = receivablesAgingFilterParams(
        {
            branch: appliedBranch,
            bucket,
            overdueOnly,
            customerId: selectedCustomer?.id ?? null,
            search: debouncedSearch,
        },
        isOwner
    );

    const query = useQuery({
        queryKey: ['report', 'receivables-aging', role, filterParams, page],
        queryFn: () => api.report.receivablesAging({ ...filterParams, page }),
    });

    const data = query.data;
    const summary = data?.summary;
    const showBranchColumn = isOwner && appliedBranch === 'all';
    const invoiceColumnCount = showBranchColumn ? 11 : 10;

    const selectBucket = (next: ReceivablesAgingBucketKey) => {
        setBucket((current) => (current === next ? null : next));
        setPage(1);
    };

    const toggleOverdue = () => {
        setOverdueOnly((current) => !current);
        setPage(1);
    };

    const selectCustomer = (customer: ReceivablesAgingCustomer) => {
        if (!customer.customer_id) {
            return;
        }

        setSelectedCustomer({
            id: customer.customer_id,
            name: customer.customer_name,
        });
        setPage(1);
    };

    const clearCustomer = () => {
        setSelectedCustomer(null);
        setPage(1);
    };

    const handleApply = (next?: ReportDraft) => {
        if (next) {
            setDraft(next);
            setAppliedBranch(next.branch);
        } else {
            setAppliedBranch(draft.branch);
        }

        setPage(1);
    };

    return (
        <div className="space-y-6">
            <PageBanner
                eyebrow={isOwner ? 'Analitik Pemilik' : 'Analitik Cabang'}
                title="Aging Piutang"
                description="Pantau piutang pelanggan per umur jatuh tempo, pelanggan dengan tagihan terbesar, dan kirim pengingat pembayaran."
            />
            <ReportFilterBar
                draft={draft}
                branches={branchesQuery.data?.data ?? []}
                loading={query.isFetching}
                showBranch={isOwner}
                showPeriod={false}
                exporting={exporting}
                onChange={setDraft}
                onApply={handleApply}
                onExport={(format) => void exportReport(format, filterParams)}
                extraFilters={
                    <>
                        <div className="w-full min-w-0 sm:w-56">
                            <SearchInput
                                label="Cari"
                                type="search"
                                placeholder="Cari invoice atau pelanggan"
                                value={searchInput}
                                onChange={(event) => {
                                    setSearchInput(event.target.value);
                                    setPage(1);
                                }}
                            />
                        </div>
                        <div className="w-full sm:w-44">
                            <Select
                                label="Bucket"
                                value={bucket ?? ''}
                                onChange={(event) => {
                                    const value = event.target.value as
                                        | ReceivablesAgingBucketKey
                                        | '';
                                    setBucket(value === '' ? null : value);
                                    setPage(1);
                                }}
                            >
                                <option value="">Semua bucket</option>
                                {bucketOptions.map((option) => (
                                    <option key={option.key} value={option.key}>
                                        {option.label}
                                    </option>
                                ))}
                            </Select>
                        </div>
                        <Button
                            variant={overdueOnly ? 'primary' : 'secondary'}
                            size="sm"
                            className="h-10"
                            aria-pressed={overdueOnly}
                            onClick={toggleOverdue}
                        >
                            Lewat Tenggat
                        </Button>
                        {selectedCustomer ? (
                            <span className="border-outline-variant bg-surface text-on-surface inline-flex min-h-10 items-center gap-2 rounded-xl border px-3 text-xs font-semibold">
                                {`Pelanggan: ${selectedCustomer.name}`}
                                <Button
                                    variant="ghost"
                                    size="xs"
                                    aria-label="Hapus filter pelanggan"
                                    onClick={clearCustomer}
                                >
                                    Hapus
                                </Button>
                            </span>
                        ) : null}
                    </>
                }
            />

            {query.isLoading ? (
                <Card>
                    <div role="status" className="flex items-center justify-center px-5 py-16">
                        <Spinner className="text-primary h-6 w-6" />
                    </div>
                </Card>
            ) : null}

            {query.isError || (query.isPaused && !data) ? (
                <EmptyState
                    title="Aging piutang gagal dimuat"
                    description="Periksa koneksi lalu coba lagi."
                    action={
                        <Button variant="secondary" onClick={() => query.refetch()}>
                            Coba lagi
                        </Button>
                    }
                />
            ) : null}

            {data && summary ? (
                <>
                    <section aria-label="Ringkasan umur piutang" className="space-y-3">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <h2 className="font-semibold">Ringkasan Umur Piutang</h2>
                            <p className="text-on-surface-variant text-xs">
                                {`Per ${formatDate(data.as_of)} · Total piutang ${formatMoney(summary.total_receivable)}`}
                            </p>
                        </div>
                        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-5">
                            {bucketOptions.map((option) => {
                                const stats = summary.buckets[option.key] ?? emptyBucket;
                                const active = bucket === option.key;

                                return (
                                    <Button
                                        key={option.key}
                                        variant={active ? 'primary' : 'secondary'}
                                        size="sm"
                                        className="w-full flex-col gap-1 py-3"
                                        style={{
                                            height: 'auto',
                                            alignItems: 'flex-start',
                                            justifyContent: 'flex-start',
                                            whiteSpace: 'normal',
                                            textAlign: 'left',
                                        }}
                                        aria-label={`Filter ${option.label}`}
                                        aria-pressed={active}
                                        onClick={() => selectBucket(option.key)}
                                    >
                                        <span className="text-[10px] font-semibold uppercase tracking-wider opacity-80">
                                            {option.label}
                                        </span>
                                        <span className="text-lg font-extrabold tabular-nums">
                                            {`${stats.count} invoice`}
                                        </span>
                                        <span className="text-xs font-semibold tabular-nums">
                                            {formatMoney(stats.total)}
                                        </span>
                                    </Button>
                                );
                            })}
                            <Button
                                variant={overdueOnly ? 'primary' : 'secondary'}
                                size="sm"
                                className="w-full flex-col gap-1 py-3"
                                style={{
                                    height: 'auto',
                                    alignItems: 'flex-start',
                                    justifyContent: 'flex-start',
                                    whiteSpace: 'normal',
                                    textAlign: 'left',
                                }}
                                aria-label="Filter Lewat Tenggat"
                                aria-pressed={overdueOnly}
                                onClick={toggleOverdue}
                            >
                                <span className="text-[10px] font-semibold uppercase tracking-wider opacity-80">
                                    Lewat Tenggat
                                </span>
                                <span className="text-lg font-extrabold tabular-nums">
                                    {`${summary.overdue_count} invoice`}
                                </span>
                                <span className="text-xs font-semibold tabular-nums">
                                    {formatMoney(summary.overdue_total)}
                                </span>
                            </Button>
                        </div>
                    </section>

                    <Card className="min-w-0">
                        <CardHeader>
                            <h2 className="font-semibold">Pelanggan Teratas</h2>
                        </CardHeader>
                        <CardBody>
                            <Table ariaLabel="Pelanggan Teratas">
                                <TableHead>
                                    <TableRow>
                                        <TableHeaderCell>Pelanggan</TableHeaderCell>
                                        <TableHeaderCell>Telepon</TableHeaderCell>
                                        <TableHeaderCell>Tipe</TableHeaderCell>
                                        <TableHeaderCell className="text-right whitespace-nowrap">
                                            Invoice
                                        </TableHeaderCell>
                                        <TableHeaderCell className="text-right whitespace-nowrap">
                                            Lewat Tenggat
                                        </TableHeaderCell>
                                        <TableHeaderCell className="text-right whitespace-nowrap">
                                            Total Piutang
                                        </TableHeaderCell>
                                        <TableHeaderCell>Invoice Tertua</TableHeaderCell>
                                    </TableRow>
                                </TableHead>
                                <TableBody>
                                    {data.by_customer.length === 0 ? (
                                        <TableEmpty colSpan={7}>
                                            Belum ada piutang pelanggan.
                                        </TableEmpty>
                                    ) : (
                                        data.by_customer.map((customer) => (
                                            <tr
                                                key={customer.customer_id ?? customer.customer_name}
                                                onClick={() => selectCustomer(customer)}
                                                className={cn(
                                                    'hover:bg-surface-container',
                                                    customer.customer_id
                                                        ? 'cursor-pointer'
                                                        : '',
                                                    selectedCustomer?.id === customer.customer_id
                                                        ? 'bg-surface-container'
                                                        : ''
                                                )}
                                            >
                                                <TableCell>
                                                    <Button
                                                        variant="ghost"
                                                        size="xs"
                                                        className="-mx-2 max-w-full justify-start px-2 text-left font-semibold whitespace-normal"
                                                        aria-label={`Filter pelanggan ${customer.customer_name}`}
                                                        disabled={!customer.customer_id}
                                                        onClick={() => selectCustomer(customer)}
                                                    >
                                                        {customer.customer_name}
                                                    </Button>
                                                </TableCell>
                                                <TableCell className="whitespace-nowrap">
                                                    {customer.customer_phone || '-'}
                                                </TableCell>
                                                <TableCell className="whitespace-nowrap">
                                                    {customer.customer_type || '-'}
                                                </TableCell>
                                                <TableCell className="text-right tabular-nums">
                                                    {customer.invoice_count}
                                                </TableCell>
                                                <TableCell className="text-right tabular-nums">
                                                    {customer.overdue_count}
                                                </TableCell>
                                                <TableCell className="text-right tabular-nums whitespace-nowrap">
                                                    {formatMoney(customer.total_receivable)}
                                                </TableCell>
                                                <TableCell className="whitespace-nowrap">
                                                    {formatDate(customer.oldest_invoice_date)}
                                                </TableCell>
                                            </tr>
                                        ))
                                    )}
                                </TableBody>
                            </Table>
                        </CardBody>
                    </Card>

                    <Card className="min-w-0">
                        <CardHeader>
                            <h2 className="font-semibold">Invoice Belum Lunas</h2>
                        </CardHeader>
                        <CardBody className="space-y-4">
                            <Table ariaLabel="Invoice Belum Lunas">
                                <TableHead>
                                    <TableRow>
                                        <TableHeaderCell>Invoice</TableHeaderCell>
                                        {showBranchColumn ? (
                                            <TableHeaderCell>Cabang</TableHeaderCell>
                                        ) : null}
                                        <TableHeaderCell>Pelanggan</TableHeaderCell>
                                        <TableHeaderCell>Tanggal</TableHeaderCell>
                                        <TableHeaderCell>Jatuh Tempo</TableHeaderCell>
                                        <TableHeaderCell className="text-right whitespace-nowrap">
                                            Umur (Hari)
                                        </TableHeaderCell>
                                        <TableHeaderCell>Bucket</TableHeaderCell>
                                        <TableHeaderCell>Status</TableHeaderCell>
                                        <TableHeaderCell className="text-right whitespace-nowrap">
                                            Sisa Piutang
                                        </TableHeaderCell>
                                        <TableHeaderCell>Tindak Lanjut</TableHeaderCell>
                                        <TableHeaderCell className="w-px whitespace-nowrap text-right">Aksi</TableHeaderCell>
                                    </TableRow>
                                </TableHead>
                                <TableBody>
                                    {data.invoices.data.length === 0 ? (
                                        <TableEmpty colSpan={invoiceColumnCount}>
                                            Belum ada invoice belum lunas.
                                        </TableEmpty>
                                    ) : (
                                        data.invoices.data.map((item) => {
                                            const status = invoiceStatusBadge(item.status);
                                            const hasValidPhone =
                                                normalizeWhatsAppPhone(item.customer_phone) !== null;
                                            const reminderAction = hasValidPhone
                                                ? whatsAppRowAction({
                                                      phone: item.customer_phone,
                                                      label: 'Pengingat Pembayaran',
                                                      key: 'pengingat-pembayaran',
                                                      message: waPaymentReminderMessage({
                                                          invoiceNumber: item.invoice_number,
                                                          customerName: item.customer_name,
                                                          accountsReceivable:
                                                              item.accounts_receivable,
                                                          paymentInfo: item.branch_payment_info,
                                                      }),
                                                  })
                                                : null;

                                            return (
                                                <TableRow key={item.id}>
                                                    <TableCell className="font-medium whitespace-nowrap">
                                                        {item.invoice_number}
                                                    </TableCell>
                                                    {showBranchColumn ? (
                                                        <TableCell className="whitespace-nowrap">
                                                            {item.branch_name || '-'}
                                                        </TableCell>
                                                    ) : null}
                                                    <TableCell>{item.customer_name}</TableCell>
                                                    <TableCell className="whitespace-nowrap">
                                                        {formatDate(item.created_date)}
                                                    </TableCell>
                                                    <TableCell>
                                                        <div className="flex flex-wrap items-center gap-1.5 whitespace-nowrap">
                                                            <span>
                                                                {item.deadline
                                                                    ? formatDate(item.deadline)
                                                                    : '-'}
                                                            </span>
                                                            {item.is_overdue ? (
                                                                <Badge tone="danger">
                                                                    Lewat Tenggat
                                                                </Badge>
                                                            ) : null}
                                                        </div>
                                                    </TableCell>
                                                    <TableCell className="text-right tabular-nums">
                                                        {item.age_days}
                                                    </TableCell>
                                                    <TableCell className="whitespace-nowrap">
                                                        {bucketLabels[item.bucket] ?? item.bucket}
                                                    </TableCell>
                                                    <TableCell>
                                                        <Badge tone={status.tone}>
                                                            {status.label}
                                                        </Badge>
                                                    </TableCell>
                                                    <TableCell className="text-right tabular-nums whitespace-nowrap">
                                                        {formatMoney(item.accounts_receivable)}
                                                    </TableCell>
                                                    <TableCell>
                                                        {item.follow_up ? (
                                                            <Badge tone="success">Sudah</Badge>
                                                        ) : (
                                                            '-'
                                                        )}
                                                    </TableCell>
                                                    <TableCell className="w-px whitespace-nowrap text-right">
                                                        {reminderAction ? (
                                                            <RowActions
                                                                actions={[reminderAction]}
                                                                rowLabel={item.invoice_number}
                                                            />
                                                        ) : (
                                                            '-'
                                                        )}
                                                    </TableCell>
                                                </TableRow>
                                            );
                                        })
                                    )}
                                </TableBody>
                            </Table>
                            <Pagination
                                page={data.invoices.meta.current_page}
                                lastPage={data.invoices.meta.last_page}
                                total={data.invoices.meta.total}
                                perPage={data.invoices.meta.per_page}
                                onPageChange={setPage}
                            />
                        </CardBody>
                    </Card>
                </>
            ) : null}

            {notice ? (
                <Toast message={notice.message} tone={notice.tone} onClose={clearNotice} />
            ) : null}
        </div>
    );
}
