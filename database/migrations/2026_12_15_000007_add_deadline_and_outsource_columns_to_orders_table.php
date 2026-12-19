<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', static function (Blueprint $table): void {
            $table->date('deadline')->nullable();
            $table->boolean('is_outsourced')->default(false);
            $table->string('outsource_status', 20)->nullable();
            $table->foreignUuid('outsource_supplier_id')->nullable()->constrained('suppliers')->nullOnDelete();
            $table->string('outsource_vendor_name', 255)->nullable();
            $table->decimal('outsource_cost', 12, 2)->nullable();
            $table->decimal('outsource_original_cost', 12, 2)->nullable();
            $table->timestamp('outsource_sent_at')->nullable();
            $table->timestamp('outsource_received_at')->nullable();
            $table->string('outsource_notes', 500)->nullable();

            $table->index('is_outsourced');
        });
    }

    public function down(): void
    {
        Schema::table('orders', static function (Blueprint $table): void {
            $table->dropIndex(['is_outsourced']);
            $table->dropForeign(['outsource_supplier_id']);
            $table->dropColumn([
                'deadline',
                'is_outsourced',
                'outsource_status',
                'outsource_supplier_id',
                'outsource_vendor_name',
                'outsource_cost',
                'outsource_original_cost',
                'outsource_sent_at',
                'outsource_received_at',
                'outsource_notes',
            ]);
        });
    }
};
