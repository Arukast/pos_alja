<?php

declare(strict_types=1);

use App\Support\ExpenseCategory;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Legacy spellings, keyed case-insensitively after trimming.
     *
     * @var array<string, string>
     */
    private const LEGACY = [
        'bahan baku' => 'Supplies',
        'gaji' => 'Salary',
        'sewa' => 'Rent',
        'listrik & air' => 'Utilities',
        'maintenance' => 'Maintenance',
        'transport' => 'Transport',
        'marketing' => 'Marketing',
        'operasional' => 'Office',
        'lain-lain' => 'Other',
        'petty cash' => 'Other',
    ];

    public function up(): void
    {
        $map = self::LEGACY;

        foreach (ExpenseCategory::VALUES as $canonical) {
            $map[mb_strtolower(trim($canonical))] = $canonical;
        }

        // Normalize in PHP so no driver-specific lower() or CASE WHEN is needed.
        foreach (DB::table('expenses')->distinct()->pluck('category') as $original) {
            $canonical = $map[mb_strtolower(trim((string) $original))] ?? 'Other';
            $query = DB::table('expenses');

            if ($original === null) {
                $query->whereNull('category');
            } else {
                $query->where('category', $original);
            }

            $query->update(['category' => $canonical]);
        }
    }

    public function down(): void
    {
        // shortcut: original free-text values are unrecoverable, and a reverse map would guess; revisit only if reversible normalization is required.
    }
};
