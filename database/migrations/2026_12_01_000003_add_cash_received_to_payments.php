<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Add an optional tendered-cash column to payments. Existing rows keep a null value.
 *
 * down() drops the column and permanently loses the tendered cash and change data:
 * neither can be reconstructed from amount or payment_method.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table): void {
            $table->decimal('cash_received', 15, 2)->nullable()->after('amount');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table): void {
            $table->dropColumn('cash_received');
        });
    }
};
