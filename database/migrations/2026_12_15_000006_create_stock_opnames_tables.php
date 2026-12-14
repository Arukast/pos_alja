<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_opnames', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('opname_number', 50)->unique();
            $table->foreignUuid('branch_id')->constrained('branches')->restrictOnDelete();
            $table->string('status', 20)->default('draft');
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('finalized_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('finalized_at')->nullable();
            $table->text('notes')->nullable();
            $table->decimal('total_variance_value', 15, 2)->default('0.00');
            $table->timestamps();

            $table->index('branch_id');
            $table->index('status');
        });

        Schema::create('stock_opname_items', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('stock_opname_id')->constrained('stock_opnames')->cascadeOnDelete();
            $table->foreignUuid('material_id')->constrained('materials')->restrictOnDelete();
            $table->decimal('system_quantity', 12, 2);
            $table->decimal('physical_quantity', 12, 2)->nullable();
            $table->decimal('variance_quantity', 12, 2)->default('0.00');
            $table->decimal('unit_cost', 12, 2)->default('0.00');
            $table->decimal('variance_value', 15, 2)->default('0.00');
            $table->string('notes', 255)->nullable();
            $table->timestamps();

            $table->unique(['stock_opname_id', 'material_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_opname_items');
        Schema::dropIfExists('stock_opnames');
    }
};
