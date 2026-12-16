<?php

declare(strict_types=1);

namespace App\Modules\Sales\Actions;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\SafeBroadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ArchiveCustomer
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function execute(Customer $customer, User $actor): void
    {
        DB::transaction(function () use ($customer, $actor): void {
            $locked = Customer::query()
                ->whereKey($customer->id)
                ->lockForUpdate()
                ->firstOrFail();

            $hasUnpaidReceivable = Invoice::query()
                ->where('customer_id', $locked->id)
                ->whereIn('status', [0, 1])
                ->where('accounts_receivable', '>', 0)
                ->exists();

            if ($hasUnpaidReceivable) {
                throw ValidationException::withMessages([
                    'customer' => 'Pelanggan masih memiliki piutang yang belum lunas dan tidak dapat diarsipkan.',
                ]);
            }

            $before = $this->snapshot($locked);

            $locked->delete();

            $this->audit->record(
                $actor,
                'DELETE',
                "Mengarsipkan pelanggan: {$locked->name}",
                $locked,
                [
                    'before' => $before,
                    'after' => null,
                ],
                $actor->branch_id,
            );
        });

        SafeBroadcast::orderUpdated($actor->branch_id, $actor);
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(Customer $customer): array
    {
        return [
            'name' => $customer->name,
            'phone' => $customer->phone,
            'email' => $customer->email,
            'address' => $customer->address,
            'institution' => $customer->institution,
            'institutions' => $customer->institutions,
            'type' => $customer->type,
        ];
    }
}
