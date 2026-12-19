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
        Schema::table('products', static function (Blueprint $table): void {
            $table->string('sku', 64)->nullable();
            $table->unsignedSmallInteger('estimated_lead_hours')->nullable();
            $table->decimal('fixed_roll_width', 8, 4)->nullable();
            $table->decimal('min_charge_unit', 10, 4)->nullable();
            $table->string('min_charge_mode', 20)->default('total');
            $table->decimal('min_charge_amount', 12, 2)->default('0.00');
            $table->decimal('setup_fee', 12, 2)->default('0.00');
            $table->decimal('setup_cost', 12, 2)->default('0.00');
            $table->boolean('supports_double_sided')->default(false);
            $table->decimal('double_sided_price_multiplier', 6, 4)->default('1.0000');
            $table->boolean('supports_pages')->default(false);
            $table->unsignedInteger('default_pages')->default(1);
            $table->unsignedInteger('pages_per_sheet')->default(1);
        });

        if (! Schema::hasIndex('products', 'products_branch_id_sku_unique')) {
            DB::statement(
                'CREATE UNIQUE INDEX products_branch_id_sku_unique ON products (branch_id, sku)'
                .' WHERE sku IS NOT NULL AND deleted_at IS NULL'
            );
        }
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS products_branch_id_sku_unique');

        Schema::table('products', static function (Blueprint $table): void {
            $table->dropColumn([
                'sku',
                'estimated_lead_hours',
                'fixed_roll_width',
                'min_charge_unit',
                'min_charge_mode',
                'min_charge_amount',
                'setup_fee',
                'setup_cost',
                'supports_double_sided',
                'double_sided_price_multiplier',
                'supports_pages',
                'default_pages',
                'pages_per_sheet',
            ]);
        });
    }
};
