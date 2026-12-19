<?php

declare(strict_types=1);

use App\Support\CatalogBranchRepair;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        $repair = new CatalogBranchRepair;
        $repair->assertNoProductDuplicates();
        $repair->run();
    }

    public function down(): void
    {
        // Irreversible: global ids, merged duplicates and old order JSON cannot be reconstructed.
    }
};
