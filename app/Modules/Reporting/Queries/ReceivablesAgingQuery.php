<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Queries;

use App\Models\Invoice;
use App\Support\BranchReceiptSettings;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

final class ReceivablesAgingQuery
{
    public const BUCKETS = ['0_7', '8_30', '31_60', 'over_60'];

    /**
     * @param  array<string, mixed>  $filters
     * @return array{
     *     as_of: string,
     *     summary: array{
     *         total_receivable: float,
     *         invoice_count: int,
     *         overdue_count: int,
     *         overdue_total: float,
     *         buckets: array<string, array{count: int, total: float}>
     *     },
     *     by_customer: list<array{
     *         customer_id: string|null,
     *         customer_name: string,
     *         customer_phone: string|null,
     *         customer_type: string|null,
     *         invoice_count: int,
     *         overdue_count: int,
     *         total_receivable: float,
     *         oldest_invoice_date: string
     *     }>,
     *     invoices: LengthAwarePaginator
     * }
     */
    public function get(?string $branchId, array $filters = [], int $perPage = 20, int $page = 1): array
    {
        $asOf = today()->toDateString();
        $rows = $this->rows($branchId, $filters, $asOf);

        $customerId = $this->customerId($filters);
        $overdueOnly = $this->overdueOnly($filters);
        $bucket = $this->bucket($filters);

        $summaryRows = array_values(array_filter(
            $rows,
            fn (array $row): bool => $this->matchesCustomer($row, $customerId)
                && (! $overdueOnly || $row['is_overdue'] === true)
        ));

        $byCustomerRows = array_values(array_filter(
            $rows,
            fn (array $row): bool => ! $overdueOnly || $row['is_overdue'] === true
        ));

        $invoiceRows = array_values(array_filter(
            $summaryRows,
            fn (array $row): bool => $bucket === null || $row['bucket'] === $bucket
        ));

        [$sortColumn, $sortDirection] = $this->sortConfig($filters);
        $sortedInvoices = $this->sortRows($invoiceRows, $sortColumn, $sortDirection);

        $perPage = max(1, $perPage);
        $page = max(1, $page);
        $total = count($sortedInvoices);
        $items = array_slice($sortedInvoices, ($page - 1) * $perPage, $perPage);

        $paginator = new LengthAwarePaginator(
            $items,
            $total,
            $perPage,
            $page,
            ['path' => LengthAwarePaginator::resolveCurrentPath()]
        );
        $paginator->withQueryString();

        return [
            'as_of' => $asOf,
            'summary' => $this->summarize($summaryRows),
            'by_customer' => $this->groupByCustomer($byCustomerRows),
            'invoices' => $paginator,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{
     *     as_of: string,
     *     summary: array{
     *         total_receivable: float,
     *         invoice_count: int,
     *         overdue_count: int,
     *         overdue_total: float,
     *         buckets: array<string, array{count: int, total: float}>
     *     },
     *     by_customer: list<array{
     *         customer_id: string|null,
     *         customer_name: string,
     *         customer_phone: string|null,
     *         customer_type: string|null,
     *         invoice_count: int,
     *         overdue_count: int,
     *         total_receivable: float,
     *         oldest_invoice_date: string
     *     }>,
     *     invoices: list<array<string, mixed>>
     * }
     */
    public function export(?string $branchId, array $filters = []): array
    {
        $asOf = today()->toDateString();
        $rows = $this->rows($branchId, $filters, $asOf);

        $customerId = $this->customerId($filters);
        $overdueOnly = $this->overdueOnly($filters);
        $bucket = $this->bucket($filters);

        $summaryRows = array_values(array_filter(
            $rows,
            fn (array $row): bool => $this->matchesCustomer($row, $customerId)
                && (! $overdueOnly || $row['is_overdue'] === true)
        ));

        $byCustomerRows = array_values(array_filter(
            $rows,
            fn (array $row): bool => ! $overdueOnly || $row['is_overdue'] === true
        ));

        $invoiceRows = array_values(array_filter(
            $summaryRows,
            fn (array $row): bool => $bucket === null || $row['bucket'] === $bucket
        ));

        [$sortColumn, $sortDirection] = $this->sortConfig($filters);

        return [
            'as_of' => $asOf,
            'summary' => $this->summarize($summaryRows),
            'by_customer' => $this->groupByCustomer($byCustomerRows),
            'invoices' => $this->sortRows($invoiceRows, $sortColumn, $sortDirection),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    private function rows(?string $branchId, array $filters, string $asOf): array
    {
        $search = is_string($filters['search'] ?? null) ? trim($filters['search']) : '';

        $query = Invoice::query()
            ->with(['branch', 'customer'])
            ->whereIn('status', [0, 1])
            ->where('accounts_receivable', '>', 0);

        if ($branchId !== null && $branchId !== '' && $branchId !== 'all') {
            $query->where('branch_id', $branchId);
        }

        if ($search !== '') {
            $pattern = "%{$search}%";

            $query->where(function (Builder $invoiceQuery) use ($pattern): void {
                $invoiceQuery->whereLike('invoice_number', $pattern, false)
                    ->orWhereHas('customer', static function (Builder $customerQuery) use ($pattern): void {
                        $customerQuery->withTrashed()->whereLike('name', $pattern, false);
                    });
            });
        }

        $today = Carbon::parse($asOf)->startOfDay();
        $rows = [];

        foreach ($query->get() as $invoice) {
            $branch = $invoice->branch;
            $customer = $invoice->customer;
            $createdDate = Carbon::parse((string) $invoice->created_date)->toDateString();
            $ageDays = max(0, (int) Carbon::parse($createdDate)->startOfDay()->diffInDays($today));
            $deadline = $invoice->deadline !== null
                ? Carbon::parse((string) $invoice->deadline)->toDateString()
                : null;
            $isOverdue = $deadline !== null && Carbon::parse($deadline)->lt($today);
            $branchSettings = BranchReceiptSettings::receipt($branch?->settings);

            $rows[] = [
                'id' => (string) $invoice->id,
                'invoice_number' => (string) $invoice->invoice_number,
                'branch_id' => (string) $invoice->branch_id,
                'branch_name' => (string) ($branch->name ?? ''),
                'customer_id' => (string) $invoice->customer_id,
                'customer_name' => (string) ($customer->name ?? ''),
                'customer_phone' => $customer?->phone,
                'customer_type' => $customer?->type,
                'created_date' => $createdDate,
                'deadline' => $deadline,
                'age_days' => $ageDays,
                'bucket' => $this->bucketFor($ageDays),
                'is_overdue' => $isOverdue,
                'status' => (int) $invoice->status,
                'grand_total' => (float) $invoice->grand_total,
                'dp_amount' => (float) $invoice->dp_amount,
                'accounts_receivable' => (float) $invoice->accounts_receivable,
                'follow_up' => (bool) $invoice->follow_up,
                'branch_payment_info' => $branchSettings['payment_info'],
            ];
        }

        return $rows;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array{
     *     total_receivable: float,
     *     invoice_count: int,
     *     overdue_count: int,
     *     overdue_total: float,
     *     buckets: array<string, array{count: int, total: float}>
     * }
     */
    private function summarize(array $rows): array
    {
        $totalCents = 0;
        $overdueCents = 0;
        $overdueCount = 0;
        $bucketCounts = [];
        $bucketCents = [];

        foreach (self::BUCKETS as $bucket) {
            $bucketCounts[$bucket] = 0;
            $bucketCents[$bucket] = 0;
        }

        foreach ($rows as $row) {
            $cents = $this->cents($row['accounts_receivable']);
            $totalCents += $cents;
            $bucket = (string) $row['bucket'];
            $bucketCounts[$bucket] = ($bucketCounts[$bucket] ?? 0) + 1;
            $bucketCents[$bucket] = ($bucketCents[$bucket] ?? 0) + $cents;

            if ($row['is_overdue'] === true) {
                $overdueCents += $cents;
                $overdueCount++;
            }
        }

        $buckets = [];

        foreach (self::BUCKETS as $bucket) {
            $buckets[$bucket] = [
                'count' => $bucketCounts[$bucket],
                'total' => $this->fromCents($bucketCents[$bucket]),
            ];
        }

        return [
            'total_receivable' => $this->fromCents($totalCents),
            'invoice_count' => count($rows),
            'overdue_count' => $overdueCount,
            'overdue_total' => $this->fromCents($overdueCents),
            'buckets' => $buckets,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array{
     *     customer_id: string|null,
     *     customer_name: string,
     *     customer_phone: string|null,
     *     customer_type: string|null,
     *     invoice_count: int,
     *     overdue_count: int,
     *     total_receivable: float,
     *     oldest_invoice_date: string
     * }>
     */
    private function groupByCustomer(array $rows): array
    {
        $groups = [];

        foreach ($rows as $row) {
            $key = (string) ($row['customer_id'] ?? '');

            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'customer_id' => $row['customer_id'],
                    'customer_name' => (string) $row['customer_name'],
                    'customer_phone' => $row['customer_phone'],
                    'customer_type' => $row['customer_type'],
                    'invoice_count' => 0,
                    'overdue_count' => 0,
                    'total_cents' => 0,
                    'oldest_invoice_date' => (string) $row['created_date'],
                ];
            }

            $groups[$key]['invoice_count']++;
            $groups[$key]['total_cents'] += $this->cents($row['accounts_receivable']);

            if ($row['is_overdue'] === true) {
                $groups[$key]['overdue_count']++;
            }

            if ((string) $row['created_date'] < (string) $groups[$key]['oldest_invoice_date']) {
                $groups[$key]['oldest_invoice_date'] = (string) $row['created_date'];
            }
        }

        $summary = [];

        foreach ($groups as $group) {
            $summary[] = [
                'customer_id' => $group['customer_id'],
                'customer_name' => (string) $group['customer_name'],
                'customer_phone' => $group['customer_phone'],
                'customer_type' => $group['customer_type'],
                'invoice_count' => (int) $group['invoice_count'],
                'overdue_count' => (int) $group['overdue_count'],
                'total_receivable' => $this->fromCents((int) $group['total_cents']),
                'oldest_invoice_date' => (string) $group['oldest_invoice_date'],
            ];
        }

        usort($summary, function (array $left, array $right): int {
            $comparison = $this->cents($right['total_receivable']) <=> $this->cents($left['total_receivable']);

            if ($comparison !== 0) {
                return $comparison;
            }

            $nameComparison = strcmp((string) $left['customer_name'], (string) $right['customer_name']);

            if ($nameComparison !== 0) {
                return $nameComparison;
            }

            return strcmp((string) $left['customer_id'], (string) $right['customer_id']);
        });

        return array_slice($summary, 0, 20);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function sortRows(array $rows, string $sortColumn, string $sortDirection): array
    {
        $sign = $sortDirection === 'desc' ? -1 : 1;

        usort($rows, function (array $left, array $right) use ($sortColumn, $sign): int {
            if ($sortColumn === 'deadline') {
                $leftNull = $left['deadline'] === null;
                $rightNull = $right['deadline'] === null;

                if ($leftNull !== $rightNull) {
                    return $leftNull ? 1 : -1;
                }

                if (! $leftNull) {
                    $comparison = strcmp((string) $left['deadline'], (string) $right['deadline']);

                    if ($comparison !== 0) {
                        return $sign * $comparison;
                    }
                }
            } else {
                $comparison = match ($sortColumn) {
                    'accounts_receivable' => $this->cents($left['accounts_receivable'])
                        <=> $this->cents($right['accounts_receivable']),
                    'grand_total' => $this->cents($left['grand_total'])
                        <=> $this->cents($right['grand_total']),
                    default => strcmp((string) $left['created_date'], (string) $right['created_date']),
                };

                if ($comparison !== 0) {
                    return $sign * $comparison;
                }
            }

            return $sign * strcmp((string) $left['id'], (string) $right['id']);
        });

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{0: string, 1: string}
     */
    private function sortConfig(array $filters): array
    {
        $sort = $filters['sort'] ?? null;
        $direction = $filters['direction'] ?? null;

        return [
            is_string($sort) && in_array($sort, ['created_date', 'deadline', 'accounts_receivable', 'grand_total'], true)
                ? $sort
                : 'created_date',
            $direction === 'desc' ? 'desc' : 'asc',
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function bucket(array $filters): ?string
    {
        $bucket = $filters['bucket'] ?? null;

        return is_string($bucket) && in_array($bucket, self::BUCKETS, true) ? $bucket : null;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function customerId(array $filters): ?string
    {
        $customerId = $filters['customer_id'] ?? null;

        return is_string($customerId) && $customerId !== '' ? $customerId : null;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function overdueOnly(array $filters): bool
    {
        $value = $filters['overdue_only'] ?? false;

        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === true;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function matchesCustomer(array $row, ?string $customerId): bool
    {
        return $customerId === null || $row['customer_id'] === $customerId;
    }

    private function bucketFor(int $ageDays): string
    {
        if ($ageDays <= 7) {
            return '0_7';
        }

        if ($ageDays <= 30) {
            return '8_30';
        }

        if ($ageDays <= 60) {
            return '31_60';
        }

        return 'over_60';
    }

    private function cents(mixed $value): int
    {
        return (int) round((float) $value * 100);
    }

    private function fromCents(int $cents): float
    {
        return round($cents / 100, 2);
    }
}
