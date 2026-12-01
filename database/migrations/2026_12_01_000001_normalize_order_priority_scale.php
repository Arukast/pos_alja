<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** SQLite's historic SQLITE_MAX_VARIABLE_NUMBER is 999; keep each insert well below it. */
    private const RESTORE_CHUNK = 20;

    public function up(): void
    {
        DB::table('orders')->where('priority', 0)->update(['priority' => 1]);

        $snapshot = $this->snapshotOrderChildren();

        Schema::table('orders', function (Blueprint $table): void {
            $table->unsignedTinyInteger('priority')->default(1)->change();
        });

        Schema::table('orders', function (Blueprint $table): void {
            $table->index(['invoice_id', 'priority']);
        });

        $this->restoreOrderChildren($snapshot);
    }

    public function down(): void
    {
        $snapshot = $this->snapshotOrderChildren();

        Schema::table('orders', function (Blueprint $table): void {
            $table->dropIndex(['invoice_id', 'priority']);
        });

        Schema::table('orders', function (Blueprint $table): void {
            $table->unsignedTinyInteger('priority')->default(0)->change();
        });

        $this->restoreOrderChildren($snapshot);
    }

    /**
     * SQLite rebuilds orders for ->change(); inside a transaction the temporary-table
     * drop cascades into order_status_logs and nulls wasted_materials.order_id.
     * PostgreSQL alters in place, so this is a no-op there.
     *
     * @return array{logs: array<int, array<string, mixed>>, wasted: array<string, string>}
     */
    private function snapshotOrderChildren(): array
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            return ['logs' => [], 'wasted' => []];
        }

        return [
            'logs' => DB::table('order_status_logs')->get()
                ->map(static fn (object $row): array => (array) $row)
                ->all(),
            'wasted' => DB::table('wasted_materials')
                ->whereNotNull('order_id')
                ->pluck('order_id', 'id')
                ->map(static fn (mixed $orderId): string => (string) $orderId)
                ->all(),
        ];
    }

    /**
     * @param  array{logs: array<int, array<string, mixed>>, wasted: array<string, string>}  $snapshot
     */
    private function restoreOrderChildren(array $snapshot): void
    {
        // insertOrIgnore: rows already present (no cascade outside a transaction) are kept.
        foreach (array_chunk($snapshot['logs'], self::RESTORE_CHUNK) as $chunk) {
            DB::table('order_status_logs')->insertOrIgnore($chunk);
        }

        foreach ($snapshot['wasted'] as $materialId => $orderId) {
            DB::table('wasted_materials')
                ->where('id', $materialId)
                ->whereNull('order_id')
                ->update(['order_id' => $orderId]);
        }
    }
};
