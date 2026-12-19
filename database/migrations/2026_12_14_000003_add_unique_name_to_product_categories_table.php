<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        /** @var array<string, list<string>> $groups */
        $groups = [];

        foreach (DB::table('product_categories')->select('id', 'name')->orderBy('name')->get() as $row) {
            $name = (string) $row->name;
            $groups[mb_strtolower(trim($name))][] = $name;
        }

        /** @var list<string> $duplicateNames */
        $duplicateNames = [];

        foreach ($groups as $names) {
            if (count($names) > 1) {
                $duplicateNames = [...$duplicateNames, ...$names];
            }
        }

        $duplicateNames = array_values(array_unique($duplicateNames));
        sort($duplicateNames);

        if ($duplicateNames !== []) {
            throw new RuntimeException(
                'Duplicate product_categories names detected: '.implode(', ', $duplicateNames).'. Merge them manually before applying the unique index.'
            );
        }

        Schema::table('product_categories', static function (Blueprint $table): void {
            $table->unique('name', 'product_categories_name_unique');
        });
    }

    public function down(): void
    {
        Schema::table('product_categories', static function (Blueprint $table): void {
            $table->dropUnique('product_categories_name_unique');
        });
    }
};
