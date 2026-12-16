<?php

declare(strict_types=1);

namespace App\Modules\Sales\Actions;

use App\Models\Customer;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;

final class RestoreCustomer
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function execute(Customer $customer, User $actor): Customer
    {
        $restored = DB::transaction(function () use ($customer, $actor): Customer {
            $locked = Customer::query()
                ->withTrashed()
                ->whereKey($customer->id)
                ->lockForUpdate()
                ->firstOrFail();

            $wasTrashed = $locked->trashed();
            $locked->restore();

            if ($wasTrashed) {
                $this->audit->record(
                    $actor,
                    'RESTORE',
                    "Memulihkan pelanggan: {$locked->name}",
                    $locked,
                    ['after' => $this->snapshot($locked)],
                    $actor->branch_id,
                );
            }

            return $locked;
        });

        return $restored->fresh() ?? $restored;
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
