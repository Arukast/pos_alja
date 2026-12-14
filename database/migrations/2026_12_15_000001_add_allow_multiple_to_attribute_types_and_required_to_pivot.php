<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attribute_types', static function (Blueprint $table): void {
            $table->boolean('allow_multiple')->default(false);
        });

        Schema::table('attribute_type_product', static function (Blueprint $table): void {
            $table->boolean('is_required')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('attribute_type_product', static function (Blueprint $table): void {
            $table->dropColumn('is_required');
        });

        Schema::table('attribute_types', static function (Blueprint $table): void {
            $table->dropColumn('allow_multiple');
        });
    }
};
