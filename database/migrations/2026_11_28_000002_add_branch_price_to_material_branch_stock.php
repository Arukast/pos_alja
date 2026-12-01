<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('material_branch_stock', function (Blueprint $table): void {
            $table->decimal('price', 12, 2)->nullable();
            $table->decimal('cost', 12, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('material_branch_stock', function (Blueprint $table): void {
            $table->dropColumn(['price', 'cost']);
        });
    }
};
