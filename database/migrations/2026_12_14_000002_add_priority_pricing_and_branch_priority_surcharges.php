<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Restore order matters: orders must exist before its children. */
    private const INVOICE_CHILDREN = ['orders', 'order_status_logs', 'payments'];

    /** SQLite's historic SQLITE_MAX_VARIABLE_NUMBER is 999; keep each insert well below it. */
    private const RESTORE_CHUNK = 20;

    public function up(): void
    {
        $snapshot = $this->snapshotInvoiceGraph();

        Schema::table('branches', function (Blueprint $table): void {
            $table->string('priority_high_fee_type', 16)->default('percent');
            $table->decimal('priority_high_fee_value', 12, 2)->default(0.00);
            $table->string('priority_urgent_fee_type', 16)->default('percent');
            $table->decimal('priority_urgent_fee_value', 12, 2)->default(0.00);
        });

        Schema::table('invoices', function (Blueprint $table): void {
            $table->unsignedTinyInteger('priority')->default(1)->index('invoices_priority_index');
            $table->string('priority_fee_type', 16)->nullable();
            $table->decimal('priority_fee_value', 12, 2)->default(0.00);
            $table->decimal('priority_fee', 12, 2)->default(0.00);
        });

        // Restore first: SQLite can rebuild invoices and cascade orders away, and the
        // backfill must read the restored order priorities.
        $this->restoreInvoiceGraph($snapshot);

        DB::table('invoices')->update([
            'priority' => DB::raw('COALESCE((SELECT MAX(orders.priority) FROM orders WHERE orders.invoice_id = invoices.id), 1)'),
        ]);
    }

    public function down(): void
    {
        $snapshot = $this->snapshotInvoiceGraph();

        Schema::table('invoices', function (Blueprint $table): void {
            $table->dropIndex('invoices_priority_index');
            $table->dropColumn(['priority', 'priority_fee_type', 'priority_fee_value', 'priority_fee']);
        });

        Schema::table('branches', function (Blueprint $table): void {
            $table->dropColumn([
                'priority_high_fee_type',
                'priority_high_fee_value',
                'priority_urgent_fee_type',
                'priority_urgent_fee_value',
            ]);
        });

        $this->restoreInvoiceGraph($snapshot);
    }

    /**
     * SQLite rebuilds invoices to drop the columns. Inside a transaction
     * PRAGMA foreign_keys = 0 is a no-op, so the temporary-table drop cascades into
     * orders, payments and order_status_logs, and nulls wasted_materials.order_id.
     * Outside a transaction the pragma works, the children survive, and the restore
     * below must not duplicate them. PostgreSQL alters in place, so this is a no-op.
     *
     * @return array{children: array<string, list<array<string, mixed>>>, wasted: array<string, string>}
     */
    private function snapshotInvoiceGraph(): array
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            return ['children' => [], 'wasted' => []];
        }

        $children = [];
        foreach (self::INVOICE_CHILDREN as $table) {
            $children[$table] = DB::table($table)->get()
                ->map(static fn (object $row): array => (array) $row)
                ->all();
        }

        $wasted = DB::table('wasted_materials')
            ->whereNotNull('order_id')
            ->pluck('order_id', 'id')
            ->map(static fn (mixed $orderId): string => (string) $orderId)
            ->all();

        return ['children' => $children, 'wasted' => $wasted];
    }

    /**
     * @param  array{children: array<string, list<array<string, mixed>>>, wasted: array<string, string>}  $snapshot
     */
    private function restoreInvoiceGraph(array $snapshot): void
    {
        foreach ($snapshot['children'] as $table => $rows) {
            // insertOrIgnore: rows already present (no cascade outside a transaction) are kept.
            foreach (array_chunk($rows, self::RESTORE_CHUNK) as $chunk) {
                DB::table($table)->insertOrIgnore($chunk);
            }
        }

        foreach ($snapshot['wasted'] as $materialId => $orderId) {
            DB::table('wasted_materials')
                ->where('id', $materialId)
                ->whereNull('order_id')
                ->update(['order_id' => $orderId]);
        }
    }
};
