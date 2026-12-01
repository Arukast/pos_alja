<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expenses', function (Blueprint $table): void {
            $table->string('payment_method', 20)->default('Cash');
        });

        // Separate closure: SQLite rebuilds the table when a column is dropped.
        Schema::table('expenses', function (Blueprint $table): void {
            $table->dropColumn('type');
        });
    }

    public function down(): void
    {
        // Original type values are unrecoverable; every restored row gets the default.
        Schema::table('expenses', function (Blueprint $table): void {
            $table->string('type', 20)->default('laba');
        });

        Schema::table('expenses', function (Blueprint $table): void {
            $table->dropColumn('payment_method');
        });
    }
};
