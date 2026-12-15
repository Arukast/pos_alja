<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', static function (Blueprint $table): void {
            $table->string('cancel_fault', 20)->nullable();
            $table->decimal('forfeited_amount', 15, 2)->default('0.00');
            $table->decimal('refunded_amount', 15, 2)->default('0.00');
            $table->string('delivery_method', 20)->default('pickup');
            $table->decimal('delivery_fee', 12, 2)->default('0.00');
            $table->string('delivery_address', 500)->nullable();
            $table->string('delivery_courier', 100)->nullable();
            $table->string('delivery_tracking_number', 100)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('invoices', static function (Blueprint $table): void {
            $table->dropColumn([
                'cancel_fault',
                'forfeited_amount',
                'refunded_amount',
                'delivery_method',
                'delivery_fee',
                'delivery_address',
                'delivery_courier',
                'delivery_tracking_number',
            ]);
        });
    }
};
