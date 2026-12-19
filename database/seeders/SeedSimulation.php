<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * Deterministic scenario targets for the huge demo seeder.
 */
final class SeedSimulation
{
    private readonly SeededRandom $random;

    /** @var array<string, true> */
    private readonly array $discountIndices;

    /** @var array<string, true> */
    private readonly array $followUpIndices;

    public readonly string $costOverrideCode;

    public readonly string $costOverrideMaterial;

    public readonly string $lowStockCode;

    public readonly string $lowStockMaterial;

    public readonly string $deactivatedAttributeCode;

    public readonly string $deactivatedAttributeName;

    public readonly string $softDeletedProduct;

    public readonly string $softDeletedProductBranchCode;

    public readonly string $discountCode;

    public readonly string $wasteSpikeCode;

    public readonly int $wasteSpikeDay;

    public function __construct(
        private readonly int $days,
        private readonly string $anchorDate,
        int $seed
    ) {
        $this->random = new SeededRandom($seed);
        $branchCodes = array_keys(PrintShopCatalog::branches());

        // Guaranteed below-min stock must use a specialty/low-volume material
        // so it can never drive a ledger balance negative. The designated
        // low-stock material is excluded from the cost-override pool so the
        // WAC purchase/transfer can never raise it back above its minimum.
        $lowStockMaterial = 'Kertas Concorde 220g A3';
        $costOverrideMaterialNames = array_filter(
            array_column(PrintShopCatalog::materials(), 'name'),
            static fn (string $name): bool => $name !== $lowStockMaterial
        );

        $this->costOverrideCode = (string) $this->random()->pick($branchCodes);
        $this->costOverrideMaterial = (string) $this->random()->pick($costOverrideMaterialNames);

        $this->lowStockCode = (string) $this->random()->pick($branchCodes);
        $this->lowStockMaterial = $lowStockMaterial;

        $this->deactivatedAttributeCode = (string) $this->random()->pick($branchCodes);
        $displayAttributeNames = [];
        foreach (PrintShopCatalog::attributes() as $attribute) {
            if ($attribute['type'] === 'display') {
                $displayAttributeNames[$attribute['name']] = true;
            }
        }
        $attributeNames = array_values(array_filter(
            array_column(PrintShopCatalog::attributes(), 'name'),
            static fn (string $name): bool => $name !== 'Laminasi Glossy' && ! isset($displayAttributeNames[$name])
        ));
        $this->deactivatedAttributeName = (string) $this->random()->pick($attributeNames);

        $this->softDeletedProductBranchCode = (string) $this->random()->pick($branchCodes);
        $softDeletePool = [];
        foreach (PrintShopCatalog::products() as $product) {
            if ($product['selling_unit'] === 'meter_lari'
                || $product['variants'] !== []
                || $product['supports_pages'] === true
                || in_array('display', $product['required_attribute_types'], true)
                || in_array($product['name'], ['Neon Box Akrilik Custom', 'Spanduk Flexi China 280g'], true)) {
                continue;
            }
            $softDeletePool[] = $product['name'];
        }
        $this->softDeletedProduct = (string) $this->random()->pick($softDeletePool);
        $this->discountCode = (string) $this->random()->pick($branchCodes);
        $this->wasteSpikeCode = (string) $this->random()->pick($branchCodes);
        $this->wasteSpikeDay = $this->random()->int(0, $this->days - 1);

        $discounts = [];
        $followUps = [];
        foreach ($branchCodes as $code) {
            $discount = $code === $this->discountCode ? 1 : $this->pickIndex(18) + 1;
            $followUp = $this->pickIndex(18) + 1;
            while ($followUp === $discount) {
                $followUp = $this->pickIndex(18) + 1;
            }
            $discounts["{$code}:{$discount}"] = true;
            $followUps["{$code}:{$followUp}"] = true;
        }
        $this->discountIndices = $discounts;
        $this->followUpIndices = $followUps;
    }

    public function startDate(): Carbon
    {
        return Carbon::parse($this->anchorDate)->subDays($this->days - 1);
    }

    public function random(): SeededRandom
    {
        return $this->random;
    }

    public function pick(array $values): mixed
    {
        return $this->random()->pick($values);
    }

    public function pickCustomer(array $customers): array
    {
        $customers = array_values($customers);
        $weights = [];
        foreach (array_keys($customers) as $index) {
            $weights[(string) $index] = $index < 3 ? 5 : 1;
        }

        return $customers[(int) $this->random()->weighted($weights)];
    }

    public function pickProduct(array $products): array
    {
        $products = array_values($products);
        $weights = [];
        foreach (array_keys($products) as $index) {
            $weights[(string) $index] = $index < 5 ? 3 : 1;
        }

        return $products[(int) $this->random()->weighted($weights)];
    }

    public function pickExpense(array $expenses): array
    {
        $expenses = array_values($expenses);
        $weights = [];
        foreach (array_keys($expenses) as $index) {
            $weights[(string) $index] = [30, 25, 20, 15, 10][$index] ?? 1;
        }

        return $expenses[(int) $this->random()->weighted($weights)];
    }

    public function pickStatus(): int
    {
        return (int) $this->random()->weighted(['2' => 73, '1' => 18, '0' => 9]);
    }

    public function pickPaymentMethod(): string
    {
        return $this->random()->weighted(['Cash' => 50, 'Transfer' => 30, 'QRIS' => 20]);
    }

    public function pickSupplier(array $suppliers): string
    {
        return (string) $this->random()->pick($suppliers);
    }

    public function pickIndex(int $count): int
    {
        return $this->random()->int(0, $count - 1);
    }

    public function invoiceNumber(string $code, int $sequence, ?string $ymd = null): string
    {
        return 'INV-'.$code.'-'.($ymd ?? Carbon::parse($this->anchorDate)->format('Ymd'))
            .'-'.str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);
    }

    public function baseStock(string $code, string $materialName): float
    {
        foreach (PrintShopCatalog::materials() as $material) {
            if ($material['name'] !== $materialName) {
                continue;
            }

            if ($code === $this->lowStockCode && $materialName === $this->lowStockMaterial) {
                return (float) $material['min_stock'] - 1;
            }

            return (float) $material['current_stock'];
        }

        throw new InvalidArgumentException("Unknown material: {$materialName}");
    }

    public function purchaseUnitCost(string $code, string $materialName, float $globalCost): float
    {
        return $code === $this->costOverrideCode && $materialName === $this->costOverrideMaterial
            ? round($globalCost * 1.12, 2)
            : $globalCost;
    }

    public function invoiceDiscount(string $code, int $inv): float
    {
        return isset($this->discountIndices["{$code}:{$inv}"]) ? 0.10 : 0.00;
    }

    public function hasFollowUpSettlement(string $code, int $inv): bool
    {
        return isset($this->followUpIndices["{$code}:{$inv}"]);
    }

    public function isDeactivatedAttribute(string $code, string $name): bool
    {
        return $code === $this->deactivatedAttributeCode && $name === $this->deactivatedAttributeName;
    }

    public function isSoftDeletedProduct(string $name, ?string $branchCode = null): bool
    {
        return $name === $this->softDeletedProduct
            && ($branchCode === null || $branchCode === $this->softDeletedProductBranchCode);
    }

    public function wasteChance(string $code, int $day): int
    {
        return $code === $this->wasteSpikeCode && $day === $this->wasteSpikeDay ? 35 : 3;
    }
}
