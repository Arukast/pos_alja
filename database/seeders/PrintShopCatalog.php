<?php

declare(strict_types=1);

namespace Database\Seeders;

/**
 * Side-effect-free realistic percetakan catalog shared by the demo seeders.
 *
 * Prices are catalog (product/material) prices; authoritative quote totals
 * are always recomputed by QuotePricingService from these values.
 */
final class PrintShopCatalog
{
    /**
     * @return array<string, array{name: string, calculation_archetype: string, description: string}>
     */
    public static function categories(): array
    {
        return [
            'Large Format & Spanduk' => ['name' => 'Large Format & Spanduk', 'calculation_archetype' => 'surface_area', 'description' => 'Cetak spanduk, baliho, poster indoor, dan backdrop berukuran besar dengan harga per m2.'],
            'Print Digital A3+' => ['name' => 'Print Digital A3+', 'calculation_archetype' => 'per_piece', 'description' => 'Cetak brosur, poster, dokumen, dan kartu nama di atas kertas A3+.'],
            'Buku & Katalog' => ['name' => 'Buku & Katalog', 'calculation_archetype' => 'per_piece', 'description' => 'Company profile, buku modul, laporan, dan kalender multi-halaman.'],
            'Stiker & Cutting' => ['name' => 'Stiker & Cutting', 'calculation_archetype' => 'surface_area', 'description' => 'Stiker print & cut, stiker meter lari, dan stiker anti air.'],
            'Display & Promosi' => ['name' => 'Display & Promosi', 'calculation_archetype' => 'per_piece', 'description' => 'X-banner dan roll up banner beserta rangkanya.'],
            'DTF & Sablon Tekstil' => ['name' => 'DTF & Sablon Tekstil', 'calculation_archetype' => 'surface_area', 'description' => 'Cetak DTF meter lari dan kaos sablon DTF.'],
            'Nota & Administrasi' => ['name' => 'Nota & Administrasi', 'calculation_archetype' => 'per_piece', 'description' => 'Nota NCR multi-ply dan map folder perusahaan.'],
            'ID Card & Stempel' => ['name' => 'ID Card & Stempel', 'calculation_archetype' => 'per_piece', 'description' => 'ID card PVC dengan lanyard dan stempel flash otomatis.'],
            'Merchandise Custom' => ['name' => 'Merchandise Custom', 'calculation_archetype' => 'per_piece', 'description' => 'Merchandise custom seperti mug keramik press.'],
            'Jasa Desain & Pracetak' => ['name' => 'Jasa Desain & Pracetak', 'calculation_archetype' => 'per_piece', 'description' => 'Jasa desain logo, desain cetak, dan neon box akrilik custom.'],
        ];
    }

    /**
     * @return list<array{slug: string, name: string, sort_order: int, allow_multiple: bool, is_active: bool}>
     */
    public static function attributeTypes(): array
    {
        return [
            ['slug' => 'finishing', 'name' => 'Finishing', 'sort_order' => 1, 'allow_multiple' => true, 'is_active' => true],
            ['slug' => 'laminating', 'name' => 'Laminasi', 'sort_order' => 2, 'allow_multiple' => false, 'is_active' => true],
            ['slug' => 'cut', 'name' => 'Potong & Cutting', 'sort_order' => 3, 'allow_multiple' => false, 'is_active' => true],
            ['slug' => 'display', 'name' => 'Rangka Display', 'sort_order' => 4, 'allow_multiple' => false, 'is_active' => true],
        ];
    }

    /**
     * Compatibility shim for still-old seeders: new catalog rows carry an
     * explicit requires_design flag, defaulting to true for legacy rows.
     *
     * @param  array<string, mixed>  $product
     */
    public static function productRequiresDesign(array $product): bool
    {
        return (bool) ($product['requires_design'] ?? true);
    }

    /**
     * Normalizes a product definition, filling every Pricing-v2 field with a
     * neutral default so builders can rely on the full key set existing.
     *
     * @param  array<string, mixed>  $product
     * @return array<string, mixed>
     */
    private static function product(array $product): array
    {
        return [
            'name' => $product['name'],
            'category' => $product['category'],
            'sku_code' => $product['sku_code'],
            'selling_unit' => $product['selling_unit'] ?? 'pcs',
            'price' => $product['price'],
            'cost' => $product['cost'],
            'requires_material' => $product['requires_material'] ?? true,
            'requires_design' => $product['requires_design'] ?? true,
            'uses_attributes' => $product['uses_attributes'] ?? true,
            'estimated_lead_hours' => $product['estimated_lead_hours'] ?? 24,
            'fixed_roll_width' => $product['fixed_roll_width'] ?? null,
            'min_charge_unit' => $product['min_charge_unit'] ?? null,
            'min_charge_mode' => $product['min_charge_mode'] ?? null,
            'min_charge_amount' => $product['min_charge_amount'] ?? null,
            'setup_fee' => $product['setup_fee'] ?? '0.00',
            'setup_cost' => $product['setup_cost'] ?? '0.00',
            'supports_double_sided' => $product['supports_double_sided'] ?? false,
            'double_sided_price_multiplier' => $product['double_sided_price_multiplier'] ?? null,
            'supports_pages' => $product['supports_pages'] ?? false,
            'default_pages' => $product['default_pages'] ?? null,
            'pages_per_sheet' => $product['pages_per_sheet'] ?? null,
            'materials' => $product['materials'] ?? [],
            'material_yields' => $product['material_yields'] ?? [],
            'bom' => $product['bom'] ?? [],
            'variants' => $product['variants'] ?? [],
            'tiers' => $product['tiers'] ?? [],
            'required_attribute_types' => $product['required_attribute_types'] ?? [],
        ];
    }

