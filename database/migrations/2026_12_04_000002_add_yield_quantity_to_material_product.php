<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('material_product', function (Blueprint $table): void {
            $table->decimal('yield_quantity', 12, 4)->default('1.0000');
        });

        DB::transaction(function (): void {
            $pairs = DB::table('material_product')
                ->join('products', 'products.id', '=', 'material_product.product_id')
                ->join('materials', 'materials.id', '=', 'material_product.material_id')
                ->whereIn('products.name', ['Brosur A5 Full Colour', 'Flyer A5'])
                ->where('materials.name', 'Art Paper 150g A4')
                ->select('material_product.product_id', 'material_product.material_id')
                ->get();

            foreach ($pairs as $pair) {
                DB::table('material_product')
                    ->where('product_id', $pair->product_id)
                    ->where('material_id', $pair->material_id)
                    ->update(['yield_quantity' => '2.0000']);
            }
        });
    }

    public function down(): void
    {
        Schema::table('material_product', function (Blueprint $table): void {
            $table->dropColumn('yield_quantity');
        });
    }
};
