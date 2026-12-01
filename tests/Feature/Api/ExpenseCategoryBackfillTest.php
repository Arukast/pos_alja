<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Branch;
use App\Models\Expense;
use App\Support\ExpenseCategory;
use App\Support\PaymentMethod;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class ExpenseCategoryBackfillTest extends TestCase
{
    use RefreshDatabase;

    public function test_schema_has_payment_method_and_void_columns_without_type(): void
    {
        $this->assertTrue(Schema::hasColumn('expenses', 'payment_method'));
        $this->assertTrue(Schema::hasColumn('expenses', 'voided_at'));
        $this->assertTrue(Schema::hasColumn('expenses', 'voided_by'));
        $this->assertTrue(Schema::hasColumn('expenses', 'void_reason'));
        $this->assertFalse(Schema::hasColumn('expenses', 'type'));
        $this->assertSame(['Salary', 'Supplies', 'Maintenance', 'Utilities', 'Office', 'Rent', 'Transport', 'Marketing', 'Other'], ExpenseCategory::VALUES);
        $this->assertSame('Office', ExpenseCategory::DEFAULT);
        $this->assertSame(['Cash', 'Transfer', 'QRIS'], PaymentMethod::VALUES);
    }

    public function test_migration_backfills_and_normalizes_legacy_values(): void
    {
        $branch = Branch::create(['name' => 'Branch One']);
        $migrationA = require database_path(
            'migrations/2026_12_01_000001_add_payment_method_and_drop_type_from_expenses_table.php'
        );
        $migrationB = require database_path(
            'migrations/2026_12_01_000002_add_void_columns_to_expenses_table.php'
        );
        $migrationC = require database_path(
            'migrations/2026_12_01_000003_normalize_expense_categories.php'
        );

        $migrationC->down();
        $migrationB->down();
        $migrationA->down();

        $this->assertTrue(Schema::hasColumn('expenses', 'type'));
        $this->assertFalse(Schema::hasColumn('expenses', 'payment_method'));

        // The migration normalizes NULL to Other; allow a NULL fixture only in this test.
        Schema::table('expenses', function (Blueprint $table): void {
            $table->string('category', 50)->nullable()->change();
        });

        $fixtures = [
            ['Sewa', 'Rent'],
            ['Bahan Baku', 'Supplies'],
            ['Listrik & Air', 'Utilities'],
            ['Operasional', 'Office'],
            ['Lain-lain', 'Other'],
            ['Petty Cash', 'Other'],
            ['Gaji', 'Salary'],
            ['Maintenance', 'Maintenance'],
            ['Transport', 'Transport'],
            ['Marketing', 'Marketing'],
            ['Salary', 'Salary'],
            ['Supplies', 'Supplies'],
            ['Utilities', 'Utilities'],
            ['Office', 'Office'],
            ['Rent', 'Rent'],
            ['Other', 'Other'],
            ['gaji', 'Salary'],
            [null, 'Other'],
            ['', 'Other'],
            ['Bribes', 'Other'],
        ];

        foreach ($fixtures as $index => [$original, $expected]) {
            DB::table('expenses')->insert([
                'id' => (string) Str::uuid(),
                'branch_id' => $branch->id,
                'incurred_at' => now(),
                'amount' => 1000 + $index,
                'description' => 'fixture-'.$index,
                'category' => $original,
                'type' => 'modal',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $migrationA->up();
        $migrationB->up();
        $migrationC->up();

        foreach ($fixtures as $index => [$original, $expected]) {
            $row = DB::table('expenses')->where('description', 'fixture-'.$index)->first();

            $this->assertSame($expected, $row->category);
            $this->assertSame('Cash', $row->payment_method);
            $this->assertNull($row->voided_at);
            $this->assertNull($row->voided_by);
            $this->assertNull($row->void_reason);
        }

        $this->assertFalse(Schema::hasColumn('expenses', 'type'));
    }

    public function test_category_normalization_is_idempotent(): void
    {
        $branch = Branch::create(['name' => 'Branch One']);
        $migration = require database_path(
            'migrations/2026_12_01_000003_normalize_expense_categories.php'
        );

        DB::table('expenses')->insert([
            'id' => (string) Str::uuid(),
            'branch_id' => $branch->id,
            'incurred_at' => now(),
            'amount' => 25000,
            'description' => 'Legacy Supply',
            'category' => 'Bahan Baku',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $migration->up();
        $first = DB::table('expenses')->pluck('category', 'id')->all();
        $migration->up();
        $second = DB::table('expenses')->pluck('category', 'id')->all();

        $this->assertSame(['Supplies'], array_values($first));
        $this->assertSame($first, $second);
    }

    public function test_down_restores_type_and_drops_new_columns(): void
    {
        $migrationC = require database_path(
            'migrations/2026_12_01_000003_normalize_expense_categories.php'
        );
        $migrationB = require database_path(
            'migrations/2026_12_01_000002_add_void_columns_to_expenses_table.php'
        );
        $migrationA = require database_path(
            'migrations/2026_12_01_000001_add_payment_method_and_drop_type_from_expenses_table.php'
        );

        $migrationC->down();
        $migrationB->down();
        $migrationA->down();

        $this->assertTrue(Schema::hasColumn('expenses', 'type'));
        $this->assertFalse(Schema::hasColumn('expenses', 'payment_method'));
        $this->assertFalse(Schema::hasColumn('expenses', 'voided_at'));
        $this->assertFalse(Schema::hasColumn('expenses', 'voided_by'));
        $this->assertFalse(Schema::hasColumn('expenses', 'void_reason'));

        DB::table('expenses')->insert([
            'id' => (string) Str::uuid(),
            'incurred_at' => now(),
            'amount' => 10000,
            'category' => 'Office',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame('laba', DB::table('expenses')->value('type'));
    }

    public function test_model_fillable_casts_and_not_voided_scope(): void
    {
        $expense = new Expense;

        $this->assertContains('payment_method', $expense->getFillable());
        $this->assertContains('voided_at', $expense->getFillable());
        $this->assertContains('voided_by', $expense->getFillable());
        $this->assertContains('void_reason', $expense->getFillable());
        $this->assertNotContains('type', $expense->getFillable());
        $this->assertSame('datetime', $expense->getCasts()['voided_at']);

        $active = Expense::create([
            'incurred_at' => now(),
            'amount' => 10000,
            'category' => 'Office',
        ]);
        $voided = Expense::create([
            'incurred_at' => now(),
            'amount' => 25000,
            'category' => 'Other',
        ]);
        DB::table('expenses')->where('id', $voided->id)->update(['voided_at' => now()]);

        $this->assertSame(1, Expense::query()->notVoided()->count());
        $this->assertSame(2, Expense::query()->count());
        $this->assertTrue(Expense::query()->notVoided()->whereKey($active->id)->exists());
        $this->assertFalse(Expense::query()->notVoided()->whereKey($voided->id)->exists());
    }
}
