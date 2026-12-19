<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\InvalidVariantSelectionException;
use App\Models\Attribute;
use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductQuantityDiscount;
use App\Models\ProductVariant;
use App\Support\AttributeQuantities;
use App\Support\Decimal;
use App\Support\MaterialPricing;
use App\Support\PrintingUnits;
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
            ->with(['quantityDiscounts', 'bomItems', 'variants'])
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
        $allowance = $this->normalizeIdList($params['inactive_attribute_allowance'] ?? []);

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

        $variantId = is_string($params['variant_id'] ?? null) && $params['variant_id'] !== ''
            ? strtolower($params['variant_id'])
            : null;
        $variantAllowance = $this->normalizeIdList($params['inactive_variant_allowance'] ?? []);
        $variant = $this->resolveVariant($product, $variantId, $variantAllowance);

        $line = $this->priceLine([
            'product' => $product,
            'material_id' => $materialId,
            'branch_id' => $branchId,
            'attributes' => $attributes,
            'attribute_quantities' => $quantities,
            'quantity' => $quantity,
            'width' => $width,
            'length' => $length,
            'sides' => $params['sides'] ?? null,
            'page_count' => $params['page_count'] ?? null,
            'variant' => $variant,
            'variant_id' => $variantId,
            'variant_name' => $variant?->name,
            'reseller_percent' => $resellerPercent,
            'tiers' => $product->quantityDiscounts,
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
            'quantity_discount_percent' => Decimal::money($line['tier_percent']),
            'gross_sell' => $line['gross_sell'],
            'subtotal' => $line['subtotal'],
            'cost' => $line['cost'],
            'profit' => $line['profit'],
            'discount_amount' => $line['discount_amount'],
            'applied_unit_price' => $line['applied_unit_price'],
            'setup_fee' => $line['setup_fee'],
            'setup_cost' => $line['setup_cost'],
            'bom_sell' => $line['bom_sell'],
            'bom_cost' => $line['bom_cost'],
            'tier_pricing_mode' => $line['tier_pricing_mode'],
            'min_charge_applied' => $line['min_charge_applied'],
            'sides' => $line['sides'],
            'page_count' => $line['page_count'],
            'variant_id' => $line['variant_id'],
            'variant_name' => $line['variant_name'],
        ];
    }

    /**
     * Resolve and validate a product variant, allowing retained inactive variants only when allowlisted.
     *
     * @param  array<array-key, mixed>  $inactiveVariantAllowance
     */
    public function resolveVariant(
        Product $product,
        ?string $variantId,
        array $inactiveVariantAllowance = []
    ): ?ProductVariant {
        $normalizedId = is_string($variantId) && $variantId !== '' ? strtolower($variantId) : null;
        $allowance = $this->normalizeIdList($inactiveVariantAllowance);
        $allowanceSet = array_fill_keys($allowance, true);

        $variants = $product->relationLoaded('variants')
            ? $product->variants
            : $product->variants()->get();
        $byId = [];

        foreach ($variants as $variant) {
            $byId[strtolower($variant->id)] = $variant;
        }

        $hasActiveVariant = false;

        foreach ($byId as $variant) {
            if ($variant->is_active) {
                $hasActiveVariant = true;
                break;
            }
        }

        if ($hasActiveVariant) {
            if ($normalizedId === null) {
                throw new InvalidVariantSelectionException('Varian wajib dipilih untuk produk ini.');
            }

            $variant = $byId[$normalizedId] ?? null;

            if ($variant instanceof ProductVariant) {
                if ($variant->is_active || isset($allowanceSet[$normalizedId])) {
                    return $variant;
                }

                throw new InvalidVariantSelectionException('Varian tidak aktif atau tidak ditemukan.');
            }

            throw new InvalidVariantSelectionException('Varian tidak aktif atau tidak ditemukan.');
        }

        if ($normalizedId === null) {
            return null;
        }

        if (! isset($allowanceSet[$normalizedId])) {
            throw new InvalidVariantSelectionException('Produk ini tidak memiliki varian aktif.');
        }

        $variant = $byId[$normalizedId] ?? null;

        if (! $variant instanceof ProductVariant) {
            throw new InvalidVariantSelectionException('Varian tidak aktif atau tidak ditemukan.');
        }

        return $variant;
    }

    /**
     * Resolve the winning quantity or charge-unit tier for a line.
     *
     * @return array{min_qty: int, tier_basis: string, pricing_mode: string, discount_percent: float, unit_price: float|null}|null
     */
    public function resolveTier(
        Product $product,
        float $quantity,
        float $chargeMultiplier,
        ?iterable $tiers = null
    ): ?array {
        $source = $tiers ?? $product->quantityDiscounts;
        $winner = null;

        foreach ($source as $item) {
            $tier = $this->normalizeTier($item);
            $eligible = ($tier['tier_basis'] === 'quantity' && $tier['min_qty'] <= $quantity)
                || ($tier['tier_basis'] === 'charge_units' && $tier['min_qty'] <= $chargeMultiplier);

            if (! $eligible) {
                continue;
            }

            if ($winner === null || $tier['min_qty'] > $winner['min_qty']) {
                $winner = $tier;
            }
        }

        return $winner;
    }

    /**
     * The single line-pricing calculator shared by quotes and receipt breakdowns.
     *
     * productMaterialUnitSell = product.price * printMultiplier + material.price / yield
     * chargeMultiplier        = raw geometric units with configured minimum floor
     * attribute sell/cost     = attribute price/cost * countFactor * attrMultiplier
     * linked material         = material.cost * effectiveUsage * countFactor * attrMultiplier (cost only)
     * gross -> reseller % -> tier % -> min charge -> setup fee = subtotal; cost is never discounted
     * unit_price = baseAfterReseller / chargeMultiplier
     * applied_unit_price = afterMinCharge / chargeMultiplier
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
        $width = (float) ($input['width'] ?? 0);
        $length = (float) ($input['length'] ?? 0);
        $explicitArea = is_numeric($input['area'] ?? null) ? (float) $input['area'] : null;
        $charge = PrintingUnits::charge($product, $width, $length, $quantity, $explicitArea);
        $area = $charge['area'];
        $rawUnits = $charge['raw_units'];
        $chargeMultiplier = $charge['charge_multiplier'];
        $minUnit = PrintingUnits::minChargeUnit($product);
        $minChargeMode = $product->min_charge_mode ?: 'total';

        $sides = PrintingUnits::effectiveSides($product, $input['sides'] ?? null);
        $pageCount = PrintingUnits::effectivePageCount($product, $input['page_count'] ?? null);
        $sheetsPerUnit = PrintingUnits::sheetsPerUnit($product, $sides, $pageCount);
        $printMultiplier = $sides === 2 ? (float) $product->double_sided_price_multiplier : 1.0;

        $variantInput = $input['variant'] ?? null;
        $variantIdInput = is_string($input['variant_id'] ?? null) && $input['variant_id'] !== ''
            ? strtolower($input['variant_id'])
            : null;
        $variant = $variantInput instanceof ProductVariant ? $variantInput : null;

        if (! $variant instanceof ProductVariant && $variantIdInput !== null) {
            $variant = ProductVariant::query()
                ->where('product_id', $product->id)
                ->whereKey($variantIdInput)
                ->first();
        }

        $variantId = $variant instanceof ProductVariant
            ? strtolower($variant->id)
            : $variantIdInput;
        $variantName = $variant instanceof ProductVariant
            ? $variant->name
            : (is_string($input['variant_name'] ?? null) && $input['variant_name'] !== ''
                ? $input['variant_name']
                : null);
        $variantPriceDelta = $variant instanceof ProductVariant ? (float) $variant->price_delta : 0.0;
        $variantCostDelta = $variant instanceof ProductVariant ? (float) $variant->cost_delta : 0.0;
        $variantMaterialCost = 0.0;

        if ($variant instanceof ProductVariant
            && is_string($variant->material_id)
            && $variant->material_id !== '') {
            $variantMaterialCost = MaterialPricing::effective($variant->material_id, $branchId, true)['cost'] * $quantity;
        }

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

        $tier = null;
        $tierPercent = 0.0;

        if (array_key_exists('tier_override', $input)) {
            $tierOverride = $input['tier_override'];
            $tier = is_array($tierOverride) ? $this->normalizeTier($tierOverride) : null;
        } elseif (array_key_exists('tiers', $input)) {
            $tierSource = $input['tiers'];
            $tier = is_iterable($tierSource)
                ? $this->resolveTier($product, $quantity, $chargeMultiplier, $tierSource)
                : null;
        } elseif (array_key_exists('tier_percent', $input) && $input['tier_percent'] !== null) {
            $tierPercent = (float) $input['tier_percent'];

            if ($tierPercent < 0 || $tierPercent > 100) {
                throw new InvalidArgumentException('Persentase diskon jumlah harus antara 0 dan 100.');
            }

            $tier = [
                'min_qty' => 0,
                'tier_basis' => 'quantity',
                'pricing_mode' => 'percent_discount',
                'discount_percent' => $tierPercent,
                'unit_price' => null,
            ];
        } else {
            $tier = $this->resolveTier($product, $quantity, $chargeMultiplier);
        }

        $tierMode = $tier['pricing_mode'] ?? 'percent_discount';

        if ($tier !== null && $tierMode === 'fixed_unit_price') {
            $tierPercent = 0.0;
            $sheetBaseSell = (float) $tier['unit_price'] * $printMultiplier;
        } else {
            $tierPercent = $tier !== null ? (float) $tier['discount_percent'] : 0.0;

            if ($tierPercent < 0 || $tierPercent > 100) {
                throw new InvalidArgumentException('Persentase diskon jumlah harus antara 0 dan 100.');
            }

            $sheetBaseSell = ((float) $product->price * $printMultiplier) + ($materialMoney['price'] / $yield);
        }

        $effectiveUnitSell = max(0.0, ($sheetBaseSell * $sheetsPerUnit) + $variantPriceDelta);
        $effectiveUnitCost = max(
            0.0,
            (((((float) $product->cost * $printMultiplier) + ($materialMoney['cost'] / $yield)) * $sheetsPerUnit)
                + $variantCostDelta)
        );
        $productSell = $effectiveUnitSell * $chargeMultiplier;
        $productCost = $effectiveUnitCost * $chargeMultiplier;

        $bomSellSum = 0.0;
        $bomCostSum = 0.0;
        $bomBreakdown = [];
        $isAreaOrMeterLari = in_array($product->selling_unit, ['m2', 'meter_lari'], true);

        foreach ($product->bomItems as $bom) {
            $usagePerUnit = (float) $bom->usage_per_unit;
            $bomQty = match ($bom->usage_basis) {
                'per_unit' => $usagePerUnit * ($isAreaOrMeterLari ? $rawUnits : $quantity),
                'per_page' => $usagePerUnit * $pageCount * $quantity,
                'per_sheet' => $usagePerUnit * $sheetsPerUnit * $quantity,
                'flat' => $usagePerUnit,
                default => throw new InvalidArgumentException('Basis penggunaan BOM tidak valid.'),
            };
            $bomMoney = MaterialPricing::effective((string) $bom->material_id, $branchId, true);
            $bomCostSum += $bomMoney['cost'] * $bomQty;

            if ((bool) $bom->include_price && $bomQty > 0.0 && $bomMoney['price'] > 0.0) {
                $bomBreakdown[] = [
                    'material_id' => strtolower((string) $bom->material_id),
                    'quantity' => $bomQty,
                    'unit_price' => Decimal::money($bomMoney['price']),
                    'sell' => Decimal::money($bomMoney['price'] * $bomQty),
                    'cost' => Decimal::money($bomMoney['cost'] * $bomQty),
                ];
            }

            if ((bool) $bom->include_price) {
                $bomSellSum += $bomMoney['price'] * $bomQty;
            }
        }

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
            $attrMultiplier = AttributeQuantities::pricingMultiplier(
                $unit,
                $area,
                $quantity,
                $sheetsPerUnit,
                $minUnit,
                $minChargeMode
            );
            $sell = (float) $attribute->price * $countFactor * $attrMultiplier;
            $cost = (float) $attribute->cost * $countFactor * $attrMultiplier;

            $usage = AttributeQuantities::effectiveUsage(
                $overrideUsage === null ? null : (string) $overrideUsage,
                $attribute->material_usage_per_unit
            );
            $linkedMaterialId = is_string($attribute->material_id) ? $attribute->material_id : null;

            if ($linkedMaterialId !== null && $linkedMaterialId !== '') {
                $materialCost = $materialCosts[$attributeId] ?? null;

                if ($materialCost === null) {
                    try {
                        $materialCost = MaterialPricing::effective($linkedMaterialId, $branchId)['cost'];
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
                'unit_price' => Decimal::money((float) $attribute->price),
                'billed_units' => (float) ($countFactor * $attrMultiplier),
                'sell' => $sellString,
                'cost' => $costString,
            ];
        }

        $grossSell = $productSell + $bomSellSum + $attributeSellSum;
        $resellerPercent = (float) ($input['reseller_percent'] ?? 0);
        $baseAfterReseller = $grossSell * (1.0 - ($resellerPercent / 100.0));
        $discountedSell = $baseAfterReseller * (1.0 - ($tierPercent / 100.0));
        $discountAmount = max(0.0, $grossSell - $discountedSell);

        $minChargeAmount = (float) ($product->min_charge_amount ?? 0);
        $afterMinCharge = $minChargeAmount > 0.0
            ? max($discountedSell, $minChargeAmount)
            : $discountedSell;
        $minChargeApplied = $minChargeAmount > 0.0 && $discountedSell < $minChargeAmount;
        $resellerDiscountAmount = Decimal::money(max(0.0, $grossSell - $baseAfterReseller));
        $tierDiscountAmount = Decimal::money(max(0.0, $baseAfterReseller - $discountedSell));
        $minChargeAdjustment = Decimal::money(
            $minChargeApplied ? max(0.0, $afterMinCharge - $discountedSell) : 0.0
        );

        $setupFee = is_numeric($input['setup_fee'] ?? null)
            ? (float) $input['setup_fee']
            : (float) ($product->setup_fee ?? 0);
        $setupCost = is_numeric($input['setup_cost'] ?? null)
            ? (float) $input['setup_cost']
            : (float) ($product->setup_cost ?? 0);

        $subtotal = $afterMinCharge + $setupFee;
        $cost = $productCost + $bomCostSum + $attributeCostSum + $setupCost + $variantMaterialCost;
        $profit = $subtotal - $cost;
        $unitPrice = $chargeMultiplier > 0.0 ? $baseAfterReseller / $chargeMultiplier : 0.0;
        $appliedUnitPrice = $chargeMultiplier > 0.0 ? $afterMinCharge / $chargeMultiplier : 0.0;
        $unitCost = $chargeMultiplier > 0.0 ? $cost / $chargeMultiplier : 0.0;

        return [
            'product_sell' => Decimal::money($productSell),
            'product_cost' => Decimal::money($productCost),
            'attribute_charges' => $attributeCharges,
            'charge_multiplier' => $chargeMultiplier,
            'gross_sell' => Decimal::money($grossSell),
            'subtotal' => Decimal::money($subtotal),
            'cost' => Decimal::money($cost),
            'profit' => Decimal::money($profit),
            'unit_price' => Decimal::money($unitPrice),
            'unit_cost' => Decimal::money($unitCost),
            'discount_amount' => Decimal::money($discountAmount),
            'area' => $area,
            'applied_unit_price' => Decimal::money($appliedUnitPrice),
            'setup_fee' => Decimal::money($setupFee),
            'setup_cost' => Decimal::money($setupCost),
            'bom_sell' => Decimal::money($bomSellSum),
            'bom_cost' => Decimal::money($bomCostSum),
            'tier_pricing_mode' => $tierMode,
            'tier_percent' => $tierPercent,
            'min_charge_applied' => $minChargeApplied,
            'sides' => $sides,
            'page_count' => $pageCount,
            'variant_id' => $variantId,
            'variant_name' => $variantName,
            'raw_units' => $rawUnits,
            'effective_unit_sell' => Decimal::money($effectiveUnitSell),
            'reseller_discount_amount' => $resellerDiscountAmount,
            'tier_discount_amount' => $tierDiscountAmount,
            'min_charge_adjustment' => $minChargeAdjustment,
            'bom_breakdown' => $bomBreakdown,
        ];
    }

    /**
     * @return array{min_qty: int, tier_basis: string, pricing_mode: string, discount_percent: float, unit_price: float|null}
     */
    private function normalizeTier(mixed $item): array
    {
        if ($item instanceof ProductQuantityDiscount) {
            $minQty = (int) $item->min_qty;
            $basis = (string) ($item->tier_basis ?: 'quantity');
            $mode = (string) ($item->pricing_mode ?: 'percent_discount');
            $percent = (float) $item->discount_percent;
            $unitPrice = $item->unit_price === null ? null : (float) $item->unit_price;
        } elseif (is_array($item)) {
            $minQty = (int) ($item['min_qty'] ?? 0);
            $basis = (string) (($item['tier_basis'] ?? null) ?: 'quantity');
            $mode = (string) (($item['pricing_mode'] ?? null) ?: 'percent_discount');
            $percent = (float) ($item['discount_percent'] ?? 0);
            $rawUnitPrice = $item['unit_price'] ?? null;
            $unitPrice = $rawUnitPrice === null || $rawUnitPrice === '' ? null : (float) $rawUnitPrice;
        } else {
            throw new InvalidArgumentException('Tier diskon tidak valid.');
        }

        if ($percent < 0 || $percent > 100) {
            throw new InvalidArgumentException('Persentase diskon jumlah harus antara 0 dan 100.');
        }

        if ($mode === 'fixed_unit_price' && $unitPrice === null) {
            throw new InvalidArgumentException('Harga satuan tier tetap wajib diisi.');
        }

        return [
            'min_qty' => $minQty,
            'tier_basis' => $basis,
            'pricing_mode' => $mode,
            'discount_percent' => $percent,
            'unit_price' => $unitPrice,
        ];
    }

    /**
     * @return list<string>
     */
    private function normalizeIdList(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map(
            static fn (mixed $id): ?string => is_string($id) && $id !== '' ? strtolower($id) : null,
            $raw
        ))));
    }
}