    /**
     * Tier storage follows ProductTierRules: fixed_unit_price tiers store
     * discount_percent '0.00'; percent_discount tiers store unit_price null.
     *
     * @return list<array<string, mixed>>
     */
    public static function products(): array
    {
        return [
            self::product([
                'name' => 'Spanduk Flexi China 280g',
                'category' => 'Large Format & Spanduk',
                'sku_code' => 'SPN-FC280',
                'selling_unit' => 'm2',
                'price' => '12500.00',
                'cost' => '7000.00',
                'estimated_lead_hours' => 24,
                'materials' => ['Flexi China 280g'],
                'bom' => [
                    ['material' => 'Tinta Solvent CMYK Outdoor', 'usage_per_unit' => '0.0200', 'usage_basis' => 'per_unit', 'include_price' => false],
                ],
                'tiers' => [
                    ['min_qty' => 20, 'tier_basis' => 'charge_units', 'pricing_mode' => 'fixed_unit_price', 'discount_percent' => '0.00', 'unit_price' => '18000.00'],
                    ['min_qty' => 50, 'tier_basis' => 'charge_units', 'pricing_mode' => 'fixed_unit_price', 'discount_percent' => '0.00', 'unit_price' => '16000.00'],
                ],
            ]),
            self::product([
                'name' => 'Spanduk Flexi Korea 440g',
                'category' => 'Large Format & Spanduk',
                'sku_code' => 'SPN-FK440',
                'selling_unit' => 'm2',
                'price' => '20000.00',
                'cost' => '11000.00',
                'estimated_lead_hours' => 24,
                'materials' => ['Flexi Korea 440g'],
                'bom' => [
                    ['material' => 'Tinta Solvent CMYK Outdoor', 'usage_per_unit' => '0.0200', 'usage_basis' => 'per_unit', 'include_price' => false],
                ],
                'tiers' => [
                    ['min_qty' => 20, 'tier_basis' => 'quantity', 'pricing_mode' => 'percent_discount', 'discount_percent' => '5.00', 'unit_price' => null],
                    ['min_qty' => 50, 'tier_basis' => 'quantity', 'pricing_mode' => 'percent_discount', 'discount_percent' => '10.00', 'unit_price' => null],
                ],
            ]),
            self::product([
                'name' => 'Poster & Banner Albatros Indoor',
                'category' => 'Large Format & Spanduk',
                'sku_code' => 'PST-ALB180',
                'selling_unit' => 'm2',
                'price' => '35000.00',
                'cost' => '20000.00',
                'estimated_lead_hours' => 24,
                'materials' => ['Albatros 180g'],
            ]),
            self::product([
                'name' => 'Backdrop Kain Satin / Spandex',
                'category' => 'Large Format & Spanduk',
                'sku_code' => 'BCK-SATIN',
                'selling_unit' => 'm2',
                'price' => '45000.00',
                'cost' => '26000.00',
                'estimated_lead_hours' => 48,
                'materials' => ['Kain Satin / Spandex Backdrop'],
            ]),
            self::product([
                'name' => 'Stiker Vinyl Ritrama Meter Lari (1.27m)',
                'category' => 'Stiker & Cutting',
                'sku_code' => 'STK-VR127',
                'selling_unit' => 'meter_lari',
                'price' => '60000.00',
                'cost' => '34000.00',
                'estimated_lead_hours' => 12,
                'fixed_roll_width' => '1.2700',
                'min_charge_unit' => '1.0000',
                'min_charge_mode' => 'total',
                'min_charge_amount' => '85000.00',
                'materials' => ['Stiker Vinyl Ritrama Glossy'],
                'bom' => [
                    ['material' => 'Tinta Solvent CMYK Outdoor', 'usage_per_unit' => '0.0250', 'usage_basis' => 'per_unit', 'include_price' => false],
                ],
                'tiers' => [
                    ['min_qty' => 5, 'tier_basis' => 'charge_units', 'pricing_mode' => 'percent_discount', 'discount_percent' => '5.00', 'unit_price' => null],
                    ['min_qty' => 10, 'tier_basis' => 'charge_units', 'pricing_mode' => 'percent_discount', 'discount_percent' => '10.00', 'unit_price' => null],
                ],
            ]),
            self::product([
                'name' => 'Cetak DTF Meter Lari 60cm',
                'category' => 'DTF & Sablon Tekstil',
                'sku_code' => 'DTF-MTR60',
                'selling_unit' => 'meter_lari',
                'price' => '45000.00',
                'cost' => '25000.00',
                'estimated_lead_hours' => 24,
                'fixed_roll_width' => '0.6000',
                'min_charge_unit' => '0.5000',
                'min_charge_mode' => 'total',
                'min_charge_amount' => '35000.00',
                'materials' => ['DTF PET Film 60cm'],
                'bom' => [
                    ['material' => 'Tinta DTF CMYK+White', 'usage_per_unit' => '0.0150', 'usage_basis' => 'per_unit', 'include_price' => false],
                ],
                'tiers' => [
                    ['min_qty' => 5, 'tier_basis' => 'charge_units', 'pricing_mode' => 'percent_discount', 'discount_percent' => '5.00', 'unit_price' => null],
                    ['min_qty' => 10, 'tier_basis' => 'charge_units', 'pricing_mode' => 'percent_discount', 'discount_percent' => '10.00', 'unit_price' => null],
                ],
            ]),
            self::product([
                'name' => 'Cetak Brosur A5 Art Paper 150g',
                'category' => 'Print Digital A3+',
                'sku_code' => 'BRS-A5-150',
                'selling_unit' => 'pcs',
                'price' => '2500.00',
                'cost' => '900.00',
                'estimated_lead_hours' => 24,
                'min_charge_mode' => 'total',
                'min_charge_amount' => '50000.00',
                'supports_double_sided' => true,
                'double_sided_price_multiplier' => '1.7500',
                'materials' => ['Art Paper 150g A3+'],
                'material_yields' => ['Art Paper 150g A3+' => '4.0000'],
                'tiers' => [
                    ['min_qty' => 100, 'tier_basis' => 'quantity', 'pricing_mode' => 'fixed_unit_price', 'discount_percent' => '0.00', 'unit_price' => '2800.00'],
                    ['min_qty' => 500, 'tier_basis' => 'quantity', 'pricing_mode' => 'fixed_unit_price', 'discount_percent' => '0.00', 'unit_price' => '2400.00'],
                    ['min_qty' => 1000, 'tier_basis' => 'quantity', 'pricing_mode' => 'fixed_unit_price', 'discount_percent' => '0.00', 'unit_price' => '2000.00'],
                ],
            ]),
            self::product([
                'name' => 'Cetak Brosur A4 Art Paper 150g',
                'category' => 'Print Digital A3+',
                'sku_code' => 'BRS-A4-150',
                'selling_unit' => 'pcs',
                'price' => '4000.00',
                'cost' => '1500.00',
                'estimated_lead_hours' => 24,
                'supports_double_sided' => true,
                'double_sided_price_multiplier' => '1.7000',
                'materials' => ['Art Paper 150g A3+'],
                'material_yields' => ['Art Paper 150g A3+' => '2.0000'],
                'tiers' => [
                    ['min_qty' => 100, 'tier_basis' => 'quantity', 'pricing_mode' => 'percent_discount', 'discount_percent' => '5.00', 'unit_price' => null],
                    ['min_qty' => 500, 'tier_basis' => 'quantity', 'pricing_mode' => 'percent_discount', 'discount_percent' => '10.00', 'unit_price' => null],
                ],
            ]),
            self::product([
                'name' => 'Cetak Poster A3+ Art Carton 260g',
                'category' => 'Print Digital A3+',
                'sku_code' => 'PST-A3-260',
                'selling_unit' => 'lembar',
                'price' => '10000.00',
                'cost' => '5500.00',
                'estimated_lead_hours' => 12,
                'supports_double_sided' => true,
                'double_sided_price_multiplier' => '1.8000',
                'materials' => ['Art Carton 260g A3+'],
                'tiers' => [
                    ['min_qty' => 25, 'tier_basis' => 'quantity', 'pricing_mode' => 'fixed_unit_price', 'discount_percent' => '0.00', 'unit_price' => '12000.00'],
                    ['min_qty' => 50, 'tier_basis' => 'quantity', 'pricing_mode' => 'fixed_unit_price', 'discount_percent' => '0.00', 'unit_price' => '10500.00'],
                ],
            ]),
            self::product([
                'name' => 'Stiker Chromo A3+ Print & Cut',
                'category' => 'Stiker & Cutting',
                'sku_code' => 'STK-CHR-A3',
                'selling_unit' => 'lembar',
                'price' => '7500.00',
                'cost' => '3500.00',
                'estimated_lead_hours' => 12,
                'materials' => ['Stiker Chromo Bontax A3+'],
                'tiers' => [
                    ['min_qty' => 10, 'tier_basis' => 'quantity', 'pricing_mode' => 'percent_discount', 'discount_percent' => '5.00', 'unit_price' => null],
                    ['min_qty' => 50, 'tier_basis' => 'quantity', 'pricing_mode' => 'percent_discount', 'discount_percent' => '10.00', 'unit_price' => null],
                ],
            ]),
            self::product([
                'name' => 'Stiker Vinyl A3+ Anti Air',
                'category' => 'Stiker & Cutting',
                'sku_code' => 'STK-VIN-A3',
                'selling_unit' => 'lembar',
                'price' => '10000.00',
                'cost' => '5000.00',
                'estimated_lead_hours' => 12,
                'materials' => ['Stiker Vinyl A3+ Anti Air'],
            ]),
            self::product([
                'name' => 'Print Dokumen HVS A4 Hitam Putih',
                'category' => 'Print Digital A3+',
                'sku_code' => 'DOC-HVS-BW',
                'selling_unit' => 'lembar',
                'price' => '350.00',
                'cost' => '120.00',
                'requires_design' => false,
                'estimated_lead_hours' => 4,
                'supports_double_sided' => true,
                'double_sided_price_multiplier' => '1.5000',
                'materials' => ['HVS 80g A4'],
                'tiers' => [
                    ['min_qty' => 100, 'tier_basis' => 'quantity', 'pricing_mode' => 'percent_discount', 'discount_percent' => '10.00', 'unit_price' => null],
                    ['min_qty' => 500, 'tier_basis' => 'quantity', 'pricing_mode' => 'percent_discount', 'discount_percent' => '15.00', 'unit_price' => null],
                ],
            ]),
            self::product([
                'name' => 'Print Dokumen HVS A4 Full Colour',
                'category' => 'Print Digital A3+',
                'sku_code' => 'DOC-HVS-FC',
                'selling_unit' => 'lembar',
                'price' => '1250.00',
                'cost' => '450.00',
                'requires_design' => false,
                'estimated_lead_hours' => 4,
                'supports_double_sided' => true,
                'double_sided_price_multiplier' => '1.6000',
                'materials' => ['HVS 80g A4'],
            ]),
            self::product([
                'name' => 'Kartu Nama 9x5.5cm (Box Isi 100)',
                'category' => 'Print Digital A3+',
                'sku_code' => 'KNM-955-BOX',
                'selling_unit' => 'pcs',
                'price' => '7500.00',
                'cost' => '3000.00',
                'estimated_lead_hours' => 24,
                'supports_double_sided' => true,
                'double_sided_price_multiplier' => '1.4500',
                'materials' => ['Art Carton 260g A3+'],
                'material_yields' => ['Art Carton 260g A3+' => '0.2000'],
                'tiers' => [
                    ['min_qty' => 5, 'tier_basis' => 'quantity', 'pricing_mode' => 'percent_discount', 'discount_percent' => '5.00', 'unit_price' => null],
                    ['min_qty' => 10, 'tier_basis' => 'quantity', 'pricing_mode' => 'percent_discount', 'discount_percent' => '10.00', 'unit_price' => null],
                    ['min_qty' => 25, 'tier_basis' => 'quantity', 'pricing_mode' => 'percent_discount', 'discount_percent' => '15.00', 'unit_price' => null],
                ],
            ]),
            self::product([
                'name' => 'Company Profile / Katalog A4',
                'category' => 'Buku & Katalog',
                'sku_code' => 'BUK-KAT-A4',
                'selling_unit' => 'pcs',
                'price' => '85000.00',
                'cost' => '45000.00',
                'estimated_lead_hours' => 72,
                'setup_fee' => '35000.00',
                'setup_cost' => '15000.00',
                'supports_double_sided' => true,
                'double_sided_price_multiplier' => '1.6000',
                'supports_pages' => true,
                'default_pages' => 16,
                'pages_per_sheet' => 2,
                'materials' => ['Art Paper 150g A3+'],
            ]),
            self::product([
                'name' => 'Buku Modul / Laporan A5',
                'category' => 'Buku & Katalog',
                'sku_code' => 'BUK-MDL-A5',
                'selling_unit' => 'pcs',
                'price' => '45000.00',
                'cost' => '25000.00',
                'estimated_lead_hours' => 72,
                'setup_fee' => '25000.00',
                'setup_cost' => '10000.00',
                'supports_double_sided' => true,
                'double_sided_price_multiplier' => '1.6000',
                'supports_pages' => true,
                'default_pages' => 40,
                'pages_per_sheet' => 4,
                'materials' => ['HVS 80g A4'],
                'bom' => [
                    ['material' => 'Spiral Kawat Jilid', 'usage_per_unit' => '1.0000', 'usage_basis' => 'per_unit', 'include_price' => false],
                ],
            ]),
            self::product([
                'name' => 'Kalender Meja Spiral A5 (7 Lembar)',
                'category' => 'Buku & Katalog',
                'sku_code' => 'KAL-MJA-A5',
                'selling_unit' => 'pcs',
                'price' => '55000.00',
                'cost' => '30000.00',
                'estimated_lead_hours' => 48,
                'supports_double_sided' => true,
                'double_sided_price_multiplier' => '1.7000',
                'supports_pages' => true,
                'default_pages' => 14,
                'pages_per_sheet' => 2,
                'materials' => ['Ivory 310g A3+'],
                'bom' => [
                    ['material' => 'Spiral Kawat Jilid', 'usage_per_unit' => '1.0000', 'usage_basis' => 'per_unit', 'include_price' => false],
                ],
                'tiers' => [
                    ['min_qty' => 10, 'tier_basis' => 'quantity', 'pricing_mode' => 'percent_discount', 'discount_percent' => '5.00', 'unit_price' => null],
                    ['min_qty' => 25, 'tier_basis' => 'quantity', 'pricing_mode' => 'percent_discount', 'discount_percent' => '10.00', 'unit_price' => null],
                ],
            ]),
            self::product([
                'name' => 'X-Banner Standar + Cetak',
                'category' => 'Display & Promosi',
                'sku_code' => 'DSP-XBN-STD',
                'selling_unit' => 'pcs',
                'price' => '35000.00',
                'cost' => '18000.00',
                'estimated_lead_hours' => 24,
                'materials' => ['Flexi China 280g'],
                'required_attribute_types' => ['display'],
            ]),
            self::product([
                'name' => 'Roll Up Banner Aluminium + Cetak',
                'category' => 'Display & Promosi',
                'sku_code' => 'DSP-RLU-ALU',
                'selling_unit' => 'pcs',
                'price' => '75000.00',
                'cost' => '42000.00',
                'estimated_lead_hours' => 24,
                'materials' => ['Flexi Korea 440g'],
                'required_attribute_types' => ['display'],
            ]),
            self::product([
                'name' => 'Kaos Custom Sablon DTF',
                'category' => 'DTF & Sablon Tekstil',
                'sku_code' => 'KOS-DTF-CST',
                'selling_unit' => 'pcs',
                'price' => '95000.00',
                'cost' => '30000.00',
                'requires_material' => false,
                'uses_attributes' => false,
                'estimated_lead_hours' => 48,
                'bom' => [
                    ['material' => 'DTF PET Film 60cm', 'usage_per_unit' => '0.3000', 'usage_basis' => 'per_unit', 'include_price' => false],
                    ['material' => 'Tinta DTF CMYK+White', 'usage_per_unit' => '0.0050', 'usage_basis' => 'per_unit', 'include_price' => false],
                ],
                'variants' => [
                    ['name' => 'Ukuran S / M', 'price_delta' => '0.00', 'cost_delta' => '0.00', 'material' => 'Kaos Polos Cotton Combed 30s'],
                    ['name' => 'Ukuran L / XL', 'price_delta' => '0.00', 'cost_delta' => '0.00', 'material' => 'Kaos Polos Cotton Combed 30s'],
                    ['name' => 'Ukuran XXL', 'price_delta' => '5000.00', 'cost_delta' => '2000.00', 'material' => 'Kaos Polos Cotton Combed 30s'],
                ],
            ]),
            self::product([
                'name' => 'Stempel Flash Otomatis',
                'category' => 'ID Card & Stempel',
                'sku_code' => 'STP-FLS-OTO',
                'selling_unit' => 'pcs',
                'price' => '55000.00',
                'cost' => '25000.00',
                'requires_material' => false,
                'requires_design' => false,
                'uses_attributes' => false,
                'estimated_lead_hours' => 8,
                'variants' => [
                    ['name' => 'Kecil', 'price_delta' => '0.00', 'cost_delta' => '0.00', 'material' => null],
                    ['name' => 'Sedang', 'price_delta' => '15000.00', 'cost_delta' => '8000.00', 'material' => null],
                    ['name' => 'Besar', 'price_delta' => '30000.00', 'cost_delta' => '15000.00', 'material' => null],
                ],
            ]),
            self::product([
                'name' => 'Mug Keramik Custom Press',
                'category' => 'Merchandise Custom',
                'sku_code' => 'MUG-KRM-CST',
                'selling_unit' => 'pcs',
                'price' => '35000.00',
                'cost' => '12000.00',
                'requires_material' => false,
                'uses_attributes' => false,
                'estimated_lead_hours' => 24,
                'bom' => [
                    ['material' => 'Mug Keramik Coating Polos', 'usage_per_unit' => '1.0000', 'usage_basis' => 'per_unit', 'include_price' => true],
                ],
                'variants' => [
                    ['name' => 'Mug Putih Polos + Dus', 'price_delta' => '0.00', 'cost_delta' => '0.00', 'material' => null],
                    ['name' => 'Mug Warna Dalam / Bunglon', 'price_delta' => '10000.00', 'cost_delta' => '4000.00', 'material' => null],
                ],
            ]),
            self::product([
                'name' => 'ID Card PVC + Tali Lanyard Printing',
                'category' => 'ID Card & Stempel',
                'sku_code' => 'IDC-PVC-LAN',
                'selling_unit' => 'pcs',
                'price' => '15000.00',
                'cost' => '6000.00',
                'estimated_lead_hours' => 24,
                'materials' => ['PVC ID Card Sheet 0.76mm'],
                'material_yields' => ['PVC ID Card Sheet 0.76mm' => '0.2000'],
                'bom' => [
                    ['material' => 'Tali Lanyard Tissue 2cm + Kait', 'usage_per_unit' => '1.0000', 'usage_basis' => 'per_unit', 'include_price' => true],
                ],
                'variants' => [
                    ['name' => 'Lanyard 1 Sisi + Card Holder', 'price_delta' => '0.00', 'cost_delta' => '0.00', 'material' => null],
                    ['name' => 'Lanyard 2 Sisi + Stopper', 'price_delta' => '5000.00', 'cost_delta' => '2000.00', 'material' => null],
                ],
            ]),
            self::product([
                'name' => 'Nota NCR 2 Ply (Buku Isi 50 Set)',
                'category' => 'Nota & Administrasi',
                'sku_code' => 'NTA-NCR2-50',
                'selling_unit' => 'pcs',
                'price' => '10000.00',
                'cost' => '5000.00',
                'requires_design' => false,
                'estimated_lead_hours' => 48,
                'min_charge_unit' => '10.0000',
                'min_charge_mode' => 'total',
                'setup_fee' => '25000.00',
                'setup_cost' => '8000.00',
                'materials' => ['Kertas NCR 55g Folio'],
                'material_yields' => ['Kertas NCR 55g Folio' => '0.0400'],
            ]),
            self::product([
                'name' => 'Nota NCR 3 Ply (Buku Isi 50 Set)',
                'category' => 'Nota & Administrasi',
                'sku_code' => 'NTA-NCR3-50',
                'selling_unit' => 'pcs',
                'price' => '14000.00',
                'cost' => '7000.00',
                'requires_design' => false,
                'estimated_lead_hours' => 48,
                'min_charge_unit' => '10.0000',
                'min_charge_mode' => 'total',
                'setup_fee' => '30000.00',
                'setup_cost' => '10000.00',
                'materials' => ['Kertas NCR 55g Folio'],
                'material_yields' => ['Kertas NCR 55g Folio' => '0.0267'],
            ]),
            self::product([
                'name' => 'Map Folder Perusahaan A4 (Ivory 310g)',
                'category' => 'Nota & Administrasi',
                'sku_code' => 'MAP-FLD-A4',
                'selling_unit' => 'pcs',
                'price' => '18000.00',
                'cost' => '9000.00',
                'requires_design' => false,
                'estimated_lead_hours' => 72,
                'setup_fee' => '75000.00',
                'setup_cost' => '30000.00',
                'materials' => ['Ivory 310g A3+'],
                'material_yields' => ['Ivory 310g A3+' => '0.5000'],
            ]),
            self::product([
                'name' => 'Jasa Desain Logo & Branding',
                'category' => 'Jasa Desain & Pracetak',
                'sku_code' => 'JSN-LOGO-BRD',
                'selling_unit' => 'pcs',
                'price' => '250000.00',
                'cost' => '60000.00',
                'requires_material' => false,
                'requires_design' => false,
                'uses_attributes' => false,
                'estimated_lead_hours' => 72,
            ]),
            self::product([
                'name' => 'Jasa Desain Spanduk / Brosur',
                'category' => 'Jasa Desain & Pracetak',
                'sku_code' => 'JSN-SPN-BRS',
                'selling_unit' => 'pcs',
                'price' => '75000.00',
                'cost' => '20000.00',
                'requires_material' => false,
                'requires_design' => false,
                'uses_attributes' => false,
                'estimated_lead_hours' => 24,
            ]),
            self::product([
                'name' => 'Neon Box Akrilik Custom',
                'category' => 'Jasa Desain & Pracetak',
                'sku_code' => 'NEO-BOX-AKR',
                'selling_unit' => 'pcs',
                'price' => '450000.00',
                'cost' => '250000.00',
                'requires_material' => false,
                'uses_attributes' => false,
                'estimated_lead_hours' => 96,
            ]),
        ];
    }

