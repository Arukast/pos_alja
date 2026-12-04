<?php

declare(strict_types=1);

namespace Database\Seeders;

/**
 * Side-effect-free catalog data shared by the demo seeders.
 */
final class PrintShopCatalog
{
    /**
     * Finished goods that ship without artwork, so production never waits on design.
     *
     * @var list<string>
     */
    public const NO_DESIGN_PRODUCTS = [
        'NOTA Buku',
        'Map Folder',
        'Stempel Kayu',
        'Stempel Flash',
        'Display Rack',
    ];

    /**
     * @param  array{name: string}  $product
     */
    public static function productRequiresDesign(array $product): bool
    {
        return ! in_array($product['name'], self::NO_DESIGN_PRODUCTS, true);
    }

    /**
     * @return array<string, array{name: string, calculation_archetype: string}>
     */
    public static function categories(): array
    {
        return [
            'Merchandise' => ['name' => 'Merchandise', 'calculation_archetype' => 'per_piece', 'description' => 'Produk jadi seperti kaos, tote bag, tumbler, dan mug yang siap dijual.'],
            'Jasa Desain' => ['name' => 'Jasa Desain', 'calculation_archetype' => 'per_piece', 'description' => 'Layanan desain logo, brosur, dan spanduk tanpa produksi cetak.'],
            'Display' => ['name' => 'Display', 'calculation_archetype' => 'per_piece', 'description' => 'Media promosi berdiri seperti X-Banner, roll up, dan display rack.'],
            'Print Kertas' => ['name' => 'Print Kertas', 'calculation_archetype' => 'per_piece', 'description' => 'Cetak dokumen, brosur, flyer, poster, stiker, dan kartu pos di atas kertas.'],
            'Large Format' => ['name' => 'Large Format', 'calculation_archetype' => 'surface_area', 'description' => 'Cetak spanduk, baliho, dan backdrop berukuran besar dengan harga per m2.'],
            'ID Card' => ['name' => 'ID Card', 'calculation_archetype' => 'per_piece', 'description' => 'Cetak ID card PVC, termasuk opsi lanyard dan laminasi.'],
            'Stempel' => ['name' => 'Stempel', 'calculation_archetype' => 'per_piece', 'description' => 'Stempel kayu dan flash untuk kebutuhan administrasi.'],
            'Kartu Nama' => ['name' => 'Kartu Nama', 'calculation_archetype' => 'per_piece', 'description' => 'Cetak kartu nama berbagai ukuran dan bahan.'],
            'Produk Jadi' => ['name' => 'Produk Jadi', 'calculation_archetype' => 'per_piece', 'description' => 'Produk selesai seperti nota buku, map folder, dan papan tanda.'],
            'Nota' => ['name' => 'Nota', 'calculation_archetype' => 'per_piece', 'description' => 'Cetak nota 1, 2, dan 3 ply untuk usaha.'],
            'DTF Large Format' => ['name' => 'DTF Large Format', 'calculation_archetype' => 'surface_area', 'description' => 'Cetak dan transfer DTF untuk kaos dan media tekstil.'],
        ];
    }

