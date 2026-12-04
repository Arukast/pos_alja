<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Branch;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class ProductCategoryNormalizationTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, string> */
    private const DESCRIPTIONS = [
        'Merchandise' => 'Produk jadi seperti kaos, tote bag, tumbler, dan mug yang siap dijual.',
        'Jasa Desain' => 'Layanan desain logo, brosur, dan spanduk tanpa produksi cetak.',
        'Display' => 'Media promosi berdiri seperti X-Banner, roll up, dan display rack.',
        'Print Kertas' => 'Cetak dokumen, brosur, flyer, poster, stiker, dan kartu pos di atas kertas.',
        'Large Format' => 'Cetak spanduk, baliho, dan backdrop berukuran besar dengan harga per m2.',
        'ID Card' => 'Cetak ID card PVC, termasuk opsi lanyard dan laminasi.',
        'Stempel' => 'Stempel kayu dan flash untuk kebutuhan administrasi.',
        'Kartu Nama' => 'Cetak kartu nama berbagai ukuran dan bahan.',
        'Produk Jadi' => 'Produk selesai seperti nota buku, map folder, dan papan tanda.',
        'Nota' => 'Cetak nota 1, 2, dan 3 ply untuk usaha.',
        'DTF Large Format' => 'Cetak dan transfer DTF untuk kaos dan media tekstil.',
    ];

    public function test_only_nota_is_renamed_in_place_and_keeps_product_and_material_references(): void
    {
        $ids = $this->seedCategories($this->namesWithLegacyNota());
        $legacyId = $ids['NOTA'];
        $productId = $this->product('Produk Nota', $legacyId);
        $materialId = $this->material('Bahan Nota', $legacyId);

        $this->migration()->up();

        $this->assertSame(0, DB::table('product_categories')->where('name', 'NOTA')->count());
        $this->assertSame($legacyId, $this->categoryId('Nota'));
        $this->assertSame(11, DB::table('product_categories')->count());
        $this->assertSame($legacyId, DB::table('products')->where('id', $productId)->value('product_category_id'));
        $this->assertSame($legacyId, DB::table('materials')->where('id', $materialId)->value('product_category_id'));
    }

    public function test_both_categories_merge_reassigns_references_then_deletes_nota(): void
    {
        $ids = $this->seedCategories([...$this->namesWithLegacyNota(), 'Nota']);
        $legacyId = $ids['NOTA'];
        $canonicalId = $ids['Nota'];
        $legacyProduct = $this->product('Produk Legacy', $legacyId);
        $canonicalProduct = $this->product('Produk Kanonik', $canonicalId);
        $legacyMaterial = $this->material('Bahan Legacy', $legacyId);
        $canonicalMaterial = $this->material('Bahan Kanonik', $canonicalId);

        $this->migration()->up();

        $this->assertSame(0, DB::table('product_categories')->where('name', 'NOTA')->count());
        $this->assertSame($canonicalId, $this->categoryId('Nota'));
        $this->assertSame(11, DB::table('product_categories')->count());
        $this->assertSame(2, DB::table('products')->count());
        $this->assertSame(2, DB::table('materials')->count());
        $this->assertSame($canonicalId, DB::table('products')->where('id', $legacyProduct)->value('product_category_id'));
        $this->assertSame($canonicalId, DB::table('products')->where('id', $canonicalProduct)->value('product_category_id'));
        $this->assertSame($canonicalId, DB::table('materials')->where('id', $legacyMaterial)->value('product_category_id'));
        $this->assertSame($canonicalId, DB::table('materials')->where('id', $canonicalMaterial)->value('product_category_id'));
    }

    public function test_both_categories_merge_preserves_a_legacy_description_when_canonical_is_empty(): void
    {
        $ids = $this->seedCategories([...$this->namesWithLegacyNota(), 'Nota']);
        DB::table('product_categories')->where('id', $ids['NOTA'])
            ->update(['description' => 'Deskripsi NOTA lama.']);
        DB::table('product_categories')->where('id', $ids['Nota'])
            ->update(['description' => '']);

        $this->migration()->up();

        $this->assertSame(
            'Deskripsi NOTA lama.',
            DB::table('product_categories')->where('id', $ids['Nota'])->value('description')
        );
        $this->assertSame(0, DB::table('product_categories')->where('name', 'NOTA')->count());
    }

    public function test_existing_descriptions_are_never_overwritten_and_empty_ones_are_filled(): void
    {
        $ids = $this->seedCategories($this->namesWithLegacyNota());
        DB::table('product_categories')->where('id', $ids['Merchandise'])->update(['description' => 'Deskripsi kustom pemilik.']);
        DB::table('product_categories')->where('id', $ids['NOTA'])->update(['description' => 'Deskripsi nota kustom.']);
        DB::table('product_categories')->where('id', $ids['Display'])->update(['description' => '']);

        $this->migration()->up();

        $description = static fn (string $id) => DB::table('product_categories')->where('id', $id)->value('description');
        $this->assertSame('Deskripsi kustom pemilik.', $description($ids['Merchandise']));
        $this->assertSame('Deskripsi nota kustom.', $description($ids['NOTA']));
        $this->assertSame(self::DESCRIPTIONS['Display'], $description($ids['Display']));
        $this->assertSame(self::DESCRIPTIONS['Print Kertas'], $description($ids['Print Kertas']));
    }

    public function test_all_eleven_categories_end_with_the_spec_descriptions(): void
    {
        $this->seedCategories(array_keys(self::DESCRIPTIONS));

        $this->migration()->up();

        foreach (self::DESCRIPTIONS as $name => $description) {
            $this->assertSame($description, DB::table('product_categories')->where('name', $name)->value('description'));
        }
    }

    public function test_running_the_migration_twice_is_a_no_op(): void
    {
        $ids = $this->seedCategories([...$this->namesWithLegacyNota(), 'Nota']);
        $this->product('Produk Ulang', $ids['NOTA']);
        $this->material('Bahan Ulang', $ids['NOTA']);
        $migration = $this->migration();

        $migration->up();
        $before = $this->snapshot();

        $migration->up();

        $this->assertSame($before, $this->snapshot());
        $this->assertSame(11, DB::table('product_categories')->count());
    }

    private function migration(): Migration
    {
        $path = database_path('migrations/2026_12_04_000006_normalize_product_categories.php');
        $this->assertFileExists($path);

        return require $path;
    }

    /** @return list<string> */
    private function namesWithLegacyNota(): array
    {
        return array_map(
            static fn (string $name): string => $name === 'Nota' ? 'NOTA' : $name,
            array_keys(self::DESCRIPTIONS)
        );
    }

    /**
     * @param  list<string>  $names
     * @return array<string, string>
     */
    private function seedCategories(array $names): array
    {
        $now = now()->toDateTimeString();
        $ids = [];

        foreach ($names as $name) {
            $id = (string) Str::uuid();
            DB::table('product_categories')->insert([
                'id' => $id,
                'name' => $name,
                'calculation_archetype' => 'per_piece',
                'description' => null,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $ids[$name] = $id;
        }

        return $ids;
    }

    private function categoryId(string $name): string
    {
        $id = DB::table('product_categories')->where('name', $name)->value('id');
        $this->assertIsString($id);

        return $id;
    }

    private function product(string $name, string $categoryId): string
    {
        $id = (string) Str::uuid();
        DB::table('products')->insert([
            'id' => $id,
            'branch_id' => (string) Branch::create(['name' => $name.' Cabang'])->id,
            'product_category_id' => $categoryId,
            'name' => $name,
            'selling_unit' => 'pcs',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    private function material(string $name, string $categoryId): string
    {
        $id = (string) Str::uuid();
        DB::table('materials')->insert([
            'id' => $id,
            'product_category_id' => $categoryId,
            'name' => $name,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    /** @return array<string, mixed> */
    private function snapshot(): array
    {
        $categories = DB::table('product_categories')->orderBy('id')
            ->get(['id', 'name', 'description'])
            ->map(static fn (object $row): array => [
                (string) $row->id,
                (string) $row->name,
                $row->description === null ? null : (string) $row->description,
            ])->all();

        return [
            'categories' => $categories,
            'products' => DB::table('products')->orderBy('name')->pluck('product_category_id', 'name')->all(),
            'materials' => DB::table('materials')->orderBy('name')->pluck('product_category_id', 'name')->all(),
        ];
    }
}
