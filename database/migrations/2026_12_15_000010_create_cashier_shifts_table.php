<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cashier_shifts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('branch_id')->constrained('branches');
            $table->foreignUuid('cashier_id')->constrained('users');
            $table->foreignUuid('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 20)->default('open');
            $table->timestamp('opened_at');
            $table->timestamp('closed_at')->nullable();
            $table->decimal('opening_cash', 15, 2);
            $table->decimal('cash_payments_total', 15, 2)->default('0.00');
            $table->decimal('transfer_payments_total', 15, 2)->default('0.00');
            $table->decimal('qris_payments_total', 15, 2)->default('0.00');
            $table->decimal('cash_expenses_total', 15, 2)->default('0.00');
            $table->decimal('cash_refunds_total', 15, 2)->default('0.00');
            $table->decimal('expected_cash', 15, 2)->default('0.00');
            $table->decimal('counted_cash', 15, 2)->nullable();
            $table->decimal('variance', 15, 2)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['branch_id', 'status', 'opened_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cashier_shifts');
    }
};
