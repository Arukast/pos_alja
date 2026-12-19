<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Modules\Catalog\Actions\CreateCategory;
use App\Modules\Catalog\Actions\UpdateCategory;
use App\Support\CatalogNameConflict;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use PDOException;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class CatalogNameConflictTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    public function test_sqlite_unique_index_violation_becomes_a_name_validation_error(): void
    {
        $exception = $this->queryException(
            'SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: products.branch_id, products.name',
            23000
        );

        try {
            CatalogNameConflict::rethrow($exception);
            $this->fail('Expected the unique violation to become a validation error.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('name', $error->errors());
            $this->assertMatchesRegularExpression('/sudah digunakan/i', $error->errors()['name'][0]);
        }
    }

    public function test_postgres_partial_index_violation_becomes_a_name_validation_error(): void
    {
        $exception = $this->queryException(
            'SQLSTATE[23505]: Unique violation: 7 ERROR: duplicate key value violates unique constraint "attributes_branch_id_name_unique"',
            23505
        );

        try {
            CatalogNameConflict::rethrow($exception);
            $this->fail('Expected the unique violation to become a validation error.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('name', $error->errors());
        }
    }

    public function test_sqlite_category_unique_violation_becomes_a_name_validation_error(): void
    {
        $exception = $this->queryException(
            'SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: product_categories.name',
            23000
        );

        try {
            CatalogNameConflict::rethrow($exception, 'name', 'Nama kategori sudah digunakan.');
            $this->fail('Expected the unique violation to become a validation error.');
        } catch (ValidationException $error) {
            $this->assertSame(['name' => ['Nama kategori sudah digunakan.']], $error->errors());
        }
    }

    public function test_postgres_category_unique_violation_becomes_a_name_validation_error(): void
    {
        $exception = $this->queryException(
            'SQLSTATE[23505]: Unique violation: 7 ERROR: duplicate key value violates unique constraint "product_categories_name_unique"',
            23505
        );

        try {
            CatalogNameConflict::rethrow($exception, 'name', 'Nama kategori sudah digunakan.');
            $this->fail('Expected the unique violation to become a validation error.');
        } catch (ValidationException $error) {
            $this->assertSame(['name' => ['Nama kategori sudah digunakan.']], $error->errors());
        }
    }

    public function test_create_category_action_maps_duplicate_name_to_validation_error(): void
    {
        $owner = $this->user('owner', null);
        ProductCategory::create(['name' => 'Duplicate Category']);

        try {
            app(CreateCategory::class)->execute(['name' => 'Duplicate Category'], $owner);
            $this->fail('Expected the duplicate name to become a validation error.');
        } catch (ValidationException $error) {
            $this->assertSame(['name' => ['Nama kategori sudah digunakan.']], $error->errors());
        }
    }

    public function test_update_category_action_maps_duplicate_name_to_validation_error(): void
    {
        $owner = $this->user('owner', null);
        $category = ProductCategory::create(['name' => 'Original Category']);
        ProductCategory::create(['name' => 'Taken Category']);

        try {
            app(UpdateCategory::class)->execute($category, ['name' => 'Taken Category'], $owner);
            $this->fail('Expected the duplicate name to become a validation error.');
        } catch (ValidationException $error) {
            $this->assertSame(['name' => ['Nama kategori sudah digunakan.']], $error->errors());
        }

        $this->assertSame('Original Category', $category->fresh()->name);
    }

    public function test_copy_conflict_is_reported_on_branch_id(): void
    {
        $exception = $this->queryException(
            'SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: products.branch_id, products.name',
            23000
        );

        try {
            CatalogNameConflict::rethrow($exception, 'branch_id');
            $this->fail('Expected the unique violation to become a validation error.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('branch_id', $error->errors());
            $this->assertArrayNotHasKey('name', $error->errors());
        }
    }

    public function test_unrelated_database_errors_are_returned_unchanged(): void
    {
        $exception = $this->queryException(
            'SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: product_quantity_discounts.product_id, product_quantity_discounts.min_qty',
            23000
        );

        try {
            CatalogNameConflict::rethrow($exception);
            $this->fail('Expected the original database error to be rethrown.');
        } catch (QueryException $error) {
            $this->assertSame($exception, $error);
        }
    }

    public function test_a_real_unique_index_violation_is_converted_to_a_validation_error(): void
    {
        $branch = Branch::create(['name' => 'Conflict Branch']);
        $category = ProductCategory::create(['name' => 'Conflict Category']);
        $attributes = [
            'branch_id' => $branch->id,
            'name' => 'Duplicate Product',
            'selling_unit' => 'pcs',
            'product_category_id' => $category->id,
        ];
        Product::forceCreate($attributes);

        try {
            Product::forceCreate($attributes);
            $this->fail('Expected the partial unique index to reject the duplicate name.');
        } catch (QueryException $exception) {
            try {
                CatalogNameConflict::rethrow($exception);
                $this->fail('Expected the unique violation to become a validation error.');
            } catch (ValidationException $error) {
                $this->assertArrayHasKey('name', $error->errors());
            }
        }
    }

    private function queryException(string $message, int|string $code): QueryException
    {
        return new QueryException('sqlite', 'insert into "products"', [], new PDOException($message, (int) $code));
    }
}
