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
            $table->foreignUuid('variant_id')
                ->nullable()
                ->constrained('product_variants')
                ->nullOnDelete();
            $table->string('variant_name', 120)->nullable();
            $table->unsignedTinyInteger('sides')->default(1);
            $table->unsignedInteger('page_count')->default(1);
            $table->decimal('setup_fee', 12, 2)->default('0.00');
        });
    }

    public function down(): void
    {
        Schema::table('orders', static function (Blueprint $table): void {
            $table->dropForeign(['variant_id']);
            $table->dropColumn(['variant_id', 'variant_name', 'sides', 'page_count', 'setup_fee']);
        });
    }
};