    /**
     * @return list<array{name: string, category: string, selling_unit: string, price: string, cost: string, requires_material: bool, uses_attributes: bool, materials: list<string>}>
     */
    public static function products(): array
    {
        return [
            ['name' => 'Jasa Desain Logo', 'category' => 'Jasa Desain', 'selling_unit' => 'pcs', 'price' => '150000.00', 'cost' => '25000.00', 'requires_material' => false, 'uses_attributes' => false, 'materials' => []],
            ['name' => 'Jasa Desain Brosur', 'category' => 'Jasa Desain', 'selling_unit' => 'pcs', 'price' => '350000.00', 'cost' => '60000.00', 'requires_material' => false, 'uses_attributes' => false, 'materials' => []],
            ['name' => 'Jasa Desain Spanduk', 'category' => 'Jasa Desain', 'selling_unit' => 'pcs', 'price' => '200000.00', 'cost' => '40000.00', 'requires_material' => false, 'uses_attributes' => false, 'materials' => []],
            ['name' => 'Print HVS A4 Hitam Putih', 'category' => 'Print Kertas', 'selling_unit' => 'lembar', 'price' => '2000.00', 'cost' => '600.00', 'requires_material' => true, 'uses_attributes' => true, 'materials' => ['HVS 80g A4']],
            ['name' => 'Print HVS A4 Full Colour', 'category' => 'Print Kertas', 'selling_unit' => 'lembar', 'price' => '5000.00', 'cost' => '1800.00', 'requires_material' => true, 'uses_attributes' => true, 'materials' => ['HVS 80g A4']],
            ['name' => 'Brosur A5 Full Colour', 'category' => 'Print Kertas', 'selling_unit' => 'pcs', 'price' => '3500.00', 'cost' => '1200.00', 'requires_material' => true, 'uses_attributes' => true, 'materials' => ['Art Paper 150g A4']],
            ['name' => 'Brosur A4 Full Colour', 'category' => 'Print Kertas', 'selling_unit' => 'pcs', 'price' => '6000.00', 'cost' => '2200.00', 'requires_material' => true, 'uses_attributes' => true, 'materials' => ['Art Paper 150g A4']],
            ['name' => 'Flyer A5', 'category' => 'Print Kertas', 'selling_unit' => 'pcs', 'price' => '2500.00', 'cost' => '900.00', 'requires_material' => true, 'uses_attributes' => true, 'materials' => ['Art Paper 150g A4']],
            ['name' => 'Poster A3', 'category' => 'Print Kertas', 'selling_unit' => 'lembar', 'price' => '12000.00', 'cost' => '4500.00', 'requires_material' => true, 'uses_attributes' => true, 'materials' => ['Art Paper 260g A3+']],
            ['name' => 'Stiker A4', 'category' => 'Print Kertas', 'selling_unit' => 'lembar', 'price' => '10000.00', 'cost' => '3500.00', 'requires_material' => true, 'uses_attributes' => true, 'materials' => ['Stiker Chromo 80g']],
            ['name' => 'Kartu Pos A6', 'category' => 'Print Kertas', 'selling_unit' => 'pcs', 'price' => '8000.00', 'cost' => '3000.00', 'requires_material' => true, 'uses_attributes' => true, 'materials' => ['Art Paper 260g A3+']],
            ['name' => 'Spanduk Flexi China 280g', 'category' => 'Large Format', 'selling_unit' => 'm2', 'price' => '25000.00', 'cost' => '12000.00', 'requires_material' => true, 'uses_attributes' => true, 'materials' => ['Flexi China 280g']],
            ['name' => 'Spanduk Flexi Korea 440g', 'category' => 'Large Format', 'selling_unit' => 'm2', 'price' => '45000.00', 'cost' => '25000.00', 'requires_material' => true, 'uses_attributes' => true, 'materials' => ['Flexi Korea 440g']],
            ['name' => 'Baliho Vinyl', 'category' => 'Large Format', 'selling_unit' => 'm2', 'price' => '50000.00', 'cost' => '28000.00', 'requires_material' => true, 'uses_attributes' => true, 'materials' => ['Vinyl 440g']],
            ['name' => 'Backdrop Spandex', 'category' => 'Large Format', 'selling_unit' => 'm2', 'price' => '65000.00', 'cost' => '38000.00', 'requires_material' => true, 'uses_attributes' => true, 'materials' => ['Spandex 260g']],
            ['name' => 'ID Card PVC Full Colour', 'category' => 'ID Card', 'selling_unit' => 'pcs', 'price' => '10000.00', 'cost' => '3500.00', 'requires_material' => true, 'uses_attributes' => true, 'materials' => ['PVC ID Card']],
            ['name' => 'ID Card + Lanyard', 'category' => 'ID Card', 'selling_unit' => 'pcs', 'price' => '18000.00', 'cost' => '8000.00', 'requires_material' => true, 'uses_attributes' => true, 'materials' => ['PVC ID Card']],
            ['name' => 'Stempel Kayu', 'category' => 'Stempel', 'selling_unit' => 'pcs', 'price' => '45000.00', 'cost' => '20000.00', 'requires_material' => false, 'uses_attributes' => false, 'materials' => []],
            ['name' => 'Stempel Flash', 'category' => 'Stempel', 'selling_unit' => 'pcs', 'price' => '85000.00', 'cost' => '45000.00', 'requires_material' => false, 'uses_attributes' => false, 'materials' => []],
            ['name' => 'Kartu Nama 4x6 Full Colour', 'category' => 'Kartu Nama', 'selling_unit' => 'pcs', 'price' => '35000.00', 'cost' => '12000.00', 'requires_material' => true, 'uses_attributes' => true, 'materials' => ['Art Paper 260g A3+']],
            ['name' => 'Kartu Nama 5x7', 'category' => 'Kartu Nama', 'selling_unit' => 'pcs', 'price' => '45000.00', 'cost' => '16000.00', 'requires_material' => true, 'uses_attributes' => true, 'materials' => ['Art Paper 260g A3+']],
            ['name' => 'Kartu Nama Premium 260g', 'category' => 'Kartu Nama', 'selling_unit' => 'pcs', 'price' => '60000.00', 'cost' => '22000.00', 'requires_material' => true, 'uses_attributes' => true, 'materials' => ['Art Paper 260g A3+']],
            ['name' => 'NOTA Buku', 'category' => 'Produk Jadi', 'selling_unit' => 'pcs', 'price' => '25000.00', 'cost' => '12000.00', 'requires_material' => true, 'uses_attributes' => false, 'materials' => ['Kertas NOTA']],
            ['name' => 'Map Folder', 'category' => 'Produk Jadi', 'selling_unit' => 'pcs', 'price' => '18000.00', 'cost' => '9000.00', 'requires_material' => true, 'uses_attributes' => false, 'materials' => ['Art Paper 260g A3+']],
            ['name' => 'Papan Tanda', 'category' => 'Produk Jadi', 'selling_unit' => 'pcs', 'price' => '95000.00', 'cost' => '55000.00', 'requires_material' => true, 'uses_attributes' => true, 'materials' => ['Vinyl 440g']],
            ['name' => 'NOTA 1 Ply', 'category' => 'Nota', 'selling_unit' => 'pcs', 'price' => '5000.00', 'cost' => '1800.00', 'requires_material' => true, 'uses_attributes' => false, 'materials' => ['Kertas NOTA']],
            ['name' => 'NOTA 2 Ply', 'category' => 'Nota', 'selling_unit' => 'pcs', 'price' => '8000.00', 'cost' => '3000.00', 'requires_material' => true, 'uses_attributes' => false, 'materials' => ['Kertas NOTA']],
            ['name' => 'NOTA 3 Ply', 'category' => 'Nota', 'selling_unit' => 'pcs', 'price' => '11000.00', 'cost' => '4200.00', 'requires_material' => true, 'uses_attributes' => false, 'materials' => ['Kertas NOTA']],
            ['name' => 'DTF Print 60cm', 'category' => 'DTF Large Format', 'selling_unit' => 'm2', 'price' => '65000.00', 'cost' => '35000.00', 'requires_material' => true, 'uses_attributes' => false, 'materials' => ['DTF Film 60cm', 'Tinta DTF']],
            ['name' => 'DTF Transfer Sheet', 'category' => 'DTF Large Format', 'selling_unit' => 'm2', 'price' => '75000.00', 'cost' => '40000.00', 'requires_material' => true, 'uses_attributes' => false, 'materials' => ['DTF Film 60cm', 'Tinta DTF']],
            ['name' => 'Kaos DTF', 'category' => 'Merchandise', 'selling_unit' => 'pcs', 'price' => '85000.00', 'cost' => '50000.00', 'requires_material' => false, 'uses_attributes' => false, 'materials' => []],
            ['name' => 'Tote Bag', 'category' => 'Merchandise', 'selling_unit' => 'pcs', 'price' => '55000.00', 'cost' => '30000.00', 'requires_material' => false, 'uses_attributes' => false, 'materials' => []],
            ['name' => 'Tumbler Custom', 'category' => 'Merchandise', 'selling_unit' => 'pcs', 'price' => '95000.00', 'cost' => '55000.00', 'requires_material' => false, 'uses_attributes' => false, 'materials' => []],
            ['name' => 'Mug Custom', 'category' => 'Merchandise', 'selling_unit' => 'pcs', 'price' => '45000.00', 'cost' => '25000.00', 'requires_material' => false, 'uses_attributes' => false, 'materials' => []],
            ['name' => 'X-Banner', 'category' => 'Display', 'selling_unit' => 'pcs', 'price' => '175000.00', 'cost' => '110000.00', 'requires_material' => true, 'uses_attributes' => true, 'materials' => ['Flexi China 280g']],
            ['name' => 'Roll Up Banner', 'category' => 'Display', 'selling_unit' => 'pcs', 'price' => '275000.00', 'cost' => '180000.00', 'requires_material' => true, 'uses_attributes' => true, 'materials' => ['Flexi Korea 440g']],
            ['name' => 'Display Rack', 'category' => 'Display', 'selling_unit' => 'pcs', 'price' => '350000.00', 'cost' => '220000.00', 'requires_material' => false, 'uses_attributes' => false, 'materials' => []],
        ];
    }

