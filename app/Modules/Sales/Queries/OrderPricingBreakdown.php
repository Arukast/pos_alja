<?php

declare(strict_types=1);

namespace App\Modules\Sales\Queries;

use App\Models\Attribute;
use App\Models\Order;
use App\Support\AttributeQuantities;
use App\Support\Decimal;
use App\Support\MaterialPricing;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Log;

final class OrderPricingBreakdown
{
    /**
     * Build a read-only per-order price breakdown from persisted order snapshots.
     *
     * @param  iterable<Order>  $orders
     * @return array<string, array{
     *     base_amount: string,
     *     attributes: list<array{id: string, name: string, quantity: int, amount: string}>,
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
        }

        $attributeIds = array_values(array_unique($attributeIds));

        $attributes = $attributeIds === []
            ? collect()
            : Attribute::query()
                ->withTrashed()
                ->with('material')
                ->whereIn('id', $attributeIds)
                ->get()
                ->keyBy(static fn (Attribute $attribute): string => strtolower($attribute->id));

        /** @var array<string, array{price: float, cost: float}> $materialMoney */
        $materialMoney = [];
        $breakdown = [];

        foreach ($orderList as $order) {
            $product = $order->product;
            $chargeMultiplier = $product?->selling_unit === 'm2'
                ? max((float) $order->area * (float) $order->quantity, 1.0)
                : (float) $order->quantity;
            $factor = (1.0 - ((float) $order->reseller_discount_percent / 100.0))
                * (1.0 - ((float) $order->quantity_discount_percent / 100.0));

            $rows = [];
            $attributeSum = 0.0;

            foreach ($selectedByOrder[$order->id] ?? [] as $attributeId) {
                $attribute = $attributes->get($attributeId);

                if (! $attribute instanceof Attribute) {
                    continue;
                }

                $materialId = $attribute->material_id;
                $linkedPrice = 0.0;

                if (is_string($materialId) && $materialId !== '') {
                    if (! array_key_exists($materialId, $materialMoney)) {
                        try {
                            $materialMoney[$materialId] = MaterialPricing::effective($materialId, $branchId, true);
                        } catch (ModelNotFoundException $exception) {
                            Log::error('Pricing breakdown could not resolve a linked material.', [
                                'branch_id' => $branchId,
                                'material_id' => $materialId,
                                'attribute_id' => $attribute->id,
                                'user_id' => auth()->id(),
                            ]);
                            $materialMoney[$materialId] = ['price' => 0.0, 'cost' => 0.0];
                        }
                    }

                    $linkedPrice = $materialMoney[$materialId]['price'];
                }

                $quantity = AttributeQuantities::countFor(
                    $attributeId,
                    $quantitiesByOrder[$order->id] ?? []
                );
                $amount = ((float) $attribute->price + $linkedPrice) * $quantity * $chargeMultiplier * $factor;
                $amountString = Decimal::money($amount);
                $attributeSum += (float) $amountString;

                $rows[] = [
                    'id' => $attribute->id,
                    'name' => $attribute->name,
                    'quantity' => $quantity,
                    'amount' => $amountString,
                ];
            }

            $lineTotal = (float) $order->subtotal;
            $breakdown[$order->id] = [
                'base_amount' => Decimal::money(max(0.0, $lineTotal - $attributeSum)),
                'attributes' => $rows,
                'line_total' => Decimal::money($lineTotal),
            ];
        }

        return $breakdown;
    }
}
