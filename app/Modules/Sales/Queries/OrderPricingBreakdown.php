<?php

declare(strict_types=1);

namespace App\Modules\Sales\Queries;

use App\Models\Attribute;
use App\Models\Material;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\QuotePricingService;
use App\Support\AttributeQuantities;
use App\Support\Decimal;
use App\Support\MaterialPricing;
use App\Support\PrintingUnits;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

final class OrderPricingBreakdown
{
    public function __construct(private readonly QuotePricingService $pricing = new QuotePricingService) {}

    /**
     * Build a read-only per-order price breakdown from persisted order snapshots.
     *
     * @param  iterable<Order>  $orders
     * @return array<string, array<string, mixed>>
     */
    public function resolveMany(iterable $orders, ?string $branchId): array
    {
        $orderList = [];

        foreach ($orders as $order) {
            $orderList[] = $order;
        }

        $selectedByOrder = [];
        $quantitiesByOrder = [];
        $attributeIds = [];
        $productIds = [];
        $materialIds = [];
        $variantIds = [];
        $bomMaterialIds = [];

        foreach ($orderList as $order) {
            $rawSelected = $order->selected_attributes;
            $selected = [];

            if (is_array($rawSelected)) {
                foreach ($rawSelected as $id) {
                    if (is_string($id) && $id !== '') {
                        $selected[strtolower($id)] = true;
                    }
                }
            }

            $selectedIds = array_keys($selected);
            $selectedByOrder[$order->id] = $selectedIds;
            $quantitiesByOrder[$order->id] = AttributeQuantities::normalize(
                $order->attribute_quantities ?? [],
                $selectedIds
            );
            $attributeIds = array_merge($attributeIds, $selectedIds);

            $product = $order->product;
            if ($product !== null) {
                $productIds[$product->id] = true;

                $materialId = is_string($order->material_id) && $order->material_id !== ''
                    ? strtolower($order->material_id)
                    : null;

                if ($materialId !== null) {
                    $materialIds[$materialId] = true;
                }

                $product->loadMissing('bomItems');

                foreach ($product->bomItems as $bom) {
                    $bomMaterialId = strtolower((string) $bom->material_id);

                    if ($bomMaterialId !== '') {
                        $bomMaterialIds[$bomMaterialId] = true;
                    }
                }
            }

            if (is_string($order->variant_id) && $order->variant_id !== '') {
                $variantIds[strtolower($order->variant_id)] = true;
            }
        }

        $attributeIds = array_values(array_unique($attributeIds));
        $productIds = array_keys($productIds);

        $variants = $variantIds === []
            ? collect()
            : ProductVariant::query()
                ->whereIn('id', array_keys($variantIds))
                ->get()
                ->keyBy(static fn (ProductVariant $variant): string => strtolower($variant->id));

        $attributes = $attributeIds === []
            ? collect()
            : Attribute::query()
                ->withTrashed()
                ->with('material')
                ->whereIn('id', $attributeIds)
                ->get()
                ->keyBy(static fn (Attribute $attribute): string => strtolower($attribute->id));

        $bomMaterials = $bomMaterialIds === []
            ? collect()
            : Material::withTrashed()
                ->whereIn('id', array_keys($bomMaterialIds))
                ->get()
                ->keyBy(static fn (Material $material): string => strtolower((string) $material->id));

        $overrides = [];
        if ($attributeIds !== [] && $productIds !== []) {
            foreach (DB::table('attribute_product')
                ->whereIn('product_id', $productIds)
                ->whereIn('attribute_id', $attributeIds)
                ->get(['product_id', 'attribute_id', 'pricing_unit', 'material_usage_per_unit']) as $pivot) {
                $overrides[$pivot->product_id][strtolower((string) $pivot->attribute_id)] = [
                    'pricing_unit' => $pivot->pricing_unit,
                    'material_usage_per_unit' => $pivot->material_usage_per_unit === null
                        ? null
                        : (string) $pivot->material_usage_per_unit,
                ];
            }
        }

        $materialIdList = array_keys($materialIds);
        $yields = [];

        if ($materialIdList !== [] && $productIds !== []) {
            foreach (DB::table('material_product')
                ->whereIn('product_id', $productIds)
                ->whereIn('material_id', $materialIdList)
                ->get(['product_id', 'material_id', 'yield_quantity']) as $pivot) {
                $yields[$pivot->product_id][strtolower((string) $pivot->material_id)] = $pivot->yield_quantity;
            }
        }

        /** @var array<string, array{price: float, cost: float}> $materialMoney */
        $materialMoney = [];
        $breakdown = [];

        foreach ($orderList as $order) {
            $product = $order->product;
            $selectedIds = $selectedByOrder[$order->id] ?? [];
            $quantities = $quantitiesByOrder[$order->id] ?? [];
            $materialId = is_string($order->material_id) && $order->material_id !== ''
                ? strtolower($order->material_id)
                : null;
            $variantId = is_string($order->variant_id) && $order->variant_id !== ''
                ? strtolower($order->variant_id)
                : null;
            $variant = $variantId === null ? null : $variants->get($variantId);
            $variantName = is_string($order->variant_name) && $order->variant_name !== ''
                ? $order->variant_name
                : $variant?->name;

            if ($materialId !== null && ! array_key_exists($materialId, $materialMoney)) {
                try {
                    $materialMoney[$materialId] = MaterialPricing::effective($materialId, $branchId, true);
                } catch (ModelNotFoundException $exception) {
                    Log::error('Pricing breakdown could not resolve an order material.', [
                        'branch_id' => $branchId,
                        'material_id' => $materialId,
                        'order_id' => $order->id,
                        'user_id' => auth()->id(),
                    ]);
                    $materialMoney[$materialId] = ['price' => 0.0, 'cost' => 0.0];
                }
            }

            $factor = (1.0 - ((float) $order->reseller_discount_percent / 100.0))
                * (1.0 - ((float) $order->quantity_discount_percent / 100.0));
            $legacyChargeMultiplier = $product?->selling_unit === 'm2'
                ? max((float) $order->area * (float) $order->quantity, 1.0)
                : (float) $order->quantity;

            $attributeMaterialCosts = [];

            foreach ($selectedIds as $attributeId) {
                $attribute = $attributes->get($attributeId);

                if (! $attribute instanceof Attribute) {
                    continue;
                }

                $linkedMaterialId = $attribute->material_id;

                if (is_string($linkedMaterialId) && $linkedMaterialId !== '') {
                    $linkedMaterialKey = strtolower($linkedMaterialId);

                    if (! array_key_exists($linkedMaterialKey, $materialMoney)) {
                        try {
                            $materialMoney[$linkedMaterialKey] = MaterialPricing::effective(
                                $linkedMaterialKey,
                                $branchId,
                                true
                            );
                        } catch (ModelNotFoundException $exception) {
                            Log::error('Pricing breakdown could not resolve a linked material.', [
                                'branch_id' => $branchId,
                                'material_id' => $linkedMaterialKey,
                                'attribute_id' => $attribute->id,
                                'user_id' => auth()->id(),
                            ]);
                            $materialMoney[$linkedMaterialKey] = ['price' => 0.0, 'cost' => 0.0];
                        }
                    }

                    $attributeMaterialCosts[$attributeId] = $materialMoney[$linkedMaterialKey]['cost'];
                }
            }

            $sellingUnit = $product?->selling_unit;
            $width = $sellingUnit === 'm2' ? (float) $order->width : 0.0;
            $length = in_array($sellingUnit, ['m2', 'meter_lari'], true) ? (float) $order->length : 0.0;
            $explicitArea = $sellingUnit === 'm2' ? (float) $order->area : null;
            $sides = (int) ($order->sides ?? 1);
            $pageCount = (int) ($order->page_count ?? 1);
            $setupFee = (float) ($order->setup_fee ?? 0);
            $snapshotTierPercent = (float) $order->quantity_discount_percent;
            $isManualPrice = (bool) $order->is_manual_price;
            $rows = [];
            $attributeSum = 0.0;
            $line = null;

            if (! $isManualPrice) {
                try {
                    $tierOverride = null;
                    $chargeMultiplier = $legacyChargeMultiplier;

                    if ($product instanceof Product) {
                        $product->loadMissing(['quantityDiscounts', 'bomItems']);
                        $charge = PrintingUnits::charge(
                            $product,
                            $width,
                            $length,
                            (float) $order->quantity,
                            $explicitArea
                        );
                        $chargeMultiplier = $charge['charge_multiplier'];
                        $resolvedTier = $this->pricing->resolveTier(
                            $product,
                            (float) $order->quantity,
                            $chargeMultiplier
                        );

                        if ($resolvedTier !== null) {
                            $tierOverride = [
                                'min_qty' => $resolvedTier['min_qty'],
                                'tier_basis' => $resolvedTier['tier_basis'],
                                'pricing_mode' => $resolvedTier['pricing_mode'],
                                'discount_percent' => $snapshotTierPercent,
                                'unit_price' => $resolvedTier['pricing_mode'] === 'fixed_unit_price'
                                    ? $resolvedTier['unit_price']
                                    : null,
                            ];
                        } elseif ($snapshotTierPercent > 0.0) {
                            $tierOverride = [
                                'min_qty' => 0,
                                'tier_basis' => 'quantity',
                                'pricing_mode' => 'percent_discount',
                                'discount_percent' => $snapshotTierPercent,
                                'unit_price' => null,
                            ];
                        }
                    }

                    $line = $this->pricing->priceLine([
                        'product' => $product,
                        'material_id' => $materialId,
                        'branch_id' => $branchId,
                        'material_money' => $materialId === null ? null : $materialMoney[$materialId],
                        'material_yield' => $product !== null && $materialId !== null
                            ? ($yields[$product->id][$materialId] ?? null)
                            : null,
                        'attributes' => array_values(array_filter(array_map(
                            static fn (string $id): ?Attribute => $attributes->get($id),
                            $selectedIds
                        ), static fn (?Attribute $attribute): bool => $attribute instanceof Attribute)),
                        'attribute_quantities' => $quantities,
                        'attribute_overrides' => $product === null ? [] : ($overrides[$product->id] ?? []),
                        'attribute_material_costs' => $attributeMaterialCosts,
                        'quantity' => (float) $order->quantity,
                        'area' => $explicitArea,
                        'width' => $width,
                        'length' => $length,
                        'sides' => $sides,
                        'page_count' => $pageCount,
                        'variant' => $variant,
                        'variant_id' => $variantId,
                        'variant_name' => $variantName,
                        'setup_fee' => $setupFee,
                        'reseller_percent' => (float) $order->reseller_discount_percent,
                        'tier_override' => $tierOverride,
                    ]);
                } catch (InvalidArgumentException $exception) {
                    // Legacy orders may carry units that no longer fit their snapshot;
                    // keep the historical receipt readable with the old arithmetic.
                    foreach ($selectedIds as $attributeId) {
                        $attribute = $attributes->get($attributeId);

                        if (! $attribute instanceof Attribute) {
                            continue;
                        }

                        $linkedPrice = is_string($attribute->material_id) && $attribute->material_id !== ''
                            ? ($materialMoney[strtolower($attribute->material_id)]['price'] ?? 0.0)
                            : 0.0;
                        $count = AttributeQuantities::countFor($attributeId, $quantities);
                        $amount = Decimal::money(
                            ((float) $attribute->price + $linkedPrice) * $count * $legacyChargeMultiplier * $factor
                        );
                        $attributeSum += (float) $amount;
                        $rows[] = [
                            'id' => $attribute->id,
                            'name' => $attribute->name,
                            'quantity' => $count,
                            'pricing_unit' => (string) ($attribute->pricing_unit ?: 'per_pcs'),
                            'multiplier' => $legacyChargeMultiplier,
                            'amount' => $amount,
                        ];
                    }
                }
            }

            $lineTotal = (float) $order->subtotal;
            $designFee = (float) ($order->design_fee ?? 0);

            $isStandard = false;
            $historicalDrift = false;
            $productBaseAmount = null;
            $baseUnitPrice = null;
            $chargeMultiplierValue = null;
            $rawUnitsValue = null;
            $chargeUnit = null;
            $bomItems = [];
            $discounts = [];
            $minChargeAdjustmentValue = 0.0;

            if ($isManualPrice) {
                $manualChargeMultiplier = (float) $order->quantity;

                if ($product instanceof Product && $sellingUnit === 'm2') {
                    try {
                        $manualCharge = PrintingUnits::charge(
                            $product,
                            $width,
                            $length,
                            (float) $order->quantity,
                            $explicitArea
                        );
                        $manualChargeMultiplier = (float) $manualCharge['raw_units'];
                    } catch (InvalidArgumentException $exception) {
                        $manualChargeMultiplier = $legacyChargeMultiplier;
                    }
                }

                $rows = [];
                $attributeSum = 0.0;
                $productBaseAmount = Decimal::money(max(0.0, $lineTotal - $designFee - $setupFee));
                $baseUnitPrice = Decimal::money((float) $order->unit_price);
                $chargeMultiplierValue = $manualChargeMultiplier;
                $rawUnitsValue = $manualChargeMultiplier;
                $chargeUnit = (string) ($product?->selling_unit ?: 'pcs');
            } elseif ($line !== null) {
                $resellerPct = (float) $order->reseller_discount_percent;
                $tierPct = (float) $order->quantity_discount_percent;
                $hasPercentDiscount = ($resellerPct > 0.0 || $tierPct > 0.0)
                    && (float) $order->discount_amount > 0.0;
                $grossProductSell = (float) $line['product_sell'];
                $grossBomSell = (float) $line['bom_sell'];
                $minChargeAdjustmentValue = (float) $line['min_charge_adjustment'];

                $grossRows = [];
                $netRows = [];
                $grossAttrSum = 0.0;
                $netAttrSum = 0.0;

                foreach ($line['attribute_charges'] as $charge) {
                    $grossAmount = (float) $charge['sell'];
                    $grossAttrSum += $grossAmount;
                    $netAmount = Decimal::money($grossAmount * $factor);
                    $netAttrSum += (float) $netAmount;
                    $baseRow = [
                        'id' => $charge['id'],
                        'name' => $charge['name'],
                        'quantity' => $charge['quantity'],
                        'pricing_unit' => $charge['pricing_unit'],
                        'multiplier' => $charge['multiplier'],
                    ];
                    $grossRows[] = $baseRow + [
                        'billed_units' => (float) $charge['billed_units'],
                        'unit_price' => (string) $charge['unit_price'],
                        'amount' => $hasPercentDiscount
                            ? (string) $charge['sell']
                            : Decimal::money($grossAmount),
                    ];
                    $netRows[] = $baseRow + [
                        'billed_units' => (float) $charge['billed_units'],
                        'unit_price' => (string) $charge['unit_price'],
                        'amount' => $netAmount,
                    ];
                }

                if ($resellerPct > 0.0 && (float) $line['reseller_discount_amount'] > 0.0) {
                    $discounts[] = [
                        'type' => 'reseller',
                        'label' => 'Diskon Reseller',
                        'percent' => Decimal::money($resellerPct),
                        'amount' => (string) $line['reseller_discount_amount'],
                    ];
                }

                if ($tierPct > 0.0 && (float) $line['tier_discount_amount'] > 0.0) {
                    $discounts[] = [
                        'type' => 'quantity_tier',
                        'label' => 'Diskon Grosir',
                        'percent' => Decimal::money($tierPct),
                        'amount' => (string) $line['tier_discount_amount'],
                    ];
                }

                $totalDiscount = array_sum(array_map(
                    static fn (array $discount): float => (float) $discount['amount'],
                    $discounts
                ));
                $reconstructed = round(
                    $grossProductSell + $grossBomSell + $grossAttrSum - $totalDiscount
                        + $minChargeAdjustmentValue + $designFee + $setupFee,
                    2
                );

                if (abs($reconstructed - $lineTotal) <= 1.00) {
                    $isStandard = true;
                    $rows = $grossRows;
                    $attributeSum = $netAttrSum;
                    $productBase = round(
                        max(0.0, $lineTotal - $grossBomSell - $grossAttrSum + $totalDiscount
                            - $minChargeAdjustmentValue - $designFee - $setupFee),
                        2
                    );
                    $productBaseAmount = Decimal::money($productBase);
                    $baseUnitPrice = (string) $line['effective_unit_sell'];
                    $chargeMultiplierValue = (float) $line['charge_multiplier'];
                    $rawUnitsValue = (float) $line['raw_units'];
                    $chargeUnit = (string) ($product?->selling_unit ?: 'pcs');

                    $bomBreakdown = $line['bom_breakdown'] ?? [];
                    if (is_array($bomBreakdown)) {
                        foreach ($bomBreakdown as $entry) {
                            $bomMaterial = $bomMaterials->get(strtolower((string) $entry['material_id']));
                            $bomItems[] = [
                                'id' => (string) $entry['material_id'],
                                'name' => $bomMaterial instanceof Material ? $bomMaterial->name : 'Bahan tambahan',
                                'quantity' => (float) $entry['quantity'],
                                'unit' => $bomMaterial instanceof Material
                                    && $bomMaterial->unit !== ''
                                    ? $bomMaterial->unit
                                    : 'pcs',
                                'unit_price' => (string) $entry['unit_price'],
                                'amount' => (string) $entry['sell'],
                            ];
                        }
                    }
                } else {
                    $historicalDrift = true;
                    $rows = $netRows;
                    $attributeSum = $netAttrSum;
                    $discounts = [];
                    $bomItems = [];
                    $minChargeAdjustmentValue = 0.0;
                }
            } else {
                $historicalDrift = true;
            }

            $baseAmount = Decimal::money(max(
                0.0,
                $lineTotal - $attributeSum - $designFee - $setupFee
            ));

            $row = [
                'base_amount' => $baseAmount,
                'design_fee' => Decimal::money($designFee),
                'attributes' => $rows,
                'line_total' => Decimal::money($lineTotal),
            ];

            if ($isManualPrice || $isStandard) {
                $row['product_base_amount'] = $productBaseAmount;
                $row['base_unit_price'] = $baseUnitPrice;
                $row['charge_multiplier'] = $chargeMultiplierValue;
                $row['raw_units'] = $rawUnitsValue;
                $row['charge_unit'] = $chargeUnit;
            }

            if ($isManualPrice) {
                $row['is_manual_price'] = true;
            }

            if ($historicalDrift) {
                $row['historical_drift'] = true;
            }

            if ($variantId !== null) {
                $row['variant_id'] = $order->variant_id;
                $row['variant_name'] = $variantName;
            }

            if ($sides === 2) {
                $row['sides'] = 2;
            }

            if ($pageCount !== 1) {
                $row['page_count'] = $pageCount;
            }

            if ($setupFee > 0.0) {
                $row['setup_fee'] = $line !== null
                    ? (string) $line['setup_fee']
                    : Decimal::money($setupFee);
            }

            if ($line !== null && (float) $line['bom_sell'] > 0.0) {
                $row['bom_sell'] = (string) $line['bom_sell'];
            }

            if ($line !== null && (float) $line['bom_cost'] > 0.0) {
                $row['bom_cost'] = (string) $line['bom_cost'];
            }

            if ($isStandard && $bomItems !== []) {
                $row['bom_items'] = $bomItems;
            }

            if ($isStandard && $discounts !== []) {
                $row['discounts'] = $discounts;
            }

            if ($line !== null && (string) $line['tier_pricing_mode'] !== 'percent_discount') {
                $row['tier_pricing_mode'] = (string) $line['tier_pricing_mode'];
            }

            if ($line !== null && $line['min_charge_applied'] === true) {
                $row['min_charge_applied'] = true;
            }

            if ($isStandard && $minChargeAdjustmentValue > 0.0) {
                $row['min_charge_adjustment'] = Decimal::money($minChargeAdjustmentValue);
            }

            if ($line !== null && (string) $line['applied_unit_price'] !== (string) $line['unit_price']) {
                $row['applied_unit_price'] = (string) $line['applied_unit_price'];
            }

            $breakdown[$order->id] = $row;
        }

        return $breakdown;
    }
}