    /**
     * @return list<array{name: string, category: string, type: string, dimensions: string, unit: string, cost: string, price: string, current_stock: int, min_stock: int}>
     */
    public static function materials(): array
    {
        return [
            ['name' => 'Flexi China 280g', 'category' => 'Large Format', 'type' => 'Outdoor', 'dimensions' => '3.2m', 'unit' => 'm2', 'cost' => '8000.00', 'price' => '15000.00', 'current_stock' => 5000, 'min_stock' => 50],
            ['name' => 'Flexi Korea 440g', 'category' => 'Large Format', 'type' => 'Outdoor', 'dimensions' => '3.2m', 'unit' => 'm2', 'cost' => '15000.00', 'price' => '30000.00', 'current_stock' => 3000, 'min_stock' => 30],
            ['name' => 'Vinyl 440g', 'category' => 'Large Format', 'type' => 'Outdoor', 'dimensions' => '1.52m', 'unit' => 'm2', 'cost' => '18000.00', 'price' => '32000.00', 'current_stock' => 1200, 'min_stock' => 120],
            ['name' => 'Spandex 260g', 'category' => 'Large Format', 'type' => 'Fabric', 'dimensions' => '3.2m', 'unit' => 'm2', 'cost' => '22000.00', 'price' => '40000.00', 'current_stock' => 400, 'min_stock' => 40],
            ['name' => 'Art Paper 260g A3+', 'category' => 'Print Kertas', 'type' => 'Kertas', 'dimensions' => '32x48cm', 'unit' => 'lembar', 'cost' => '1200.00', 'price' => '3500.00', 'current_stock' => 10000, 'min_stock' => 1000],
            ['name' => 'Art Paper 150g A4', 'category' => 'Print Kertas', 'type' => 'Kertas', 'dimensions' => '21x29.7cm', 'unit' => 'lembar', 'cost' => '600.00', 'price' => '1800.00', 'current_stock' => 20000, 'min_stock' => 2000],
            ['name' => 'HVS 80g A4', 'category' => 'Print Kertas', 'type' => 'Kertas', 'dimensions' => '21x29.7cm', 'unit' => 'lembar', 'cost' => '150.00', 'price' => '500.00', 'current_stock' => 50000, 'min_stock' => 5000],
            ['name' => 'HVS 70g A4', 'category' => 'Print Kertas', 'type' => 'Kertas', 'dimensions' => '21x29.7cm', 'unit' => 'lembar', 'cost' => '120.00', 'price' => '400.00', 'current_stock' => 50000, 'min_stock' => 5000],
            ['name' => 'Stiker Chromo 80g', 'category' => 'Print Kertas', 'type' => 'Stiker', 'dimensions' => '21x29.7cm', 'unit' => 'lembar', 'cost' => '900.00', 'price' => '2500.00', 'current_stock' => 8000, 'min_stock' => 800],
            ['name' => 'DTF Film 60cm', 'category' => 'DTF Large Format', 'type' => 'Film', 'dimensions' => '60cm', 'unit' => 'm2', 'cost' => '25000.00', 'price' => '45000.00', 'current_stock' => 2000, 'min_stock' => 200],
            ['name' => 'PVC ID Card', 'category' => 'ID Card', 'type' => 'PVC', 'dimensions' => '85.6x54mm', 'unit' => 'lembar', 'cost' => '2000.00', 'price' => '5000.00', 'current_stock' => 6000, 'min_stock' => 600],
            ['name' => 'Kertas NOTA', 'category' => 'Nota', 'type' => 'Kertas', 'dimensions' => '21x33cm', 'unit' => 'lembar', 'cost' => '300.00', 'price' => '900.00', 'current_stock' => 15000, 'min_stock' => 1500],
            ['name' => 'Tinta DTF', 'category' => 'DTF Large Format', 'type' => 'Tinta', 'dimensions' => '1 liter', 'unit' => 'liter', 'cost' => '350000.00', 'price' => '600000.00', 'current_stock' => 120, 'min_stock' => 12],
            ['name' => 'Tinta Solvent', 'category' => 'Large Format', 'type' => 'Tinta', 'dimensions' => '1 liter', 'unit' => 'liter', 'cost' => '280000.00', 'price' => '500000.00', 'current_stock' => 100, 'min_stock' => 10],
            ['name' => 'Laminating Cair', 'category' => 'Print Kertas', 'type' => 'Finishing', 'dimensions' => '1 liter', 'unit' => 'liter', 'cost' => '45000.00', 'price' => '90000.00', 'current_stock' => 60, 'min_stock' => 6],
        ];
    }

