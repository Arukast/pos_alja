<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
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

    public function up(): void
    {
        $legacy = DB::table('product_categories')->where('name', 'NOTA')->first();

        if ($legacy !== null) {
            $canonical = DB::table('product_categories')->where('name', 'Nota')->first();

            if ($canonical === null) {
                DB::table('product_categories')->where('id', $legacy->id)->update(['name' => 'Nota']);
            } else {
                $legacyDescription = $legacy->description;
                $canonicalDescription = $canonical->description;
                if (is_string($legacyDescription) && trim($legacyDescription) !== ''
                    && ($canonicalDescription === null || trim((string) $canonicalDescription) === '')) {
                    DB::table('product_categories')->where('id', $canonical->id)
                        ->update(['description' => $legacyDescription]);
                }

                DB::table('products')->where('product_category_id', $legacy->id)
                    ->update(['product_category_id' => $canonical->id]);
                DB::table('materials')->where('product_category_id', $legacy->id)
                    ->update(['product_category_id' => $canonical->id]);
                DB::table('product_categories')->where('id', $legacy->id)->delete();
            }
        }

        foreach (self::DESCRIPTIONS as $name => $description) {
            DB::table('product_categories')
                ->where('name', $name)
                ->where(static function (Builder $query): void {
                    $query->whereNull('description')->orWhere('description', '');
                })
                ->update(['description' => $description]);
        }
    }

    public function down(): void
    {
        // shortcut: the rename/merge is irreversible and removing descriptions would destroy owner edits; revisit only if a reversible rename is required.
    }
};
