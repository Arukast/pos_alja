<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Seeded names whose commercial basis is fixed; everything else is inferred.
     *
     * @var array<string, string>
     */
    private const KNOWN_UNITS = [
        'Laminating Glossy' => 'per_m2',
        'Laminating Doff' => 'per_m2',
        'Laminating UV' => 'per_m2',
        'Mata Ayam (Eyelets)' => 'per_pcs',
        'X-Banner Stand' => 'per_pcs',
        'Roll Up Stand' => 'per_pcs',
        'Tripod Stand' => 'per_pcs',
        'Lipat' => 'per_pcs',
        'Selongsong' => 'per_pcs',
        'Half Cut (Stiker)' => 'per_sheet',
        'Die Cut (Stiker)' => 'per_sheet',
        'Potong A3' => 'per_sheet',
        'Potong A4' => 'per_sheet',
        'Potong Custom' => 'per_sheet',
    ];

    public function up(): void
    {
        Schema::table('attributes', function (Blueprint $table): void {
            $table->string('pricing_unit', 20)->default('per_pcs');
            $table->decimal('material_usage_per_unit', 12, 4)->nullable();
        });

        Schema::table('attribute_product', function (Blueprint $table): void {
            $table->string('pricing_unit', 20)->nullable();
            $table->decimal('material_usage_per_unit', 12, 4)->nullable();
        });

        DB::transaction(function (): void {
            $this->backfillPricingUnits();
            $this->backfillLaminatingUsage();
        });
    }

    public function down(): void
    {
        Schema::table('attribute_product', function (Blueprint $table): void {
            $table->dropColumn(['pricing_unit', 'material_usage_per_unit']);
        });

        Schema::table('attributes', function (Blueprint $table): void {
            $table->dropColumn(['pricing_unit', 'material_usage_per_unit']);
        });
    }

    private function backfillPricingUnits(): void
    {
        foreach (DB::table('attributes')->get(['id', 'branch_id', 'name']) as $attribute) {
            $known = self::KNOWN_UNITS[$attribute->name] ?? null;

            if ($known !== null) {
                DB::table('attributes')->where('id', $attribute->id)->update(['pricing_unit' => $known]);

                continue;
            }

            $links = DB::table('attribute_product')
                ->join('products', 'products.id', '=', 'attribute_product.product_id')
                ->where('attribute_product.attribute_id', $attribute->id)
                ->select('products.selling_unit', 'products.branch_id')
                ->get();

            $units = array_values($links->pluck('selling_unit')->filter()->unique()
                ->map(static fn (mixed $unit): string => (string) $unit)->all());
            $unit = $units === ['m2'] ? 'per_m2' : 'per_pcs';

            DB::table('attributes')->where('id', $attribute->id)->update(['pricing_unit' => $unit]);

            Log::error('Attribute pricing unit inferred from linked products.', [
                'attribute_id' => $attribute->id,
                'branch_id' => $attribute->branch_id ?? $links->pluck('branch_id')->filter()->first(),
                'user_id' => auth()->id(),
                'pricing_unit' => $unit,
            ]);
        }
    }

    private function backfillLaminatingUsage(): void
    {
        foreach (DB::table('attributes')->where('name', 'Laminating Glossy')
            ->get(['id', 'branch_id', 'material_id', 'pricing_unit']) as $attribute) {
            $materialName = $attribute->material_id === null
                ? null
                : DB::table('materials')->where('id', $attribute->material_id)->value('name');

            if ($attribute->pricing_unit === 'per_m2' && $materialName === 'Laminating Cair') {
                DB::table('attributes')
                    ->where('id', $attribute->id)
                    ->whereNull('material_usage_per_unit')
                    ->update(['material_usage_per_unit' => '0.0200']);

                continue;
            }

            Log::error('Laminating Glossy usage needs owner review.', [
                'attribute_id' => $attribute->id,
                'branch_id' => $attribute->branch_id,
                'user_id' => auth()->id(),
                'pricing_unit' => $attribute->pricing_unit,
            ]);
        }
    }
};
