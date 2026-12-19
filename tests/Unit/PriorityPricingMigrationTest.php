<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Order;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class PriorityPricingMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_priority_pricing_migration_backfills_invoice_priority_from_orders(): void
    {
        $migration = $this->migration('2026_12_14_000002_add_priority_pricing_and_branch_priority_surcharges.php');
        $migration->down();

        $branchId = (string) Branch::create(['name' => 'Priority Migration Branch'])->id;
        $customerId = (string) Customer::create(['name' => 'Priority Migration Customer'])->id;
        $invoiceId = (string) Invoice::create([
            'invoice_number' => 'INV-PRIO-'.Str::uuid(),
            'branch_id' => $branchId,
            'created_date' => now()->toDateString(),
            'customer_id' => $customerId,
        ])->id;

        foreach ([2, 3] as $priority) {
            Order::create([
                'invoice_id' => $invoiceId,
                'ordered_at' => now()->toDateString(),
                'priority' => $priority,
            ]);
        }

        $migration->up();

        $this->assertSame(2, Order::query()->where('invoice_id', $invoiceId)->count());

        $invoice = DB::table('invoices')->where('id', $invoiceId)->first();
        $this->assertSame(3, (int) $invoice->priority);
        $this->assertNull($invoice->priority_fee_type);
        $this->assertSame(0.0, (float) $invoice->priority_fee_value);
        $this->assertSame(0.0, (float) $invoice->priority_fee);

        $branch = DB::table('branches')->where('id', $branchId)->first();
        $this->assertSame('percent', $branch->priority_high_fee_type);
        $this->assertSame('percent', $branch->priority_urgent_fee_type);
        $this->assertSame(0.0, (float) $branch->priority_high_fee_value);
        $this->assertSame(0.0, (float) $branch->priority_urgent_fee_value);
    }

    public function test_branch_priority_surcharge_defaults_to_flat_zero_for_normal_priority(): void
    {
        $branch = Branch::create([
            'name' => 'Priority Surcharge Branch',
            'priority_high_fee_type' => 'percent',
            'priority_high_fee_value' => 10,
            'priority_urgent_fee_type' => 'flat',
            'priority_urgent_fee_value' => 25000,
        ]);

        $this->assertSame(['type' => 'flat', 'value' => 0.0], $branch->getPrioritySurcharge(1));
        $this->assertSame(['type' => 'percent', 'value' => 10.0], $branch->getPrioritySurcharge(2));
        $this->assertSame(['type' => 'flat', 'value' => 25000.0], $branch->getPrioritySurcharge(3));
        $this->assertSame(['type' => 'flat', 'value' => 0.0], $branch->getPrioritySurcharge(9));
    }

    private function migration(string $file): Migration
    {
        $path = database_path('migrations/'.$file);
        $this->assertFileExists($path);

        return require $path;
    }
}