    /**
     * @return list<array{name: string, category: string, type: string, dimensions: string, unit: string, purchase_unit: string, conversion_factor: string, cost: string, price: string, current_stock: int, min_stock: int}>
     */
    public static function materials(): array
    {
        return [
            ['name' => 'Flexi China 280g', 'category' => 'Large Format & Spanduk', 'type' => 'Outdoor', 'dimensions' => '3.2m x 50m', 'unit' => 'm2', 'purchase_unit' => 'roll', 'conversion_factor' => '224.0000', 'cost' => '6500.00', 'price' => '9500.00', 'current_stock' => 1200, 'min_stock' => 120],
            ['name' => 'Flexi Korea 440g', 'category' => 'Large Format & Spanduk', 'type' => 'Outdoor', 'dimensions' => '3.2m x 50m', 'unit' => 'm2', 'purchase_unit' => 'roll', 'conversion_factor' => '160.0000', 'cost' => '15000.00', 'price' => '22000.00', 'current_stock' => 800, 'min_stock' => 80],
            ['name' => 'Albatros 180g', 'category' => 'Large Format & Spanduk', 'type' => 'Indoor', 'dimensions' => '1.27m x 50m', 'unit' => 'm2', 'purchase_unit' => 'roll', 'conversion_factor' => '63.5000', 'cost' => '17000.00', 'price' => '25000.00', 'current_stock' => 300, 'min_stock' => 30],
            ['name' => 'Stiker Vinyl Ritrama Glossy', 'category' => 'Stiker & Cutting', 'type' => 'Stiker', 'dimensions' => '1.27m x 50m', 'unit' => 'm2', 'purchase_unit' => 'roll', 'conversion_factor' => '63.5000', 'cost' => '14000.00', 'price' => '19000.00', 'current_stock' => 250, 'min_stock' => 25],
            ['name' => 'Kain Satin / Spandex Backdrop', 'category' => 'Large Format & Spanduk', 'type' => 'Fabric', 'dimensions' => '3m x 25m', 'unit' => 'm2', 'purchase_unit' => 'roll', 'conversion_factor' => '75.0000', 'cost' => '21000.00', 'price' => '30000.00', 'current_stock' => 200, 'min_stock' => 20],
            ['name' => 'DTF PET Film 60cm', 'category' => 'DTF & Sablon Tekstil', 'type' => 'Film', 'dimensions' => '60cm x 100m', 'unit' => 'm2', 'purchase_unit' => 'roll', 'conversion_factor' => '60.0000', 'cost' => '28000.00', 'price' => '35000.00', 'current_stock' => 150, 'min_stock' => 15],
            ['name' => 'HVS 80g A4', 'category' => 'Print Digital A3+', 'type' => 'Kertas', 'dimensions' => '21x29.7cm', 'unit' => 'lembar', 'purchase_unit' => 'rim', 'conversion_factor' => '500.0000', 'cost' => '120.00', 'price' => '250.00', 'current_stock' => 60000, 'min_stock' => 5000],
            ['name' => 'Art Paper 150g A3+', 'category' => 'Print Digital A3+', 'type' => 'Kertas', 'dimensions' => '32x48cm', 'unit' => 'lembar', 'purchase_unit' => 'pack', 'conversion_factor' => '250.0000', 'cost' => '2800.00', 'price' => '4000.00', 'current_stock' => 15000, 'min_stock' => 1500],
            ['name' => 'Art Carton 260g A3+', 'category' => 'Print Digital A3+', 'type' => 'Kertas', 'dimensions' => '32x48cm', 'unit' => 'lembar', 'purchase_unit' => 'pack', 'conversion_factor' => '100.0000', 'cost' => '3800.00', 'price' => '5500.00', 'current_stock' => 12000, 'min_stock' => 1000],
            ['name' => 'Ivory 310g A3+', 'category' => 'Print Digital A3+', 'type' => 'Kertas', 'dimensions' => '32x48cm', 'unit' => 'lembar', 'purchase_unit' => 'pack', 'conversion_factor' => '50.0000', 'cost' => '5200.00', 'price' => '7000.00', 'current_stock' => 8000, 'min_stock' => 800],
            ['name' => 'Stiker Chromo Bontax A3+', 'category' => 'Stiker & Cutting', 'type' => 'Stiker', 'dimensions' => '32x48cm', 'unit' => 'lembar', 'purchase_unit' => 'pack', 'conversion_factor' => '50.0000', 'cost' => '4200.00', 'price' => '6000.00', 'current_stock' => 10000, 'min_stock' => 1000],
            ['name' => 'Stiker Vinyl A3+ Anti Air', 'category' => 'Stiker & Cutting', 'type' => 'Stiker', 'dimensions' => '32x48cm', 'unit' => 'lembar', 'purchase_unit' => 'pack', 'conversion_factor' => '50.0000', 'cost' => '6500.00', 'price' => '9000.00', 'current_stock' => 8000, 'min_stock' => 800],
            ['name' => 'Kertas NCR 55g Folio', 'category' => 'Nota & Administrasi', 'type' => 'Kertas', 'dimensions' => '21x33cm', 'unit' => 'lembar', 'purchase_unit' => 'rim', 'conversion_factor' => '500.0000', 'cost' => '250.00', 'price' => '600.00', 'current_stock' => 20000, 'min_stock' => 2000],
            ['name' => 'PVC ID Card Sheet 0.76mm', 'category' => 'ID Card & Stempel', 'type' => 'PVC', 'dimensions' => 'A4 sheet', 'unit' => 'lembar', 'purchase_unit' => 'pack', 'conversion_factor' => '50.0000', 'cost' => '800.00', 'price' => '1200.00', 'current_stock' => 10000, 'min_stock' => 1000],
            ['name' => 'Kertas Concorde 220g A3', 'category' => 'Print Digital A3+', 'type' => 'Kertas', 'dimensions' => '32x48cm', 'unit' => 'lembar', 'purchase_unit' => 'pack', 'conversion_factor' => '100.0000', 'cost' => '3000.00', 'price' => '4500.00', 'current_stock' => 120, 'min_stock' => 100],
            ['name' => 'Tinta Solvent CMYK Outdoor', 'category' => 'Large Format & Spanduk', 'type' => 'Tinta', 'dimensions' => '1 liter', 'unit' => 'liter', 'purchase_unit' => 'liter', 'conversion_factor' => '1.0000', 'cost' => '320000.00', 'price' => '450000.00', 'current_stock' => 80, 'min_stock' => 8],
            ['name' => 'Tinta DTF CMYK+White', 'category' => 'DTF & Sablon Tekstil', 'type' => 'Tinta', 'dimensions' => '1 liter', 'unit' => 'liter', 'purchase_unit' => 'liter', 'conversion_factor' => '1.0000', 'cost' => '380000.00', 'price' => '550000.00', 'current_stock' => 60, 'min_stock' => 6],
            ['name' => 'Plastik Laminasi Roll Glossy/Doff', 'category' => 'Print Digital A3+', 'type' => 'Finishing', 'dimensions' => '100cm x 100m', 'unit' => 'm2', 'purchase_unit' => 'roll', 'conversion_factor' => '100.0000', 'cost' => '45000.00', 'price' => '70000.00', 'current_stock' => 120, 'min_stock' => 12],
            ['name' => 'Tali Lanyard Tissue 2cm + Kait', 'category' => 'ID Card & Stempel', 'type' => 'Aksesori', 'dimensions' => '2cm', 'unit' => 'pcs', 'purchase_unit' => 'pack', 'conversion_factor' => '50.0000', 'cost' => '1800.00', 'price' => '2500.00', 'current_stock' => 5000, 'min_stock' => 500],
            ['name' => 'Kaos Polos Cotton Combed 30s', 'category' => 'DTF & Sablon Tekstil', 'type' => 'Blank', 'dimensions' => 'S-XXL', 'unit' => 'pcs', 'purchase_unit' => 'pack', 'conversion_factor' => '12.0000', 'cost' => '32000.00', 'price' => '42000.00', 'current_stock' => 600, 'min_stock' => 60],
            ['name' => 'Mug Keramik Coating Polos', 'category' => 'Merchandise Custom', 'type' => 'Blank', 'dimensions' => '11oz', 'unit' => 'pcs', 'purchase_unit' => 'box', 'conversion_factor' => '36.0000', 'cost' => '14000.00', 'price' => '20000.00', 'current_stock' => 720, 'min_stock' => 72],
            ['name' => 'Spiral Kawat Jilid', 'category' => 'Buku & Katalog', 'type' => 'Aksesori', 'dimensions' => '1/4 inch', 'unit' => 'pcs', 'purchase_unit' => 'box', 'conversion_factor' => '50.0000', 'cost' => '900.00', 'price' => '1500.00', 'current_stock' => 5000, 'min_stock' => 500],
        ];
    }

