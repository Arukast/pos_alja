<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    private const PIVOTS = [
        'material_product' => 'material_id',
        'attribute_product' => 'attribute_id',
        'attribute_type_product' => 'attribute_type_id',
    ];

    public function up(): void
    {
        $branchIds = DB::table('branches')->where('is_active', true)->pluck('id')->all();
        $originalIds = DB::table('products')->orderBy('id')->pluck('id')->all();

        // SQLite rebuilds products for both schema statements below, and the
        // rebuild's implicit DELETE cascades child rows, so capture them first.
        $pivots = [];
        foreach (self::PIVOTS as $table => $column) {
            $pivots[$table] = DB::table($table)->whereIn('product_id', $originalIds)->get()->all();
        }
        $tiers = DB::table('product_quantity_discounts')
            ->whereIn('product_id', $originalIds)->get()->all();
        $orders = DB::table('orders')
            ->join('invoices', 'orders.invoice_id', '=', 'invoices.id')
            ->whereNotNull('orders.product_id')
            ->select('orders.id', 'orders.product_id', 'invoices.branch_id')
            ->get()->all();

        Schema::table('products', function (Blueprint $table): void {
            $table->foreignUuid('branch_id')
                ->nullable()
                ->constrained('branches')
                ->cascadeOnDelete()
                ->index();
        });

        $map = [];
        if ($branchIds !== [] && $originalIds !== []) {
            $map = $this->copyProducts($originalIds, $branchIds);
        }

        Schema::table('products', function (Blueprint $table): void {
            $table->foreignUuid('branch_id')->nullable(false)->change();
        });

        if ($map !== []) {
            $this->restoreChildren($pivots, $tiers, $orders, $map, $branchIds);
        }
    }

    /**
     * @param  list<string>  $originalIds
     * @param  list<string>  $branchIds
     * @return array<string, array<string, string>>
     */
    private function copyProducts(array $originalIds, array $branchIds): array
    {
        return DB::transaction(function () use ($originalIds, $branchIds): array {
            // Snapshot the ids first: inserts add random UUIDs to the same table.
            $map = [];
            foreach (array_chunk($originalIds, 100) as $ids) {
                foreach (DB::table('products')->whereIn('id', $ids)->get() as $product) {
                    foreach ($branchIds as $branchId) {
                        $newId = (string) Str::uuid();
                        DB::table('products')->insert([
                            'id' => $newId,
                            'branch_id' => $branchId,
                            'product_category_id' => $product->product_category_id,
                            'name' => $product->name,
                            'selling_unit' => $product->selling_unit,
                            'price' => $product->price,
                            'cost' => $product->cost,
                            'is_active' => $product->is_active,
                            'requires_material' => $product->requires_material,
                            'uses_attributes' => $product->uses_attributes,
                            'deleted_at' => $product->deleted_at,
                            'created_at' => $product->created_at ?? now(),
                            'updated_at' => $product->updated_at ?? now(),
                        ]);

                        $map[$product->id][$branchId] = $newId;
                    }
                }
            }

            DB::table('products')->whereIn('id', $originalIds)->delete();

            return $map;
        });
    }

    /**
     * @param  array<string, list<object>>  $pivots
     * @param  list<object>  $tiers
     * @param  list<object>  $orders
     * @param  array<string, array<string, string>>  $map
     * @param  list<string>  $branchIds
     */
    private function restoreChildren(array $pivots, array $tiers, array $orders, array $map, array $branchIds): void
    {
        DB::transaction(function () use ($pivots, $tiers, $orders, $map, $branchIds): void {
            foreach ($pivots as $table => $rows) {
                $column = self::PIVOTS[$table];
                $inserts = [];
                foreach ($rows as $row) {
                    foreach ($branchIds as $branchId) {
                        $inserts[] = [
                            'product_id' => $map[$row->product_id][$branchId],
                            $column => $row->{$column},
                            'created_at' => $row->created_at ?? now(),
                            'updated_at' => $row->updated_at ?? now(),
                        ];
                    }
                }
                foreach (array_chunk($inserts, 200) as $chunk) {
                    DB::table($table)->insert($chunk);
                }
            }

            $tierInserts = [];
            foreach ($tiers as $tier) {
                foreach ($branchIds as $branchId) {
                    $tierInserts[] = [
                        'id' => (string) Str::uuid(),
                        'product_id' => $map[$tier->product_id][$branchId],
                        'min_qty' => $tier->min_qty,
                        'discount_percent' => $tier->discount_percent,
                        'created_at' => $tier->created_at ?? now(),
                        'updated_at' => $tier->updated_at ?? now(),
                    ];
                }
            }
            foreach (array_chunk($tierInserts, 200) as $chunk) {
                DB::table('product_quantity_discounts')->insert($chunk);
            }

            foreach ($orders as $order) {
                $branchId = $order->branch_id;
                if ($branchId === null || ! isset($map[$order->product_id][$branchId])) {
                    $branchId = $branchIds[0];
                }

                $newProductId = $map[$order->product_id][$branchId] ?? null;
                if ($newProductId !== null) {
                    DB::table('orders')->where('id', $order->id)
                        ->update(['product_id' => $newProductId]);
                }
            }
        });
    }

    public function down(): void
    {
        // The original global products cannot be reconstructed after the copy-and-delete backfill.
        Schema::table('products', function (Blueprint $table): void {
            $table->dropForeign(['branch_id']);
            $table->dropColumn('branch_id');
        });
    }
};
