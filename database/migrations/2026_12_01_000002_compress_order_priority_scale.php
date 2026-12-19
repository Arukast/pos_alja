<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Compress the five-level order priority scale to three levels (1 Normal, 2 Tinggi, 3 Urgent).
 *
 * Assumption check: the merged 2026_12_01_000001 migration already set the orders.priority
 * schema default to 1. If a target database reports a different default, stop and add a
 * guarded ->change() that keeps the SQLite child-row snapshot workaround from 000001
 * instead of silently continuing. This migration remaps data only: no schema, index or
 * default change, so order_status_logs and wasted_materials.order_id are untouched.
 *
 * down() is a best-effort spread (1 -> 3, 2 -> 4, 3 -> 5), not a restoration: the original
 * 2 and 4 are unrecoverable. The updates run highest-value first so a rewritten row is not
 * picked up by a later update and the documented 3/4/5 spread is preserved.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('orders')->where('priority', 0)->update(['priority' => 1]);
        DB::table('orders')->whereIn('priority', [1, 2])->update(['priority' => 1]);
        DB::table('orders')->where('priority', 3)->update(['priority' => 2]);
        DB::table('orders')->whereIn('priority', [4, 5])->update(['priority' => 3]);
    }

    public function down(): void
    {
        DB::table('orders')->where('priority', 3)->update(['priority' => 5]);
        DB::table('orders')->where('priority', 2)->update(['priority' => 4]);
        DB::table('orders')->where('priority', 1)->update(['priority' => 3]);
    }
};
