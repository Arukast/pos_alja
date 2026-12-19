<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Http\Resources;

use App\Support\Decimal;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class ReceivablesAgingInvoiceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var array<string, mixed> $row */
        $row = is_array($this->resource) ? $this->resource : [];

        return [
            'id' => $row['id'] ?? null,
            'invoice_number' => $row['invoice_number'] ?? null,
            'branch_id' => $row['branch_id'] ?? null,
            'branch_name' => $row['branch_name'] ?? null,
            'customer_id' => $row['customer_id'] ?? null,
            'customer_name' => $row['customer_name'] ?? null,
            'customer_phone' => $row['customer_phone'] ?? null,
            'created_date' => $row['created_date'] ?? null,
            'deadline' => $row['deadline'] ?? null,
            'age_days' => (int) ($row['age_days'] ?? 0),
            'bucket' => $row['bucket'] ?? null,
            'is_overdue' => (bool) ($row['is_overdue'] ?? false),
            'status' => (int) ($row['status'] ?? 0),
            'grand_total' => Decimal::money($row['grand_total'] ?? 0),
            'dp_amount' => Decimal::money($row['dp_amount'] ?? 0),
            'accounts_receivable' => Decimal::money($row['accounts_receivable'] ?? 0),
            'follow_up' => (bool) ($row['follow_up'] ?? false),
            'branch_payment_info' => $row['branch_payment_info'] ?? null,
        ];
    }
}
