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
        Schema::table('orders', function (Blueprint $table): void {
            $table->string('design_mode', 20)->default('design_service');
            $table->decimal('design_fee', 15, 2)->default('0.00');
        });

        DB::transaction(function (): void {
            DB::table('orders')->where('requires_design', false)->update(['design_mode' => 'file_ready']);
            DB::table('orders')->update(['design_fee' => '0.00']);
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn(['design_mode', 'design_fee']);
        });
    }
};
