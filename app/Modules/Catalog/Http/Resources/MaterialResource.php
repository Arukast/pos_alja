<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Resources;

use App\Models\Material;
use App\Models\MaterialBranchStock;
use App\Models\User;
use App\Support\Decimal;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Material */
final class MaterialResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $stocks = $this->branchStocks;
        $actor = $request->user();
        $resolvedBranchId = $this->resource->getAttribute('resolved_stock_branch_id');
        $branchFilter = $actor instanceof User
            ? ($actor->role === 'owner'
                ? (is_string($resolvedBranchId) && $resolvedBranchId !== 'all' ? $resolvedBranchId : null)
                : $actor->branch_id)
            : null;

        if ($actor instanceof User && ($branchFilter !== null || $actor->role !== 'owner')) {
            $stocks = $stocks
                ->filter(fn (MaterialBranchStock $stock): bool => $stock->branch_id === $branchFilter)
                ->values();
        }

        $single = $stocks->count() === 1 ? $stocks->first() : null;
        $useBranchMoney = $actor instanceof User
            && ($actor->role !== 'owner' || (is_string($resolvedBranchId) && $resolvedBranchId !== 'all'));

        $price = $useBranchMoney && $single !== null && $single->price !== null
            ? Decimal::money($single->price)
            : Decimal::money($this->price);
        $cost = $useBranchMoney && $single !== null && $single->cost !== null
            ? Decimal::money($single->cost)
            : Decimal::money($this->cost);

        $data = [
            'id' => $this->id,
            'name' => $this->name,
            'type' => $this->type,
            'dimensions' => $this->dimensions,
            'unit' => $this->unit,
            'cost' => $cost,
            'price' => $price,
            'is_active' => (bool) $this->is_active,
            'category' => $this->category ? [
                'id' => $this->category->id,
                'name' => $this->category->name,
                'is_active' => (bool) $this->category->is_active,
            ] : null,
            'current_stock' => $single?->current_stock,
            'min_stock' => $single?->min_stock,
            'is_low_stock' => $resolvedBranchId === 'all' || $single === null
                ? null
                : (float) $single->current_stock <= (float) $single->min_stock,
            'stocks' => $stocks->map(fn (MaterialBranchStock $stock): array => [
                'branch_id' => $stock->branch_id,
                'branch_name' => $stock->branch?->name,
                'current_stock' => $stock->current_stock,
                'min_stock' => $stock->min_stock,
                'price' => $stock->price !== null ? Decimal::money($stock->price) : null,
                'cost' => $stock->cost !== null ? Decimal::money($stock->cost) : null,
                'is_active' => (bool) $stock->is_active,
                'is_low_stock' => (float) $stock->current_stock <= (float) $stock->min_stock,
            ])->values(),
        ];

        if ($actor instanceof User && in_array($actor->role, ['owner', 'manager'], true)) {
            $data['purchase_unit'] = $this->purchase_unit;
            $data['conversion_factor'] = number_format((float) $this->conversion_factor, 4, '.', '');
        }

        return $data;
    }
}
