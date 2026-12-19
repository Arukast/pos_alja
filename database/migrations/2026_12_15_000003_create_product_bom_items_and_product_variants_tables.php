<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_bom_items', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('product_id')->constrained('products')->cascadeOnDelete();
            $table->foreignUuid('material_id')->constrained('materials');
            $table->decimal('usage_per_unit', 12, 4);
            $table->string('usage_basis', 20)->default('per_unit');
            $table->boolean('include_price')->default(false);
            $table->timestamps();

            $table->unique(['product_id', 'material_id']);
        });

        Schema::create('product_variants', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('product_id')->constrained('products')->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('sku', 64)->nullable();
            $table->decimal('price_delta', 12, 2)->default('0.00');
            $table->decimal('cost_delta', 12, 2)->default('0.00');
            $table->foreignUuid('material_id')->nullable()->constrained('materials')->nullOnDelete();
            $table->integer('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['product_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_variants');
        Schema::dropIfExists('product_bom_items');
    }
};