    /**
     * @return list<array{name: string, type: string, price: string, cost: string, material: ?string, pricing_unit: string, material_usage_per_unit: ?string}>
     */
    public static function attributes(): array
    {
        return [
            ['name' => 'Laminating Glossy', 'type' => 'finishing', 'price' => '3000.00', 'cost' => '1500.00', 'material' => 'Laminating Cair', 'pricing_unit' => 'per_m2', 'material_usage_per_unit' => '0.0200'],
            ['name' => 'Laminating Doff', 'type' => 'finishing', 'price' => '3500.00', 'cost' => '1800.00', 'material' => null, 'pricing_unit' => 'per_m2', 'material_usage_per_unit' => null],
            ['name' => 'Laminating UV', 'type' => 'finishing', 'price' => '6000.00', 'cost' => '3000.00', 'material' => null, 'pricing_unit' => 'per_m2', 'material_usage_per_unit' => null],
            ['name' => 'Mata Ayam (Eyelets)', 'type' => 'finishing', 'price' => '2000.00', 'cost' => '900.00', 'material' => null, 'pricing_unit' => 'per_pcs', 'material_usage_per_unit' => null],
            ['name' => 'Half Cut (Stiker)', 'type' => 'cut', 'price' => '1500.00', 'cost' => '600.00', 'material' => null, 'pricing_unit' => 'per_sheet', 'material_usage_per_unit' => null],
            ['name' => 'Die Cut (Stiker)', 'type' => 'cut', 'price' => '2500.00', 'cost' => '1000.00', 'material' => null, 'pricing_unit' => 'per_sheet', 'material_usage_per_unit' => null],
            ['name' => 'Potong A3', 'type' => 'cut', 'price' => '5000.00', 'cost' => '2000.00', 'material' => null, 'pricing_unit' => 'per_sheet', 'material_usage_per_unit' => null],
            ['name' => 'Potong A4', 'type' => 'cut', 'price' => '3000.00', 'cost' => '1200.00', 'material' => null, 'pricing_unit' => 'per_sheet', 'material_usage_per_unit' => null],
            ['name' => 'Potong Custom', 'type' => 'cut', 'price' => '4000.00', 'cost' => '1600.00', 'material' => null, 'pricing_unit' => 'per_sheet', 'material_usage_per_unit' => null],
            ['name' => 'X-Banner Stand', 'type' => 'display', 'price' => '85000.00', 'cost' => '55000.00', 'material' => null, 'pricing_unit' => 'per_pcs', 'material_usage_per_unit' => null],
            ['name' => 'Roll Up Stand', 'type' => 'display', 'price' => '150000.00', 'cost' => '100000.00', 'material' => null, 'pricing_unit' => 'per_pcs', 'material_usage_per_unit' => null],
            ['name' => 'Tripod Stand', 'type' => 'display', 'price' => '175000.00', 'cost' => '120000.00', 'material' => null, 'pricing_unit' => 'per_pcs', 'material_usage_per_unit' => null],
            ['name' => 'Lipat', 'type' => 'finishing', 'price' => '500.00', 'cost' => '200.00', 'material' => null, 'pricing_unit' => 'per_pcs', 'material_usage_per_unit' => null],
            ['name' => 'Selongsong', 'type' => 'finishing', 'price' => '5000.00', 'cost' => '2000.00', 'material' => null, 'pricing_unit' => 'per_pcs', 'material_usage_per_unit' => null],
        ];
    }

