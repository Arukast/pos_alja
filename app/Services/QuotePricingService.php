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
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class QuotePricingService
{
    /**
     * Calculate the authoritative quote for a product configuration.
     *
     * Every line is priced by priceLine(); this method only resolves the
     * persisted catalog and discount settings before delegating the math.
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

        $line = $this->priceLine([
            'product' => $product,
            'material_id' => $materialId,
            'branch_id' => $branchId,
            'attributes' => $attributes,
            'attribute_quantities' => $quantities,
            'quantity' => $quantity,
            'width' => $width,
            'length' => $length,
            'reseller_percent' => $resellerPercent,
            'tier_percent' => $tierPercent,
        ]);

        return [
            'product_id' => $productId,
            'material_id' => $materialId,
            'customer_type' => $customerType,
            'product_sell' => $line['product_sell'],
            'product_cost' => $line['product_cost'],
            'attribute_charges' => $line['attribute_charges'],
            'charge_multiplier' => $line['charge_multiplier'],
            'unit_price' => $line['unit_price'],
            'unit_cost' => $line['unit_cost'],
            'area' => $line['area'],
            'quantity' => $quantity,
            'reseller_discount_percent' => Decimal::money($resellerPercent),
            'quantity_discount_percent' => Decimal::money($tierPercent),
            'gross_sell' => $line['gross_sell'],
            'subtotal' => $line['subtotal'],
            'cost' => $line['cost'],
            'profit' => $line['profit'],
            'discount_amount' => $line['discount_amount'],
        ];
    }

    /**
     * The single line-pricing calculator shared by quotes and receipt breakdowns.
     *
     * productMaterialUnitSell = product.price + material.price / yield
     * chargeMultiplier        = max(area * qty, 1) for m2, otherwise qty
     * attribute sell/cost     = attribute price/cost * countFactor * attrMultiplier
     * linked material         = material.cost * effectiveUsage * countFactor * attrMultiplier (cost only)
     * gross -> reseller % -> tier % = subtotal; cost is never discounted
     * unit_price = baseAfterReseller / chargeMultiplier
     * unit_cost  = cost / chargeMultiplier
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function priceLine(array $input): array
    {
        $product = $input['product'] ?? null;

        if (! $product instanceof Product) {
            throw new InvalidArgumentException('Produk tidak ditemukan.');
        }

        $quantity = (float) ($input['quantity'] ?? 1);

        if ($quantity <= 0) {
            throw new InvalidArgumentException('Jumlah harus lebih besar dari nol.');
        }

        $branchId = is_string($input['branch_id'] ?? null) ? $input['branch_id'] : null;
        $isAreaProduct = $product->selling_unit === 'm2';
        $width = (float) ($input['width'] ?? 0);
        $length = (float) ($input['length'] ?? 0);
        $explicitArea = $input['area'] ?? null;
        $area = $isAreaProduct
            ? ($explicitArea === null ? AttributeQuantities::area($width, $length) : (float) $explicitArea)
            : 0.0;

        if ($isAreaProduct && $area <= 0 && $explicitArea === null && ($width <= 0 || $length <= 0)) {
            throw new InvalidArgumentException('Lebar dan panjang harus lebih besar dari nol untuk perhitungan luas.');
        }

        $chargeMultiplier = $this->units($isAreaProduct ? 'per_m2' : 'per_pcs', $area, $quantity);

        $materialId = is_string($input['material_id'] ?? null) && $input['material_id'] !== ''
            ? strtolower($input['material_id'])
            : null;
        $materialMoney = $input['material_money'] ?? null;
        $materialMoney = is_array($materialMoney)
            ? ['price' => (float) ($materialMoney['price'] ?? 0), 'cost' => (float) ($materialMoney['cost'] ?? 0)]
            : ($materialId === null
                ? ['price' => 0.0, 'cost' => 0.0]
                : MaterialPricing::effective($materialId, $branchId));

        $yieldInput = $input['material_yield'] ?? null;
        if ($yieldInput === null && $materialId !== null) {
            $yieldInput = DB::table('material_product')
                ->where('product_id', $product->id)
                ->where('material_id', $materialId)
                ->value('yield_quantity');
        }
        $yield = AttributeQuantities::safeYield($yieldInput === null ? null : (string) $yieldInput);

        $productSell = ((float) $product->price + $materialMoney['price'] / $yield) * $chargeMultiplier;
        $productCost = ((float) $product->cost + $materialMoney['cost'] / $yield) * $chargeMultiplier;

        $quantities = is_array($input['attribute_quantities'] ?? null)
            ? $input['attribute_quantities']
            : [];
        $overrides = $input['attribute_overrides'] ?? null;
        $materialCosts = is_array($input['attribute_material_costs'] ?? null)
            ? $input['attribute_material_costs']
            : [];

        if (! is_array($overrides)) {
            $overrides = [];
            $attributeIds = [];

            foreach ($input['attributes'] ?? [] as $attribute) {
                if ($attribute instanceof Attribute) {
                    $attributeIds[] = $attribute->id;
                }
            }

            if ($attributeIds !== []) {
                foreach (DB::table('attribute_product')
                    ->where('product_id', $product->id)
                    ->whereIn('attribute_id', $attributeIds)
                    ->get(['attribute_id', 'pricing_unit', 'material_usage_per_unit']) as $pivot) {
                    $overrides[strtolower((string) $pivot->attribute_id)] = [
                        'pricing_unit' => $pivot->pricing_unit,
                        'material_usage_per_unit' => $pivot->material_usage_per_unit === null
                            ? null
                            : (string) $pivot->material_usage_per_unit,
                    ];
                }
            }
        }

        $attributeCharges = [];
        $attributeSellSum = 0.0;
        $attributeCostSum = 0.0;

        foreach ($input['attributes'] ?? [] as $attribute) {
            if (! $attribute instanceof Attribute) {
                continue;
            }

            $attributeId = strtolower($attribute->id);
            $override = is_array($overrides[$attributeId] ?? null) ? $overrides[$attributeId] : [];
            $overrideUnit = $override['pricing_unit'] ?? null;
            $overrideUsage = $override['material_usage_per_unit'] ?? null;
            $unit = AttributeQuantities::effectiveUnit(
                is_string($overrideUnit) ? $overrideUnit : null,
                (string) ($attribute->pricing_unit ?: 'per_pcs')
            );

            if ($unit === 'per_m2' && $area <= 0) {
                throw new InvalidArgumentException('Atribut per m2 memerlukan lebar dan panjang.');
            }

            $count = AttributeQuantities::countFor($attributeId, $quantities);
            $countFactor = AttributeQuantities::countFactor($unit, $count);
            $attrMultiplier = $this->units($unit, $area, $quantity);
            $sell = (float) $attribute->price * $countFactor * $attrMultiplier;
            $cost = (float) $attribute->cost * $countFactor * $attrMultiplier;

            $usage = AttributeQuantities::effectiveUsage(
                $overrideUsage === null ? null : (string) $overrideUsage,
                $attribute->material_usage_per_unit
            );
            $materialId = is_string($attribute->material_id) ? $attribute->material_id : null;

            if ($materialId !== null && $materialId !== '') {
                $materialCost = $materialCosts[$attributeId] ?? null;

                if ($materialCost === null) {
                    try {
                        $materialCost = MaterialPricing::effective($materialId, $branchId)['cost'];
                    } catch (ModelNotFoundException) {
                        $materialCost = 0.0;
                    }
                }

                $effectiveUsage = $usage === null ? 1.0 : (float) $usage;
                $cost += (float) $materialCost * $effectiveUsage * $countFactor * $attrMultiplier;
            }

            $sellString = Decimal::money($sell);
            $costString = Decimal::money($cost);
            $attributeSellSum += (float) $sellString;
            $attributeCostSum += (float) $costString;

            $attributeCharges[] = [
                'id' => $attribute->id,
                'name' => $attribute->name,
                'quantity' => $count,
                'pricing_unit' => $unit,
                'multiplier' => $attrMultiplier,
                'sell' => $sellString,
                'cost' => $costString,
            ];
        }

        $grossSell = $productSell + $attributeSellSum;
        $baseAfterReseller = $grossSell * (1.0 - ((float) ($input['reseller_percent'] ?? 0) / 100.0));
        $subtotal = $baseAfterReseller * (1.0 - ((float) ($input['tier_percent'] ?? 0) / 100.0));
        $cost = $productCost + $attributeCostSum;
        $profit = $subtotal - $cost;

        return [
            'product_sell' => Decimal::money($productSell),
            'product_cost' => Decimal::money($productCost),
            'attribute_charges' => $attributeCharges,
            'charge_multiplier' => $chargeMultiplier,
            'gross_sell' => Decimal::money($grossSell),
            'subtotal' => Decimal::money($subtotal),
            'cost' => Decimal::money($cost),
            'profit' => Decimal::money($profit),
            'unit_price' => Decimal::money($baseAfterReseller / $chargeMultiplier),
            'unit_cost' => Decimal::money($cost / $chargeMultiplier),
            'discount_amount' => Decimal::money($grossSell - $subtotal),
            'area' => $area,
        ];
    }

    /**
     * Charge units for one pricing basis; fractional quantities keep their value.
     */
    private function units(string $unit, float $area, float $quantity): float
    {
        if ($quantity === floor($quantity)) {
            return AttributeQuantities::multiplier($unit, $area, (int) $quantity);
        }

        return match ($unit) {
            'per_pcs', 'per_sheet' => $quantity,
            'per_m2' => max($area * $quantity, 1.0),
            'flat' => 1.0,
            default => throw new InvalidArgumentException("Unsupported pricing unit: {$unit}"),
        };
    }
}