    /**
     * @return array{name: string, category: string, type: string, dimensions: string, unit: string, purchase_unit: string, conversion_factor: string, cost: string, price: string, current_stock: int, min_stock: int}
     */
    public static function softDeletedMaterial(): array
    {
        return ['name' => 'Flexi Frontlite 240g (Diskontinu)', 'category' => 'Large Format & Spanduk', 'type' => 'Outdoor', 'dimensions' => '3.2m x 50m', 'unit' => 'm2', 'purchase_unit' => 'roll', 'conversion_factor' => '160.0000', 'cost' => '9000.00', 'price' => '14000.00', 'current_stock' => 25, 'min_stock' => 10];
    }

    /**
     * @return list<array{name: string, type: string, price: string, cost: string, material: ?string, pricing_unit: string, material_usage_per_unit: ?string}>
     */
    public static function attributes(): array
    {
        return [
            ['name' => 'Mata Ayam', 'type' => 'finishing', 'price' => '2000.00', 'cost' => '900.00', 'material' => null, 'pricing_unit' => 'per_pcs', 'material_usage_per_unit' => null],
            ['name' => 'Selongsong', 'type' => 'finishing', 'price' => '5000.00', 'cost' => '2000.00', 'material' => null, 'pricing_unit' => 'per_pcs', 'material_usage_per_unit' => null],
            ['name' => 'Lipat 2/3', 'type' => 'finishing', 'price' => '500.00', 'cost' => '200.00', 'material' => null, 'pricing_unit' => 'per_pcs', 'material_usage_per_unit' => null],
            ['name' => 'Jilid Kawat', 'type' => 'finishing', 'price' => '8000.00', 'cost' => '4000.00', 'material' => null, 'pricing_unit' => 'per_pcs', 'material_usage_per_unit' => null],
            ['name' => 'Jilid Lem Panas', 'type' => 'finishing', 'price' => '15000.00', 'cost' => '8000.00', 'material' => null, 'pricing_unit' => 'per_pcs', 'material_usage_per_unit' => null],
            ['name' => 'Jilid Spiral Kawat', 'type' => 'finishing', 'price' => '6000.00', 'cost' => '3000.00', 'material' => 'Spiral Kawat Jilid', 'pricing_unit' => 'per_pcs', 'material_usage_per_unit' => '1.0000'],
            ['name' => 'Perforasi & Numerator', 'type' => 'finishing', 'price' => '7000.00', 'cost' => '3000.00', 'material' => null, 'pricing_unit' => 'per_pcs', 'material_usage_per_unit' => null],
            ['name' => 'Pond / Rel Lipat', 'type' => 'finishing', 'price' => '12000.00', 'cost' => '5000.00', 'material' => null, 'pricing_unit' => 'per_pcs', 'material_usage_per_unit' => null],
            ['name' => 'Laminasi Glossy', 'type' => 'laminating', 'price' => '6000.00', 'cost' => '2500.00', 'material' => 'Plastik Laminasi Roll Glossy/Doff', 'pricing_unit' => 'per_m2', 'material_usage_per_unit' => '1.1000'],
            ['name' => 'Laminasi Doff', 'type' => 'laminating', 'price' => '7000.00', 'cost' => '3000.00', 'material' => 'Plastik Laminasi Roll Glossy/Doff', 'pricing_unit' => 'per_m2', 'material_usage_per_unit' => '1.1000'],
            ['name' => 'Laminasi Spot UV', 'type' => 'laminating', 'price' => '9000.00', 'cost' => '4000.00', 'material' => null, 'pricing_unit' => 'per_m2', 'material_usage_per_unit' => null],
            ['name' => 'Laminasi Dingin Outdoor', 'type' => 'laminating', 'price' => '8000.00', 'cost' => '3500.00', 'material' => 'Plastik Laminasi Roll Glossy/Doff', 'pricing_unit' => 'per_m2', 'material_usage_per_unit' => '1.1000'],
            ['name' => 'Potong Jadi / Sisir', 'type' => 'cut', 'price' => '3000.00', 'cost' => '1200.00', 'material' => null, 'pricing_unit' => 'per_sheet', 'material_usage_per_unit' => null],
            ['name' => 'Kiss Cut (Half Cut Stiker)', 'type' => 'cut', 'price' => '1500.00', 'cost' => '600.00', 'material' => null, 'pricing_unit' => 'per_sheet', 'material_usage_per_unit' => null],
            ['name' => 'Die Cut (Putus Bentuk)', 'type' => 'cut', 'price' => '2500.00', 'cost' => '1000.00', 'material' => null, 'pricing_unit' => 'per_sheet', 'material_usage_per_unit' => null],
            ['name' => 'Rangka X-Banner Fiber 60x160', 'type' => 'display', 'price' => '50000.00', 'cost' => '32000.00', 'material' => null, 'pricing_unit' => 'per_pcs', 'material_usage_per_unit' => null],
            ['name' => 'Rangka X-Banner Aluminium 80x180', 'type' => 'display', 'price' => '70000.00', 'cost' => '45000.00', 'material' => null, 'pricing_unit' => 'per_pcs', 'material_usage_per_unit' => null],
            ['name' => 'Rangka Roll Up Aluminium 60x160', 'type' => 'display', 'price' => '120000.00', 'cost' => '80000.00', 'material' => null, 'pricing_unit' => 'per_pcs', 'material_usage_per_unit' => null],
            ['name' => 'Rangka Roll Up Aluminium 80x200', 'type' => 'display', 'price' => '150000.00', 'cost' => '100000.00', 'material' => null, 'pricing_unit' => 'per_pcs', 'material_usage_per_unit' => null],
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
        $film = static fn (string $unit, string $usage): array => [
            'pricing_unit' => $unit,
            'material_usage_per_unit' => $usage,
        ];
        $unit = static fn (string $pricingUnit): array => ['pricing_unit' => $pricingUnit];

        $mapping = [];
        foreach (self::products() as $product) {
            $mapping[$product['name']] = [];
        }

        $largeFormat = [
            'Mata Ayam' => [],
            'Selongsong' => $unit('per_pcs'),
            'Laminasi Glossy' => $film('per_m2', '1.1000'),
            'Laminasi Doff' => $film('per_m2', '1.1000'),
            'Laminasi Spot UV' => $unit('per_m2'),
            'Potong Jadi / Sisir' => $unit('per_pcs'),
        ];
        foreach (['Spanduk Flexi China 280g', 'Spanduk Flexi Korea 440g', 'Poster & Banner Albatros Indoor'] as $name) {
            $mapping[$name] = $largeFormat;
        }
        $mapping['Backdrop Kain Satin / Spandex'] = [
            'Mata Ayam' => [],
            'Selongsong' => $unit('per_pcs'),
            'Potong Jadi / Sisir' => $unit('per_pcs'),
        ];
        $mapping['Stiker Vinyl Ritrama Meter Lari (1.27m)'] = [
            'Kiss Cut (Half Cut Stiker)' => $unit('per_pcs'),
            'Die Cut (Putus Bentuk)' => $unit('per_pcs'),
            'Laminasi Glossy' => $film('per_m2', '1.1000'),
            'Laminasi Doff' => $film('per_m2', '1.1000'),
            'Laminasi Dingin Outdoor' => $film('per_m2', '1.1000'),
            'Potong Jadi / Sisir' => $unit('per_pcs'),
        ];
        $mapping['Cetak DTF Meter Lari 60cm'] = [
            'Potong Jadi / Sisir' => $unit('per_pcs'),
        ];

        foreach (['Cetak Brosur A5 Art Paper 150g', 'Cetak Brosur A4 Art Paper 150g'] as $name) {
            $mapping[$name] = [
                'Potong Jadi / Sisir' => $unit('per_pcs'),
                'Lipat 2/3' => [],
                'Laminasi Glossy' => $film('per_pcs', '0.0350'),
                'Laminasi Doff' => $film('per_pcs', '0.0350'),
                'Laminasi Spot UV' => $unit('per_pcs'),
            ];
        }
        $mapping['Cetak Poster A3+ Art Carton 260g'] = [
            'Potong Jadi / Sisir' => $unit('per_sheet'),
            'Laminasi Glossy' => $film('per_sheet', '0.1600'),
            'Laminasi Doff' => $film('per_sheet', '0.1600'),
            'Laminasi Spot UV' => $unit('per_sheet'),
        ];
        foreach (['Stiker Chromo A3+ Print & Cut', 'Stiker Vinyl A3+ Anti Air'] as $name) {
            $mapping[$name] = [
                'Kiss Cut (Half Cut Stiker)' => [],
                'Die Cut (Putus Bentuk)' => [],
                'Laminasi Glossy' => $film('per_sheet', '0.1600'),
                'Laminasi Doff' => $film('per_sheet', '0.1600'),
                'Laminasi Dingin Outdoor' => $film('per_sheet', '0.1600'),
            ];
        }
        foreach (['Print Dokumen HVS A4 Hitam Putih', 'Print Dokumen HVS A4 Full Colour'] as $name) {
            $mapping[$name] = [
                'Lipat 2/3' => [],
                'Laminasi Glossy' => $film('per_sheet', '0.1600'),
                'Laminasi Doff' => $film('per_sheet', '0.1600'),
            ];
        }
        $mapping['Kartu Nama 9x5.5cm (Box Isi 100)'] = [
            'Laminasi Glossy' => $film('per_pcs', '0.0055'),
            'Laminasi Doff' => $film('per_pcs', '0.0055'),
            'Laminasi Spot UV' => $unit('per_pcs'),
            'Potong Jadi / Sisir' => $unit('per_pcs'),
        ];
        $mapping['Company Profile / Katalog A4'] = [
            'Jilid Kawat' => [],
            'Jilid Lem Panas' => [],
            'Laminasi Glossy' => $film('per_pcs', '0.1200'),
            'Laminasi Doff' => $film('per_pcs', '0.1200'),
            'Potong Jadi / Sisir' => $unit('per_pcs'),
        ];
        $mapping['Buku Modul / Laporan A5'] = [
            'Jilid Spiral Kawat' => [],
            'Jilid Lem Panas' => [],
            'Potong Jadi / Sisir' => $unit('per_pcs'),
        ];
        $mapping['Kalender Meja Spiral A5 (7 Lembar)'] = [
            'Jilid Spiral Kawat' => [],
            'Laminasi Glossy' => $film('per_pcs', '0.0200'),
            'Potong Jadi / Sisir' => $unit('per_pcs'),
        ];
        $mapping['X-Banner Standar + Cetak'] = [
            'Rangka X-Banner Fiber 60x160' => $unit('per_pcs'),
            'Rangka X-Banner Aluminium 80x180' => $unit('per_pcs'),
        ];
        $mapping['Roll Up Banner Aluminium + Cetak'] = [
            'Rangka Roll Up Aluminium 60x160' => $unit('per_pcs'),
            'Rangka Roll Up Aluminium 80x200' => $unit('per_pcs'),
        ];
        $mapping['ID Card PVC + Tali Lanyard Printing'] = [
            'Laminasi Glossy' => $film('per_pcs', '0.0055'),
            'Laminasi Doff' => $film('per_pcs', '0.0055'),
            'Potong Jadi / Sisir' => $unit('per_pcs'),
        ];
        foreach (['Nota NCR 2 Ply (Buku Isi 50 Set)', 'Nota NCR 3 Ply (Buku Isi 50 Set)'] as $name) {
            $mapping[$name] = [
                'Perforasi & Numerator' => [],
                'Potong Jadi / Sisir' => $unit('per_pcs'),
            ];
        }
        $mapping['Map Folder Perusahaan A4 (Ivory 310g)'] = [
            'Laminasi Glossy' => $film('per_pcs', '0.1200'),
            'Laminasi Doff' => $film('per_pcs', '0.1200'),
            'Pond / Rel Lipat' => [],
            'Potong Jadi / Sisir' => $unit('per_pcs'),
        ];

        return $mapping;
    }

    /**
     * Compatibility shim derived from each product's material_yields map.
     *
     * @return array<string, array<string, string>>
     */
    public static function materialYields(): array
    {
        $yields = [];
        foreach (self::products() as $product) {
            if ($product['material_yields'] !== []) {
                $yields[$product['name']] = $product['material_yields'];
            }
        }

        return $yields;
    }

    /**
     * Compatibility shim for still-old seeders: percent-discount tiers only,
     * in the legacy {product, min_qty, discount_percent} shape.
     *
     * @return list<array{product: string, min_qty: int, discount_percent: int}>
     */
    public static function quantityDiscounts(): array
    {
        $tiers = [];
        foreach (self::products() as $product) {
            foreach ($product['tiers'] as $tier) {
                if ($tier['pricing_mode'] === 'percent_discount') {
                    $tiers[] = [
                        'product' => $product['name'],
                        'min_qty' => $tier['min_qty'],
                        'discount_percent' => (int) $tier['discount_percent'],
                    ];
                }
            }
        }

        return $tiers;
    }

    /**
     * @return list<array{name: string, code: string, phone: string, email: string, address: string, payment_terms_days: int, notes: string, is_active: bool, kind: string}>
     */
    public static function suppliers(): array
    {
        return [
            ['name' => 'PT Kertas Nusantara Abadi', 'code' => 'SUP-KERTAS', 'phone' => '021-5501123', 'email' => 'sales@kertasnusantara.id', 'address' => 'Jl. Raya Cakung No. 88, Jakarta Timur', 'payment_terms_days' => 30, 'notes' => 'Kertas A3+, HVS, dan NCR', 'is_active' => true, 'kind' => 'material'],
            ['name' => 'PT Graha Flexi Indonesia', 'code' => 'SUP-FLEXI', 'phone' => '022-7301456', 'email' => 'order@grahaflexi.id', 'address' => 'Jl. Soekarno Hatta No. 412, Bandung', 'payment_terms_days' => 14, 'notes' => 'Roll flexi, albatros, dan kain backdrop', 'is_active' => true, 'kind' => 'material'],
            ['name' => 'PT Tinta Warna Digital', 'code' => 'SUP-TINTA', 'phone' => '031-5671890', 'email' => 'cs@tintawarna.id', 'address' => 'Jl. Rungkut Industri IV No. 21, Surabaya', 'payment_terms_days' => 7, 'notes' => 'Tinta solvent, tinta DTF, dan film DTF', 'is_active' => true, 'kind' => 'material'],
            ['name' => 'PT Blanko Merchandise Nusantara', 'code' => 'SUP-BLANK', 'phone' => '021-6660345', 'email' => 'hello@blankomerch.id', 'address' => 'Jl. Gunung Sahari Raya No. 17, Jakarta Pusat', 'payment_terms_days' => 0, 'notes' => 'Kaos polos, mug coating, dan aksesori lanyard', 'is_active' => true, 'kind' => 'material'],
            ['name' => 'PT Displaytek Promosindo', 'code' => 'SUP-DISPLAY', 'phone' => '024-7640789', 'email' => 'sales@displaytek.id', 'address' => 'Jl. Majapahit No. 203, Semarang', 'payment_terms_days' => 14, 'notes' => 'Rangka x-banner dan roll up banner', 'is_active' => true, 'kind' => 'material'],
            ['name' => 'Percetakan Offset Mitra Grafika', 'code' => 'SUP-MAKLON-OFFSET', 'phone' => '0274-552345', 'email' => 'maklon@mitragrafika.co.id', 'address' => 'Jl. Imogiri Timur No. 156, Yogyakarta', 'payment_terms_days' => 0, 'notes' => 'Maklon cetak offset dan finishing map folder', 'is_active' => true, 'kind' => 'maklon'],
            ['name' => 'Bengkel Reklame & Akrilik Jaya', 'code' => 'SUP-MAKLON-AKRILIK', 'phone' => '031-9987654', 'email' => 'workshop@reklamejayabengkel.id', 'address' => 'Jl. Menganti No. 45, Gresik', 'payment_terms_days' => 0, 'notes' => 'Pembuatan neon box dan reklame akrilik', 'is_active' => true, 'kind' => 'maklon'],
            ['name' => 'CV Kertas Lama Sejahtera', 'code' => 'SUP-KERTAS-LAMA', 'phone' => '022-6012987', 'email' => 'info@kertaslamasejahtera.id', 'address' => 'Jl. Cibaduyut Raya No. 9, Bandung', 'payment_terms_days' => 30, 'notes' => 'Supplier lama, sudah tidak aktif', 'is_active' => false, 'kind' => 'material'],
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
            ['name' => 'PT Grafika Media Abadi', 'phone' => '02155567891', 'address' => 'Jl. Kemang Raya No. 54, Jakarta Selatan', 'email' => 'order@grafikamedia.co.id', 'type' => 'Reseller', 'institution' => 'Bisnis/Perusahaan', 'institutions' => ['Bisnis/Perusahaan']],
            ['name' => 'SMK Negeri 4 Jakarta', 'phone' => '02155578912', 'address' => 'Jl. Kramat Raya No. 97, Jakarta Pusat', 'email' => 'sekolah@smkn4jakarta.sch.id', 'type' => 'Reguler', 'institution' => 'Sekolah', 'institutions' => ['Sekolah', 'Organisasi/Yayasan']],
            ['name' => 'Institut Teknologi Nusantara', 'phone' => '02255589123', 'address' => 'Jl. Ganesha No. 10, Bandung', 'email' => 'kemahasiswaan@itn.ac.id', 'type' => 'Reguler', 'institution' => 'Universitas', 'institutions' => ['Universitas']],
            ['name' => 'Dinas Komunikasi dan Informatika', 'phone' => '02455591234', 'address' => 'Jl. Pemuda No. 148, Semarang', 'email' => 'umum@dinkominfo.go.id', 'type' => 'Reguler', 'institution' => 'Pemerintahan', 'institutions' => ['Pemerintahan']],
            ['name' => 'Komunitas UMKM Bandung', 'phone' => '02255534561', 'address' => 'Jl. Asia Afrika No. 91, Bandung', 'email' => 'sekretariat@umkmbandung.org', 'type' => 'Reguler', 'institution' => 'Organisasi/Yayasan', 'institutions' => ['Organisasi/Yayasan']],
            ['name' => 'Andi Wijaya', 'phone' => '081355556789', 'address' => 'Jl. Kenjeran No. 231, Surabaya', 'email' => 'andi.wijaya@gmail.com', 'type' => 'Reguler', 'institution' => 'Masyarakat/Retail', 'institutions' => ['Masyarakat/Retail']],
            ['name' => 'PT Sinar Kemasan Indonesia', 'phone' => '03155545672', 'address' => 'Jl. Margomulyo No. 8, Surabaya', 'email' => 'purchasing@sinarkemasan.co.id', 'type' => 'Reseller', 'institution' => 'Bisnis/Perusahaan', 'institutions' => ['Bisnis/Perusahaan', 'Masyarakat/Retail']],
            ['name' => 'Sekolah Pelita Bangsa', 'phone' => '02155556723', 'address' => 'Jl. Bintaro Utama No. 19, Tangerang Selatan', 'email' => 'admin@pelitabangs.sch.id', 'type' => 'Reguler', 'institution' => 'Sekolah', 'institutions' => ['Sekolah']],
            ['name' => 'Universitas Surabaya Timur', 'phone' => '03155567834', 'address' => 'Jl. Dukuh Kupang No. 25, Surabaya', 'email' => 'humas@ust-surabaya.ac.id', 'type' => 'Reguler', 'institution' => 'Universitas', 'institutions' => ['Universitas']],
            ['name' => 'RS Sehat Sentosa', 'phone' => '02155578945', 'address' => 'Jl. Cempaka Putih Raya No. 77, Jakarta Pusat', 'email' => 'umum@rssehatsentosa.co.id', 'type' => 'Reguler', 'institution' => 'Bisnis/Perusahaan', 'institutions' => ['Bisnis/Perusahaan']],
            ['name' => 'PT Logistik Cakra Nusantara', 'phone' => '02455589156', 'address' => 'Jl. Kaligawe Raya No. 140, Semarang', 'email' => 'procurement@cakralogistik.id', 'type' => 'Reseller', 'institution' => 'Bisnis/Perusahaan', 'institutions' => ['Bisnis/Perusahaan']],
            ['name' => 'Yayasan Pendidikan Alhikmah', 'phone' => '02255591267', 'address' => 'Jl. Terusan Buah Batu No. 61, Bandung', 'email' => 'info@alhikmah.or.id', 'type' => 'Reguler', 'institution' => 'Organisasi/Yayasan', 'institutions' => ['Organisasi/Yayasan']],
            ['name' => 'Putri Maharani', 'phone' => '081355567890', 'address' => 'Jl. Babakan Jeruk No. 12, Bandung', 'email' => 'putri.maharani@gmail.com', 'type' => 'Reguler', 'institution' => 'Masyarakat/Retail', 'institutions' => ['Masyarakat/Retail']],
            ['name' => 'Kantor Kecamatan Sukajadi', 'phone' => '02255502378', 'address' => 'Jl. Sukajadi No. 188, Bandung', 'email' => 'umum@sukajadi.go.id', 'type' => 'Reguler', 'institution' => 'Pemerintahan', 'institutions' => ['Pemerintahan']],
            ['name' => 'PT Batik Arum Nusantara', 'phone' => '027455578901', 'address' => 'Jl. Kusumanegara No. 34, Yogyakarta', 'email' => 'order@batikarum.id', 'type' => 'Reseller', 'institution' => 'Bisnis/Perusahaan', 'institutions' => ['Bisnis/Perusahaan']],
            ['name' => 'Sekolah Dasar Tunas Bangsa', 'phone' => '03155512901', 'address' => 'Jl. Ngagel Jaya Selatan No. 45, Surabaya', 'email' => 'sekolah@sdtunasbangsa.sch.id', 'type' => 'Reguler', 'institution' => 'Sekolah', 'institutions' => ['Sekolah']],
            ['name' => 'Universitas Negeri Sebelas', 'phone' => '02155523012', 'address' => 'Jl. Kampus Baru No. 3, Jakarta Timur', 'email' => 'rektorat@unsbelas.ac.id', 'type' => 'Reguler', 'institution' => 'Universitas', 'institutions' => ['Universitas']],
            ['name' => 'CV Berkah Mandiri Abadi', 'phone' => '02455534123', 'address' => 'Jl. Dr. Cipto No. 112, Semarang', 'email' => 'sales@berkahmandiri.co.id', 'type' => 'Reseller', 'institution' => 'Bisnis/Perusahaan', 'institutions' => ['Bisnis/Perusahaan']],
            ['name' => 'Laila Fitri', 'phone' => '081355578901', 'address' => 'Jl. Setiabudi No. 156, Bandung', 'email' => 'laila.fitri@gmail.com', 'type' => 'Reguler', 'institution' => 'Masyarakat/Retail', 'institutions' => ['Masyarakat/Retail']],
            ['name' => 'Paguyuban Pedagang Pasar Baru', 'phone' => '02155545234', 'address' => 'Jl. Pasar Baru No. 29, Jakarta Pusat', 'email' => 'sekretariat@paguyubanpasarbaru.org', 'type' => 'Reguler', 'institution' => 'Organisasi/Yayasan', 'institutions' => ['Organisasi/Yayasan']],
        ];
    }

    /**
     * @return array{name: string, phone: string, address: string, email: string, type: string, institution: string, institutions: list<string>}
     */
    public static function softDeletedCustomer(): array
    {
        return ['name' => 'CV Arsip Lama Abadi', 'phone' => '02255599999', 'address' => 'Jl. Gardujati No. 71, Bandung', 'email' => 'arsip@arsiplama.id', 'type' => 'Reguler', 'institution' => 'Bisnis/Perusahaan', 'institutions' => ['Bisnis/Perusahaan']];
    }

    /**
     * @return list<array{category: string, description: string, amount: string, payment_method: string}>
     */
    public static function expenseTemplates(): array
    {
        return [
            ['category' => 'Salary', 'description' => 'Gaji karyawan bulanan', 'amount' => '8500000.00', 'payment_method' => 'Transfer'],
            ['category' => 'Supplies', 'description' => 'Pembelian tinta dan kertas operasional', 'amount' => '450000.00', 'payment_method' => 'Transfer'],
            ['category' => 'Maintenance', 'description' => 'Servis rutin printer outdoor dan mesin potong', 'amount' => '750000.00', 'payment_method' => 'Cash'],
            ['category' => 'Utilities', 'description' => 'Listrik dan air studio percetakan', 'amount' => '1200000.00', 'payment_method' => 'Transfer'],
            ['category' => 'Office', 'description' => 'ATK dan perlengkapan kebersihan kantor', 'amount' => '250000.00', 'payment_method' => 'QRIS'],
            ['category' => 'Rent', 'description' => 'Sewa tempat cabang bulanan', 'amount' => '4500000.00', 'payment_method' => 'Transfer'],
            ['category' => 'Transport', 'description' => 'Bensin dan tol kurir pengiriman', 'amount' => '300000.00', 'payment_method' => 'Cash'],
            ['category' => 'Marketing', 'description' => 'Iklan media sosial dan promosi cabang', 'amount' => '600000.00', 'payment_method' => 'QRIS'],
            ['category' => 'Other', 'description' => 'Biaya operasional lainnya', 'amount' => '150000.00', 'payment_method' => 'Cash'],
        ];
    }

    /**
     * @return array<string, array{name: string, address: string, phone: string, is_active: bool, reseller_discount_percent: string, min_dp_percent: string, priority_high_fee_type: string, priority_high_fee_value: string, priority_urgent_fee_type: string, priority_urgent_fee_value: string, receipt_paper_width: string, receipt_header_note: string, receipt_payment_info: string, receipt_terms: string, receipt_footer: string}>
     */
    public static function branches(): array
    {
        $header = 'Terima kasih telah berbelanja di Alja Digital Printing.';
        $payment = 'Transfer BCA 1234567890 / Mandiri 1370012345678 a.n. Alja Digital Printing, atau QRIS di kasir.';
        $terms = 'Barang yang sudah dibayar lunas dapat diambil dengan menunjukan nota. Komplain maksimal 3 hari sejak pengambilan.';
        $footer = 'Alja Digital Printing - Cetak Cepat, Hasil Hebat.';

        return [
            'JKT' => [
                'name' => 'Alja Digital Printing - Pusat Jakarta',
                'address' => 'Jl. Palmerah Barat No. 48, Jakarta Barat',
                'phone' => '021-53661280',
                'is_active' => true,
                'reseller_discount_percent' => '10.00',
                'min_dp_percent' => '50.00',
                'priority_high_fee_type' => 'percent',
                'priority_high_fee_value' => '15.00',
                'priority_urgent_fee_type' => 'percent',
                'priority_urgent_fee_value' => '30.00',
                'receipt_paper_width' => '80mm',
                'receipt_header_note' => $header,
                'receipt_payment_info' => $payment,
                'receipt_terms' => $terms,
                'receipt_footer' => $footer,
            ],
            'BDG' => [
                'name' => 'Alja Digital Printing - Cabang Bandung',
                'address' => 'Jl. Pagarsih No. 112, Astanaanyar, Bandung',
                'phone' => '022-6014420',
                'is_active' => true,
                'reseller_discount_percent' => '10.00',
                'min_dp_percent' => '50.00',
                'priority_high_fee_type' => 'flat',
                'priority_high_fee_value' => '25000.00',
                'priority_urgent_fee_type' => 'flat',
                'priority_urgent_fee_value' => '50000.00',
                'receipt_paper_width' => '80mm',
                'receipt_header_note' => $header,
                'receipt_payment_info' => $payment,
                'receipt_terms' => $terms,
                'receipt_footer' => $footer,
            ],
            'SUB' => [
                'name' => 'Alja Digital Printing - Cabang Surabaya',
                'address' => 'Jl. Semarang No. 76, Bubutan, Surabaya',
                'phone' => '031-5348810',
                'is_active' => true,
                'reseller_discount_percent' => '12.00',
                'min_dp_percent' => '60.00',
                'priority_high_fee_type' => 'percent',
                'priority_high_fee_value' => '10.00',
                'priority_urgent_fee_type' => 'percent',
                'priority_urgent_fee_value' => '25.00',
                'receipt_paper_width' => '58mm',
                'receipt_header_note' => $header,
                'receipt_payment_info' => $payment,
                'receipt_terms' => $terms,
                'receipt_footer' => $footer,
            ],
        ];
    }

    /**
     * The minimal roster (spec §5.2); kept as users() for still-old callers.
     *
     * @return list<array{name: string, email: string, username: string, role: string, branch_code: ?string, phone: string, is_active: bool, must_change_password: bool}>
     */
    public static function users(): array
    {
        return [
            ['name' => 'Bambang Setiawan', 'email' => 'owner@alja.co.id', 'username' => 'owner', 'role' => 'owner', 'branch_code' => null, 'phone' => '081210000001', 'is_active' => true, 'must_change_password' => false],
            ['name' => 'Rangga Prasetyo', 'email' => 'manager@alja.co.id', 'username' => 'manager', 'role' => 'manager', 'branch_code' => 'JKT', 'phone' => '081210000002', 'is_active' => true, 'must_change_password' => false],
            ['name' => 'Siti Rahayu', 'email' => 'cashier@alja.co.id', 'username' => 'cashier', 'role' => 'cashier', 'branch_code' => 'JKT', 'phone' => '081210000003', 'is_active' => true, 'must_change_password' => false],
            ['name' => 'Ayu Lestari', 'email' => 'designer@alja.co.id', 'username' => 'designer', 'role' => 'designer', 'branch_code' => 'JKT', 'phone' => '081210000004', 'is_active' => true, 'must_change_password' => false],
            ['name' => 'Dedi Kurniawan', 'email' => 'production@alja.co.id', 'username' => 'production', 'role' => 'production', 'branch_code' => 'JKT', 'phone' => '081210000005', 'is_active' => true, 'must_change_password' => false],
        ];
    }

    /**
     * @return list<array{name: string, email: string, username: string, role: string, branch_code: ?string, phone: string, is_active: bool, must_change_password: bool}>
     */
    public static function minimalUsers(): array
    {
        return self::users();
    }

    /**
     * @return list<array{name: string, email: string, username: string, role: string, branch_code: ?string, phone: string, is_active: bool, must_change_password: bool}>
     */
    public static function qaUsers(): array
    {
        return [
            ['name' => 'Bambang Setiawan', 'email' => 'owner@alja.test', 'username' => 'qa.owner', 'role' => 'owner', 'branch_code' => null, 'phone' => '081211100001', 'is_active' => true, 'must_change_password' => false],
            ['name' => 'Rina Amelia', 'email' => 'manager.bdg@alja.test', 'username' => 'qa.manager.bdg', 'role' => 'manager', 'branch_code' => 'BDG', 'phone' => '081211100002', 'is_active' => true, 'must_change_password' => false],
            ['name' => 'Rangga Prasetyo', 'email' => 'manager.jkt@alja.test', 'username' => 'qa.manager.jkt', 'role' => 'manager', 'branch_code' => 'JKT', 'phone' => '081211100003', 'is_active' => true, 'must_change_password' => false],
            ['name' => 'Ayu Lestari', 'email' => 'designer1.bdg@alja.test', 'username' => 'qa.designer1.bdg', 'role' => 'designer', 'branch_code' => 'BDG', 'phone' => '081211100004', 'is_active' => true, 'must_change_password' => false],
            ['name' => 'Bimo Prasetyo', 'email' => 'designer2.bdg@alja.test', 'username' => 'qa.designer2.bdg', 'role' => 'designer', 'branch_code' => 'BDG', 'phone' => '081211100005', 'is_active' => true, 'must_change_password' => false],
            ['name' => 'Lina Marlina', 'email' => 'designer.jkt@alja.test', 'username' => 'qa.designer.jkt', 'role' => 'designer', 'branch_code' => 'JKT', 'phone' => '081211100006', 'is_active' => true, 'must_change_password' => false],
            ['name' => 'Siti Rahayu', 'email' => 'cashier.bdg@alja.test', 'username' => 'qa.cashier.bdg', 'role' => 'cashier', 'branch_code' => 'BDG', 'phone' => '081211100007', 'is_active' => true, 'must_change_password' => false],
            ['name' => 'Tono Wijaya', 'email' => 'cashier.jkt@alja.test', 'username' => 'qa.cashier.jkt', 'role' => 'cashier', 'branch_code' => 'JKT', 'phone' => '081211100008', 'is_active' => true, 'must_change_password' => false],
            ['name' => 'Dedi Kurniawan', 'email' => 'production.bdg@alja.test', 'username' => 'qa.production.bdg', 'role' => 'production', 'branch_code' => 'BDG', 'phone' => '081211100009', 'is_active' => true, 'must_change_password' => false],
            ['name' => 'Eko Purnomo', 'email' => 'production.jkt@alja.test', 'username' => 'qa.production.jkt', 'role' => 'production', 'branch_code' => 'JKT', 'phone' => '081211100010', 'is_active' => true, 'must_change_password' => false],
            ['name' => 'Slamet Riyadi', 'email' => 'inactive.sub@alja.test', 'username' => 'qa.inactive.sub', 'role' => 'cashier', 'branch_code' => 'SUB', 'phone' => '081211100011', 'is_active' => false, 'must_change_password' => false],
        ];
    }

    /**
     * @return list<array{name: string, email: string, username: string, role: string, branch_code: ?string, phone: string, is_active: bool, must_change_password: bool}>
     */
    public static function hugeUsers(): array
    {
        $roster = [
            ['Bambang Setiawan', 'owner', 'owner', null, true, false],
            ['Ratna Wijaya', 'owner.finance', 'owner', null, true, false],
            ['Rangga Prasetyo', 'manager.jkt', 'manager', 'JKT', true, false],
            ['Farhan Hidayat', 'manager2.jkt', 'manager', 'JKT', true, false],
            ['Rina Amelia', 'manager.bdg', 'manager', 'BDG', true, false],
            ['Joko Susilo', 'manager.sub', 'manager', 'SUB', true, false],
            ['Siti Rahayu', 'kasir.jkt', 'cashier', 'JKT', true, false],
            ['Maya Kusuma', 'kasir2.jkt', 'cashier', 'JKT', true, false],
            ['Dedi Saputra', 'kasir3.jkt', 'cashier', 'JKT', true, false],
            ['Fitri Handayani', 'kasir.bdg', 'cashier', 'BDG', true, false],
            ['Agus Salim', 'kasir2.bdg', 'cashier', 'BDG', true, false],
            ['Nisa Ramadhani', 'kasir3.bdg', 'cashier', 'BDG', true, false],
            ['Sri Wahyuni', 'kasir.sub', 'cashier', 'SUB', true, false],
            ['Hermawan Prasetyo', 'kasir2.sub', 'cashier', 'SUB', true, false],
            ['Dewi Sartika', 'kasir3.sub', 'cashier', 'SUB', true, false],
            ['Ayu Lestari', 'desainer.jkt', 'designer', 'JKT', true, false],
            ['Rizky Ramadhan', 'desainer2.jkt', 'designer', 'JKT', true, false],
            ['Intan Permata', 'desainer3.jkt', 'designer', 'JKT', true, false],
            ['Yusuf Maulana', 'desainer4.jkt', 'designer', 'JKT', true, false],
            ['Bimo Prasetyo', 'desainer.bdg', 'designer', 'BDG', true, false],
            ['Lina Marlina', 'desainer2.bdg', 'designer', 'BDG', true, false],
            ['Fajar Nugroho', 'desainer3.bdg', 'designer', 'BDG', true, false],
            ['Salsa Putri', 'desainer4.bdg', 'designer', 'BDG', true, false],
            ['Wulan Anggraini', 'desainer.sub', 'designer', 'SUB', true, false],
            ['Hendra Gunawan', 'desainer2.sub', 'designer', 'SUB', true, false],
            ['Citra Dewi', 'desainer3.sub', 'designer', 'SUB', true, false],
            ['Ilham Akbar', 'desainer4.sub', 'designer', 'SUB', true, false],
            ['Dedi Kurniawan', 'produksi.jkt', 'production', 'JKT', true, false],
            ['Bambang Susilo', 'produksi2.jkt', 'production', 'JKT', true, false],
            ['Eko Purnomo', 'produksi3.jkt', 'production', 'JKT', true, false],
            ['Slamet Widodo', 'produksi4.jkt', 'production', 'JKT', true, false],
            ['Ade Firmansyah', 'produksi.bdg', 'production', 'BDG', true, false],
            ['Ujang Supriatna', 'produksi2.bdg', 'production', 'BDG', true, false],
            ['Dadan Ramdani', 'produksi3.bdg', 'production', 'BDG', true, false],
            ['Yayan Suryana', 'produksi4.bdg', 'production', 'BDG', true, false],
            ['Bambang Sutrisno', 'produksi.sub', 'production', 'SUB', true, false],
            ['Andi Kurniawan', 'produksi2.sub', 'production', 'SUB', true, false],
            ['Rudi Hartono', 'produksi3.sub', 'production', 'SUB', true, false],
            ['Wahyu Nugraha', 'produksi4.sub', 'production', 'SUB', true, true],
            ['Mulyono Hartono', 'eks.kasir.sub', 'cashier', 'SUB', false, false],
        ];

        $users = [];
        foreach ($roster as $index => [$name, $username, $role, $branchCode, $isActive, $mustChange]) {
            $users[] = [
                'name' => $name,
                'email' => $username.'@alja.co.id',
                'username' => $username,
                'role' => $role,
                'branch_code' => $branchCode,
                'phone' => sprintf('08122%06d', $index + 1),
                'is_active' => $isActive,
                'must_change_password' => $mustChange,
            ];
        }

        return $users;
    }

    /**
     * Compatibility shim for still-old HugeDatasetSeeder: unique staff names
     * derived from the huge roster.
     *
     * @return list<string>
     */
    public static function staffNames(): array
    {
        return array_column(self::hugeUsers(), 'name');
    }
}