    /**
     * Compatible attributes keyed by product name. A value of [] means the product
     * does not use attributes at all. Overrides are keyed by attribute name.
     *
     * @return array<string, array<string, array{pricing_unit?: string, material_usage_per_unit?: string}>>
     */
    public static function productAttributes(): array
    {
        $glossy = static fn (string $unit, string $usage): array => [
            'pricing_unit' => $unit,
            'material_usage_per_unit' => $usage,
        ];
        $cut = static fn (string $unit): array => ['pricing_unit' => $unit];
        $lamination = static fn (string $unit): array => ['pricing_unit' => $unit];
        $largeFormat = [
            'Mata Ayam (Eyelets)' => [],
            'Selongsong' => ['pricing_unit' => 'per_pcs'],
            'Laminating Glossy' => $glossy('per_m2', '0.0200'),
            'Laminating Doff' => $lamination('per_m2'),
            'Laminating UV' => $lamination('per_m2'),
            'Potong Custom' => $cut('per_pcs'),
        ];
        $cards = [
            'Laminating Glossy' => $glossy('per_pcs', '0.0005'),
            'Laminating Doff' => $lamination('per_pcs'),
            'Laminating UV' => $lamination('per_pcs'),
            'Potong Custom' => $cut('per_pcs'),
        ];

        $mapping = [];
        foreach (self::products() as $product) {
            $mapping[$product['name']] = [];
        }

        foreach (['Jasa Desain Logo', 'Jasa Desain Brosur', 'Jasa Desain Spanduk'] as $name) {
            $mapping[$name] = [];
        }

        foreach (['Print HVS A4 Hitam Putih', 'Print HVS A4 Full Colour'] as $name) {
            $mapping[$name] = [
                'Lipat' => [],
                'Laminating Glossy' => $glossy('per_sheet', '0.0012'),
                'Laminating Doff' => $lamination('per_sheet'),
            ];
        }

        $mapping['Brosur A5 Full Colour'] = [
            'Potong Custom' => $cut('per_pcs'),
            'Lipat' => [],
            'Laminating Glossy' => $glossy('per_pcs', '0.0006'),
            'Laminating Doff' => $lamination('per_pcs'),
            'Laminating UV' => $lamination('per_pcs'),
        ];
        $mapping['Brosur A4 Full Colour'] = [
            'Potong Custom' => $cut('per_pcs'),
            'Lipat' => [],
            'Laminating Glossy' => $glossy('per_pcs', '0.0012'),
            'Laminating Doff' => $lamination('per_pcs'),
            'Laminating UV' => $lamination('per_pcs'),
        ];
        $mapping['Flyer A5'] = [
            'Potong Custom' => $cut('per_pcs'),
            'Laminating Glossy' => $glossy('per_pcs', '0.0006'),
            'Laminating Doff' => $lamination('per_pcs'),
        ];
        $mapping['Poster A3'] = [
            'Potong Custom' => $cut('per_sheet'),
            'Laminating Glossy' => $glossy('per_sheet', '0.0025'),
            'Laminating Doff' => $lamination('per_sheet'),
            'Laminating UV' => $lamination('per_sheet'),
        ];
        $mapping['Stiker A4'] = [
            'Half Cut (Stiker)' => [],
            'Die Cut (Stiker)' => [],
            'Laminating Glossy' => $glossy('per_sheet', '0.0012'),
            'Laminating Doff' => $lamination('per_sheet'),
        ];
        $mapping['Kartu Pos A6'] = [
            'Potong Custom' => $cut('per_pcs'),
            'Laminating Glossy' => $glossy('per_pcs', '0.0003'),
            'Laminating Doff' => $lamination('per_pcs'),
        ];

        foreach (['Spanduk Flexi China 280g', 'Spanduk Flexi Korea 440g', 'Baliho Vinyl'] as $name) {
            $mapping[$name] = $largeFormat;
        }
        $mapping['Backdrop Spandex'] = [
            'Mata Ayam (Eyelets)' => [],
            'Selongsong' => ['pricing_unit' => 'per_pcs'],
            'Potong Custom' => $cut('per_pcs'),
        ];

        foreach (['ID Card PVC Full Colour', 'ID Card + Lanyard', 'Kartu Nama 4x6 Full Colour', 'Kartu Nama 5x7', 'Kartu Nama Premium 260g'] as $name) {
            $mapping[$name] = $cards;
        }

        $mapping['Papan Tanda'] = [
            'Mata Ayam (Eyelets)' => [],
            'Potong Custom' => $cut('per_pcs'),
        ];
        $mapping['X-Banner'] = ['X-Banner Stand' => ['pricing_unit' => 'per_pcs']];
        $mapping['Roll Up Banner'] = ['Roll Up Stand' => ['pricing_unit' => 'per_pcs']];

        return $mapping;
    }

