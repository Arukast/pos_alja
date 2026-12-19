<?php

declare(strict_types=1);

use App\Support\CatalogBranchRepair;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @var list<array{table: string, name: string}> */
    private const INDEXES = [
        ['table' => 'products', 'name' => 'products_branch_id_name_unique'],
        ['table' => 'attributes', 'name' => 'attributes_branch_id_name_unique'],
    ];

    public function up(): void
    {
        (new CatalogBranchRepair)->assertNoProductDuplicates();

        $branchColumn = collect(Schema::getColumns('attributes'))->keyBy('name')->get('branch_id');

        // A re-run must not rebuild the table: SQLite can drop the partial predicate on the unique index.
        if ($branchColumn !== null && $branchColumn['nullable']) {
            $pivots = $this->pivotSnapshot();

            Schema::table('attributes', static function (Blueprint $table): void {
                $table->foreignUuid('branch_id')->nullable(false)->change();
            });

            $this->restorePivots($pivots);
        }

        $this->createIndexes();
    }

    public function down(): void
    {
        $pivots = $this->pivotSnapshot();

        foreach (self::INDEXES as $index) {
            DB::statement('DROP INDEX IF EXISTS '.$index['name']);
        }

        Schema::table('attributes', static function (Blueprint $table): void {
            $table->foreignUuid('branch_id')->nullable()->change();
        });

        $this->restorePivots($pivots);
    }

    /** @return list<array<string, mixed>> */
    private function pivotSnapshot(): array
    {
        return array_map(static fn (object $row): array => (array) $row, DB::table('attribute_product')->get()->all());
    }

    /** @param list<array<string, mixed>> $pivots */
    private function restorePivots(array $pivots): void
    {
        foreach (array_chunk($pivots, 500) as $chunk) {
            DB::table('attribute_product')->insertOrIgnore($chunk);
        }
    }

    private function createIndexes(): void
    {
        foreach (self::INDEXES as $index) {
            if (Schema::hasIndex($index['table'], $index['name'])) {
                continue;
            }

            DB::statement(sprintf(
                'CREATE UNIQUE INDEX %s ON %s (branch_id, name) WHERE deleted_at IS NULL',
                $index['name'],
                $index['table']
            ));
        }
    }
};
