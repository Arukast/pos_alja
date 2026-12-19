<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('products') || ! Schema::hasColumn('products', 'branch_id')) {
            return;
        }

        $foreignKey = collect(Schema::getForeignKeys('products'))
            ->first(static fn (array $foreign): bool => ($foreign['columns'] ?? null) === ['branch_id']);

        if ($foreignKey === null) {
            return;
        }

        $name = $foreignKey['name'] ?? null;

        if ($name === null || $name === '' || $name === 'products_branch_id_foreign') {
            return;
        }

        // SQLite does not preserve or enforce named foreign key constraints,
        // so there is no constraint name to repair on that driver. The
        // existing column/table migration behaviour stays as-is there.
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        $escapedName = str_replace('"', '""', (string) $name);

        DB::statement(sprintf(
            'ALTER TABLE "products" RENAME CONSTRAINT "%s" TO "products_branch_id_foreign"',
            $escapedName,
        ));
    }

    public function down(): void
    {
        // Documented no-op: this is a one-way constraint name repair. The
        // original broken name is not restored, and the foreign key
        // behaviour is unchanged by the rename.
    }
};