    /**
     * Product material yields keyed by product name and material name.
     *
     * @return array<string, array<string, string>>
     */
    public static function materialYields(): array
    {
        return [
            'Brosur A5 Full Colour' => ['Art Paper 150g A4' => '2.0000'],
            'Flyer A5' => ['Art Paper 150g A4' => '2.0000'],
        ];
    }

    /**
     * @return list<array{product: string, min_qty: int, discount_percent: int}>
     */
    public static function quantityDiscounts(): array
    {
        return [
            ['product' => 'Kartu Nama 4x6 Full Colour', 'min_qty' => 100, 'discount_percent' => 5],
            ['product' => 'Kartu Nama 4x6 Full Colour', 'min_qty' => 500, 'discount_percent' => 10],
            ['product' => 'Kartu Nama 4x6 Full Colour', 'min_qty' => 1000, 'discount_percent' => 15],
            ['product' => 'Brosur A5 Full Colour', 'min_qty' => 100, 'discount_percent' => 5],
            ['product' => 'Brosur A5 Full Colour', 'min_qty' => 500, 'discount_percent' => 10],
        ];
    }

    /**
     * @return list<array{name: string, phone: string, address: string, email: string, type: string, institution: string, institutions: list<string>}>
     */
    public static function customers(): array
    {
        return [
            ['name' => 'PT Nusantara Jaya', 'phone' => '02155512345', 'address' => 'Jl. Sudirman No. 88, Jakarta Selatan', 'email' => 'procurement@nusantarajaya.co.id', 'type' => 'Reseller', 'institution' => 'Bisnis/Perusahaan', 'institutions' => ['Bisnis/Perusahaan']],
            ['name' => 'Sekolah Cendekia', 'phone' => '02255523456', 'address' => 'Jl. Dago No. 45, Bandung', 'email' => 'admin@sekolahcendekia.sch.id', 'type' => 'Reguler', 'institution' => 'Sekolah', 'institutions' => ['Sekolah']],
            ['name' => 'CV Mandiri Sejahtera', 'phone' => '03155534567', 'address' => 'Jl. Tunjungan No. 12, Surabaya', 'email' => 'admin@mandirisejahtera.co.id', 'type' => 'Reseller', 'institution' => 'Bisnis/Perusahaan', 'institutions' => ['Bisnis/Perusahaan']],
            ['name' => 'Universitas Bangsa', 'phone' => '02455545678', 'address' => 'Jl. Pahlawan No. 7, Semarang', 'email' => 'humas@universitasbangsa.ac.id', 'type' => 'Reguler', 'institution' => 'Universitas', 'institutions' => ['Universitas']],
            ['name' => 'Kantor Kelurahan Cibadak', 'phone' => '02155556789', 'address' => 'Jl. Cibadak No. 21, Jakarta Barat', 'email' => 'sekretariat@cibadak.go.id', 'type' => 'Reguler', 'institution' => 'Pemerintahan', 'institutions' => ['Pemerintahan']],
            ['name' => 'Yayasan Rahmat Ilmu', 'phone' => '02255567890', 'address' => 'Jl. Cimpago No. 33, Bandung', 'email' => 'yayasan@rahmatilmu.or.id', 'type' => 'Reguler', 'institution' => 'Organisasi/Yayasan', 'institutions' => ['Organisasi/Yayasan']],
            ['name' => 'Rizky Pratama', 'phone' => '081355512345', 'address' => 'Jl. Melati No. 8, Depok', 'email' => 'rizky.pratama@gmail.com', 'type' => 'Reguler', 'institution' => 'Masyarakat/Retail', 'institutions' => ['Masyarakat/Retail']],
            ['name' => 'Dewi Anggraini', 'phone' => '081355523456', 'address' => 'Perumahan Griya Asri Blok C2, Bekasi', 'email' => 'dewi.anggraini@gmail.com', 'type' => 'Reguler', 'institution' => 'Masyarakat/Retail', 'institutions' => ['Masyarakat/Retail']],
            ['name' => 'Bambang Susilo', 'phone' => '081355534567', 'address' => 'Jl. Kenanga No. 15, Tangerang', 'email' => 'bambang.susilo@gmail.com', 'type' => 'Reguler', 'institution' => 'Masyarakat/Retail', 'institutions' => ['Masyarakat/Retail']],
            ['name' => 'Siti Nurhaliza', 'phone' => '081355545678', 'address' => 'Jl. Mawar No. 27, Bogor', 'email' => 'siti.nurhaliza@gmail.com', 'type' => 'Reguler', 'institution' => 'Masyarakat/Retail', 'institutions' => ['Masyarakat/Retail']],
        ];
    }

