<?php

declare(strict_types=1);

namespace Tests\Unit\Inventory;

use App\Models\Branch;
use App\Modules\Inventory\Support\DocumentNumber;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PDOException;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class DocumentNumberTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    public function test_next_returns_first_then_increments_past_existing_rows(): void
    {
        $source = $this->branch('Source Branch');
        $destination = $this->branch('Destination Branch');
        $today = now()->format('Ymd');

        $this->insertTransfer("TRF-{$today}-0001", $source, $destination);

        $this->assertSame(
            "TRF-{$today}-0002",
            DocumentNumber::next('stock_transfers', 'transfer_number', 'TRF')
        );

        $this->insertTransfer("TRF-{$today}-0002", $source, $destination);

        $this->assertSame(
            "TRF-{$today}-0003",
            DocumentNumber::next('stock_transfers', 'transfer_number', 'TRF')
        );
    }

    public function test_next_inside_transaction_exercises_the_lock_path(): void
    {
        $source = $this->branch('Source Branch');
        $destination = $this->branch('Destination Branch');
        $today = now()->format('Ymd');

        $this->insertTransfer("TRF-{$today}-0001", $source, $destination);

        $candidate = DB::transaction(
            fn (): string => DocumentNumber::next('stock_transfers', 'transfer_number', 'TRF')
        );

        $this->assertSame("TRF-{$today}-0002", $candidate);
    }

    public function test_transaction_with_retry_succeeds_after_two_collisions(): void
    {
        $attempts = 0;

        $result = DocumentNumber::transactionWithRetry(function () use (&$attempts): string {
            $attempts++;

            if ($attempts < 3) {
                throw $this->transferCollision();
            }

            return 'sentinel';
        });

        $this->assertSame('sentinel', $result);
        $this->assertSame(3, $attempts);
    }

    public function test_transaction_with_retry_is_bounded_and_rethrows(): void
    {
        $attempts = 0;

        try {
            DocumentNumber::transactionWithRetry(function () use (&$attempts): string {
                $attempts++;

                throw $this->transferCollision();
            });
            $this->fail('Expected the document-number collision to propagate after bounded retries.');
        } catch (UniqueConstraintViolationException $error) {
            $this->assertSame(3, $attempts);
            $this->assertStringContainsString('stock_transfers', $error->getMessage());
        }
    }

    public function test_transaction_with_retry_does_not_retry_unrelated_failures(): void
    {
        $attempts = 0;

        try {
            DocumentNumber::transactionWithRetry(function () use (&$attempts): string {
                $attempts++;

                throw ValidationException::withMessages([
                    'branch_id' => ['Tidak ada bahan yang cocok.'],
                ]);
            });
            $this->fail('Expected the validation failure to propagate without retry.');
        } catch (ValidationException $error) {
            $this->assertSame(1, $attempts);
            $this->assertSame(['branch_id' => ['Tidak ada bahan yang cocok.']], $error->errors());
        }
    }

    private function transferCollision(): UniqueConstraintViolationException
    {
        $today = now()->format('Ymd');

        return new UniqueConstraintViolationException(
            'pgsql',
            'insert into "stock_transfers" ("transfer_number") values (?)',
            ["TRF-{$today}-0001"],
            new PDOException(
                'SQLSTATE[23505]: Unique violation: 7 ERROR: duplicate key value violates unique constraint "stock_transfers_transfer_number_unique" DETAIL: Key (transfer_number)=('."TRF-{$today}-0001".') already exists.',
                23505
            )
        );
    }

    private function insertTransfer(string $number, Branch $source, Branch $destination): void
    {
        DB::table('stock_transfers')->insert([
            'id' => (string) Str::uuid(),
            'transfer_number' => $number,
            'source_branch_id' => $source->id,
            'destination_branch_id' => $destination->id,
            'status' => 'in_transit',
            'sent_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
