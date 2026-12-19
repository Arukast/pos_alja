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
        Schema::table('purchases', function (Blueprint $table): void {
            $table->foreignUuid('supplier_id')->nullable();
            $table->index('supplier_id');
            $table->foreign('supplier_id')->references('id')->on('suppliers')->nullOnDelete();
            $table->string('invoice_number', 100)->nullable();
            $table->string('payment_method', 20)->default('Cash');
            $table->string('payment_status', 20)->default('paid');
            $table->decimal('paid_amount', 15, 2)->default('0.00');
            $table->decimal('returned_amount', 15, 2)->default('0.00');
            $table->date('due_date')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->foreignUuid('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('void_reason', 255)->nullable();
        });

        Schema::table('purchase_items', function (Blueprint $table): void {
            $table->string('purchase_unit', 32)->nullable();
            $table->decimal('purchase_quantity', 12, 2)->nullable();
            $table->decimal('purchase_unit_cost', 12, 2)->nullable();
            $table->decimal('conversion_factor', 12, 4)->default('1.0000');
            $table->decimal('previous_branch_cost', 12, 2)->nullable();
            $table->decimal('returned_quantity', 12, 2)->default('0.00');
        });

        DB::table('purchases')->update([
            'paid_amount' => DB::raw('total_amount'),
            'payment_method' => 'Cash',
            'payment_status' => 'paid',
        ]);
    }

    public function down(): void
    {
        Schema::table('purchases', function (Blueprint $table): void {
            $table->dropForeign(['supplier_id']);
            $table->dropForeign(['voided_by']);
        });

        Schema::table('purchases', function (Blueprint $table): void {
            $table->dropIndex(['supplier_id']);
        });

        Schema::table('purchases', function (Blueprint $table): void {
            $table->dropColumn([
                'supplier_id',
                'invoice_number',
                'payment_method',
                'payment_status',
                'paid_amount',
                'returned_amount',
                'due_date',
                'voided_at',
                'voided_by',
                'void_reason',
            ]);
        });

        Schema::table('purchase_items', function (Blueprint $table): void {
            $table->dropColumn([
                'purchase_unit',
                'purchase_quantity',
                'purchase_unit_cost',
                'conversion_factor',
                'previous_branch_cost',
                'returned_quantity',
            ]);
        });
    }
};
