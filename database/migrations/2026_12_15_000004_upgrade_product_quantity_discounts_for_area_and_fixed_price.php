<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_quantity_discounts', static function (Blueprint $table): void {
            $table->string('tier_basis', 20)->default('quantity');
            $table->string('pricing_mode', 20)->default('percent_discount');
            $table->decimal('unit_price', 12, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('product_quantity_discounts', static function (Blueprint $table): void {
            $table->dropColumn(['tier_basis', 'pricing_mode', 'unit_price']);
        });
    }
};
