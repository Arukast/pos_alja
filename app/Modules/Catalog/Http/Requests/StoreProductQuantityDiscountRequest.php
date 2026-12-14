<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Requests;

use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class StoreProductQuantityDiscountRequest extends FormRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();

        if (! $actor instanceof User) {
            return false;
        }

        $productId = $this->input('product_id');
        $product = is_string($productId) && Str::isUuid($productId)
            ? Product::query()->find($productId)
            : null;

        if ($product === null) {
            return $actor->can('manageProductQuantityDiscounts', Product::class) === true;
        }

        return $actor->can('manageProductQuantityDiscounts', $product);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $productId = $this->input('product_id');
        $minQtyRules = ['required', 'integer', 'min:1', 'max:100000'];

        if (is_string($productId) && Str::isUuid($productId)) {
            $minQtyRules[] = Rule::unique('product_quantity_discounts', 'min_qty')
                ->where(fn (Builder $query): Builder => $query->where('product_id', $productId));
        }

        return [
            'product_id' => ['bail', 'required', 'uuid', Rule::exists('products', 'id')->whereNull('deleted_at')],
            'min_qty' => $minQtyRules,
            'discount_percent' => ['required', 'numeric', 'min:0', 'max:100'],
        ];
    }
}
