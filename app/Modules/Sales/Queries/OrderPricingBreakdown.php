<?php

declare(strict_types=1);

namespace App\Modules\Sales\Queries;

use App\Models\Attribute;
use App\Models\Order;
use App\Services\QuotePricingService;
use App\Support\AttributeQuantities;
use App\Support\Decimal;
use App\Support\MaterialPricing;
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
     * @return array<string, array{
     *     base_amount: string,
     *     design_fee: string,
     *     attributes: list<array{id: string, name: string, quantity: int, pricing_unit: string, multiplier: float, amount: string}>,
     *     line_total: string
     * }>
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
            }
        }

        $attributeIds = array_values(array_unique($attributeIds));
        $productIds = array_keys($productIds);

        $attributes = $attributeIds === []
            ? collect()
            : Attribute::query()
                ->withTrashed()
                ->with('material')
                ->whereIn('id', $attributeIds)
                ->get()
                ->keyBy(static fn (Attribute $attribute): string => strtolower($attribute->id));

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

        $yields = [];
        foreach ($materialIds as $materialId) {
            foreach (DB::table('material_product')
                ->whereIn('product_id', $productIds)
                ->where('material_id', $materialId)
                ->get(['product_id', 'yield_quantity']) as $pivot) {
                $yields[$pivot->product_id][$materialId] = $pivot->yield_quantity;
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
            $chargeMultiplier = $product?->selling_unit === 'm2'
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
                    if (! array_key_exists($linkedMaterialId, $materialMoney)) {
                        try {
                            $materialMoney[$linkedMaterialId] = MaterialPricing::effective(
                                $linkedMaterialId,
                                $branchId,
                                true
                            );
                        } catch (ModelNotFoundException $exception) {
                            Log::error('Pricing breakdown could not resolve a linked material.', [
                                'branch_id' => $branchId,
                                'material_id' => $linkedMaterialId,
                                'attribute_id' => $attribute->id,
                                'user_id' => auth()->id(),
                            ]);
                            $materialMoney[$linkedMaterialId] = ['price' => 0.0, 'cost' => 0.0];
                        }
                    }

                    $attributeMaterialCosts[$attributeId] = $materialMoney[$linkedMaterialId]['cost'];
                }
            }

            $rows = [];
            $attributeSum = 0.0;

            try {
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
                    'area' => $product?->selling_unit === 'm2' ? (float) $order->area : null,
                    'width' => $product?->selling_unit === 'm2' ? (float) $order->width : 0.0,
                    'length' => $product?->selling_unit === 'm2' ? (float) $order->length : 0.0,
                    'reseller_percent' => (float) $order->reseller_discount_percent,
                    'tier_percent' => (float) $order->quantity_discount_percent,
                ]);

                foreach ($line['attribute_charges'] as $charge) {
                    $amount = Decimal::money((float) $charge['sell'] * $factor);
                    $attributeSum += (float) $amount;
                    $rows[] = [
                        'id' => $charge['id'],
                        'name' => $charge['name'],
                        'quantity' => $charge['quantity'],
                        'pricing_unit' => $charge['pricing_unit'],
                        'multiplier' => $charge['multiplier'],
                        'amount' => $amount,
                    ];
                }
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
                        ((float) $attribute->price + $linkedPrice) * $count * $chargeMultiplier * $factor
                    );
                    $attributeSum += (float) $amount;
                    $rows[] = [
                        'id' => $attribute->id,
                        'name' => $attribute->name,
                        'quantity' => $count,
                        'pricing_unit' => (string) ($attribute->pricing_unit ?: 'per_pcs'),
                        'multiplier' => $chargeMultiplier,
                        'amount' => $amount,
                    ];
                }
            }

            $lineTotal = (float) $order->subtotal;
            $designFee = (float) ($order->design_fee ?? 0);

            $breakdown[$order->id] = [
                'base_amount' => Decimal::money(max(0.0, $lineTotal - $attributeSum - $designFee)),
                'design_fee' => Decimal::money($designFee),
                'attributes' => $rows,
                'line_total' => Decimal::money($lineTotal),
            ];
        }

        return $breakdown;
    }
}
