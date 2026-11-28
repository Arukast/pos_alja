<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Attribute;
use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductQuantityDiscount;
use App\Support\AttributeQuantities;
use App\Support\Decimal;
use App\Support\MaterialPricing;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;

final class QuotePricingService
{
    /**
     * Calculate the authoritative quote for a product configuration.
     *
     * base_price = product.price + material money (branch-resolved) + Σ selected active attributes.(price + linked material money (branch-resolved) if any) * count (default 1)
     * reseller%  = customer_type === 'Reseller' ? Branch::find(branch_id)?->getResellerDiscountPercent() ?? 0 : 0
     * base_after_reseller = base_price * (1 - reseller%/100)
     * area = product.selling_unit === 'm2' ? width * length : 0        // reported geometric area; never raised by the floor
     * charge_multiplier = product.selling_unit === 'm2' ? max(area * quantity, 1) : quantity
     * gross_subtotal = base_price * charge_multiplier
     * undiscounted_after_reseller = base_after_reseller * charge_multiplier
     * tier% = highest ProductQuantityDiscount where product_id = … and min_qty <= quantity, else 0
     * subtotal = undiscounted_after_reseller * (1 - tier%/100)
     * unit_cost = product.cost + material money (branch-resolved) + Σ selected active attributes.(cost + linked material money (branch-resolved) if any) * count (default 1)
     * cost = unit_cost * charge_multiplier                              // no discount applied to cost
     * profit = subtotal - cost
     * discount_amount = gross_subtotal - subtotal                      // reseller + tier combined
     * attribute add-ons are part of base_price and inherit charge_multiplier; raw area * quantity stays for stock/audit
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function calculate(array $params): array
    {
        $productId = is_string($params['product_id'] ?? null) && $params['product_id'] !== ''
            ? strtolower($params['product_id'])
            : '';
        $materialId = is_string($params['material_id'] ?? null) && $params['material_id'] !== ''
            ? strtolower($params['material_id'])
            : null;
        $branchId = is_string($params['branch_id'] ?? null) && $params['branch_id'] !== ''
            ? strtolower($params['branch_id'])
            : null;
        $customerType = is_string($params['customer_type'] ?? null) && $params['customer_type'] !== ''
            ? $params['customer_type']
            : 'Reguler';
        $quantity = (float) ($params['quantity'] ?? 1);
        $width = (float) ($params['width'] ?? 0);
        $length = (float) ($params['length'] ?? 0);

        if ($quantity <= 0) {
            throw new InvalidArgumentException('Jumlah harus lebih besar dari nol.');
        }

        $product = Product::query()
            ->when(
                $branchId !== null && $branchId !== 'all',
                fn (Builder $query) => $query->where('branch_id', $branchId)
            )
            ->find($productId);

        if (! $product instanceof Product || ! $product->is_active) {
            throw new InvalidArgumentException('Produk tidak aktif atau tidak ditemukan.');
        }

        $materialPrice = 0.0;
        $materialCost = 0.0;

        if ($materialId !== null) {
            $money = MaterialPricing::effective($materialId, $branchId);
            $materialPrice = $money['price'];
            $materialCost = $money['cost'];
        }

        $selectedIds = $params['selected_attributes'] ?? [];
        $selectedIds = is_array($selectedIds)
            ? array_values(array_unique(array_filter(array_map(
                static fn (mixed $id): ?string => is_string($id) && $id !== '' ? strtolower($id) : null,
                $selectedIds
            ))))
            : [];
        $quantities = AttributeQuantities::normalize($params['attribute_quantities'] ?? [], $selectedIds);

        // Internal allowance lets an unchanged order line keep attributes that have since been deactivated.
        $allowance = $params['inactive_attribute_allowance'] ?? [];
        $allowance = is_array($allowance)
            ? array_values(array_unique(array_filter(array_map(
                static fn (mixed $id): ?string => is_string($id) && $id !== '' ? strtolower($id) : null,
                $allowance
            ))))
            : [];

        $attributes = $selectedIds === []
            ? collect()
            : Attribute::query()
                ->with('material')
                ->whereIn('id', $selectedIds)
                ->where(static function (Builder $query) use ($allowance): void {
                    $query->where('is_active', true)->orWhereIn('id', $allowance);
                })
                ->get();

        if ($attributes->count() !== count($selectedIds)) {
            throw new InvalidArgumentException('Atribut tidak aktif atau tidak ditemukan.');
        }

        $resellerPercent = 0.0;

        if ($customerType === 'Reseller' && $branchId !== null) {
            $branch = Branch::find($branchId);
            $resellerPercent = $branch?->getResellerDiscountPercent() ?? 0.0;
        }

        if ($resellerPercent < 0 || $resellerPercent > 100) {
            throw new InvalidArgumentException('Persentase diskon reseller harus antara 0 dan 100.');
        }

        $tier = ProductQuantityDiscount::query()
            ->where('product_id', $productId)
            ->where('min_qty', '<=', $quantity)
            ->orderByDesc('min_qty')
            ->first();

        $tierPercent = $tier === null ? 0.0 : (float) $tier->discount_percent;

        if ($tierPercent < 0 || $tierPercent > 100) {
            throw new InvalidArgumentException('Persentase diskon jumlah harus antara 0 dan 100.');
        }

        $attributePriceSum = 0.0;
        $attributeCostSum = 0.0;

        foreach ($attributes as $attribute) {
            $count = AttributeQuantities::countFor($attribute->id, $quantities);
            $linkedMaterial = $attribute->material;
            $linkedMoney = $linkedMaterial === null
                ? ['price' => 0.0, 'cost' => 0.0]
                : MaterialPricing::effective($linkedMaterial->id, $branchId);
            $attributePriceSum += ((float) $attribute->price + $linkedMoney['price']) * $count;
            $attributeCostSum += ((float) $attribute->cost + $linkedMoney['cost']) * $count;
        }

        $basePrice = (float) $product->price + $materialPrice + $attributePriceSum;
        $baseAfterReseller = $basePrice * (1.0 - ($resellerPercent / 100.0));
        $unitCost = (float) $product->cost + $materialCost + $attributeCostSum;
        $area = 0.0;
        $chargeMultiplier = $quantity;

        if ($product->selling_unit === 'm2') {
            if ($width <= 0 || $length <= 0) {
                throw new InvalidArgumentException('Lebar dan panjang harus lebih besar dari nol untuk perhitungan luas.');
            }

            $area = $width * $length;
            $chargeMultiplier = max($area * $quantity, 1.0);
        }

        $grossSubtotal = $basePrice * $chargeMultiplier;
        $undiscountedAfterReseller = $baseAfterReseller * $chargeMultiplier;
        $subtotal = $undiscountedAfterReseller * (1.0 - ($tierPercent / 100.0));
        $cost = $unitCost * $chargeMultiplier;
        $profit = $subtotal - $cost;
        $discountAmount = $grossSubtotal - $subtotal;

        return [
            'product_id' => $productId,
            'material_id' => $materialId,
            'customer_type' => $customerType,
            'unit_price' => Decimal::money($baseAfterReseller),
            'unit_cost' => Decimal::money($unitCost),
            'area' => $area,
            'quantity' => $quantity,
            'reseller_discount_percent' => Decimal::money($resellerPercent),
            'quantity_discount_percent' => Decimal::money($tierPercent),
            'discount_amount' => Decimal::money($discountAmount),
            'subtotal' => Decimal::money($subtotal),
            'cost' => Decimal::money($cost),
            'profit' => Decimal::money($profit),
        ];
    }
}