    /**
     * @return array<string, array{name: string, address: string, phone: string, reseller_discount_percent: string}>
     */
    public static function branches(): array
    {
        return [
            'JKT' => ['name' => 'Main Branch (Jakarta)', 'address' => 'Kp. Sawah Menes, Jakarta Barat', 'phone' => '087871577167', 'reseller_discount_percent' => '10.00'],
            'BDG' => ['name' => 'Bandung Branch', 'address' => 'Jl. Dago No. 10, Bandung', 'phone' => '087871577168', 'reseller_discount_percent' => '10.00'],
            'SUB' => ['name' => 'Surabaya Branch', 'address' => 'Jl. Tunjungan No. 5, Surabaya', 'phone' => '087871577169', 'reseller_discount_percent' => '10.00'],
        ];
    }

    /**
     * @return list<array{name: string, email: string, username: string, role: string, branch_code: ?string}>
     */
    public static function users(): array
    {
        return [
            ['name' => 'Bambang Setiawan', 'email' => 'owner@alja.com', 'username' => 'owner.alja', 'role' => 'owner', 'branch_code' => null],
            ['name' => 'Rangga Prasetyo', 'email' => 'manager@alja.com', 'username' => 'manager.alja', 'role' => 'manager', 'branch_code' => 'JKT'],
            ['name' => 'Siti Rahayu', 'email' => 'cashier@alja.com', 'username' => 'cashier.alja', 'role' => 'cashier', 'branch_code' => 'JKT'],
            ['name' => 'Ayu Lestari', 'email' => 'designer@alja.com', 'username' => 'designer.alja', 'role' => 'designer', 'branch_code' => 'JKT'],
            ['name' => 'Dedi Kurniawan', 'email' => 'production@alja.com', 'username' => 'production.alja', 'role' => 'production', 'branch_code' => 'JKT'],
        ];
    }

    /**
     * @return list<string>
     */
    public static function staffNames(): array
    {
        return [
            'Ahmad Fauzi',
            'Nur Aini',
            'Rizky Ramadhan',
            'Dewi Sartika',
            'Fajar Nugroho',
            'Intan Permata',
            'Yusuf Maulana',
            'Lina Marlina',
            'Agus Setiawan',
            'Maya Sari',
            'Rendi Saputra',
            'Wulan Anggraini',
            'Budi Prakoso',
            'Salsa Putri',
            'Hendra Gunawan',
        ];
    }
}
