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
            $table->boolean('requires_design')->default(true);
            $table->unsignedTinyInteger('design_status')->default(0);
            $table->timestampTz('design_approved_at')->nullable();
            $table->unsignedTinyInteger('priority')->default(0);
        });

        // Production already started, so design must have happened; keep the old timestamp.
        DB::table('orders')
            ->whereIn('status', [1, 2, 3])
            ->update([
                'design_status' => 2,
                'design_approved_at' => DB::raw('updated_at'),
            ]);
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn(['requires_design', 'design_status', 'design_approved_at', 'priority']);
        });
    }
};
