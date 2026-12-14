<?php

declare(strict_types=1);

namespace Tests\Unit;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

final class ProductCategoryNameUniqueMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_index_exists_after_normal_migrations(): void
    {
        $this->assertTrue(Schema::hasIndex('product_categories', 'product_categories_name_unique'));
    }

    public function test_duplicate_names_abort_migration_before_creating_the_unique_index(): void
    {
        $migration = $this->migration();

        Schema::table('product_categories', static function (Blueprint $table): void {
            $table->dropUnique('product_categories_name_unique');
        });
        $this->assertFalse(Schema::hasIndex('product_categories', 'product_categories_name_unique'));

        $now = now()->toDateTimeString();
        foreach (['Nota', 'NOTA'] as $name) {
            DB::table('product_categories')->insert([
                'id' => (string) Str::uuid(),
                'name' => $name,
                'description' => null,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/Duplicate product_categories names detected:/');

        $migration->up();
    }

    public function test_down_drops_the_unique_index_and_up_restores_it(): void
    {
        $migration = $this->migration();

        $migration->down();
        $this->assertFalse(Schema::hasIndex('product_categories', 'product_categories_name_unique'));

        $migration->up();
        $this->assertTrue(Schema::hasIndex('product_categories', 'product_categories_name_unique'));
    }

    private function migration(): Migration
    {
        $path = database_path('migrations/2026_12_14_000003_add_unique_name_to_product_categories_table.php');
        $this->assertFileExists($path);

        return require $path;
    }
}
