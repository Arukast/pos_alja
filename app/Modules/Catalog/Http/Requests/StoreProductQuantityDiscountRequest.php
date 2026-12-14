<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Requests;

use App\Models\Product;
use App\Models\ProductQuantityDiscount;
use App\Models\User;
use App\Modules\Catalog\Support\ProductTierRules;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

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
            'tier_basis' => ['sometimes', 'string', Rule::in(['quantity', 'charge_units'])],
            'pricing_mode' => ['sometimes', 'string', Rule::in(['percent_discount', 'fixed_unit_price'])],
            'discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'unit_price' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $product = $this->resolveProduct();
            $mode = is_string($this->input('pricing_mode')) && $this->input('pricing_mode') !== ''
                ? $this->input('pricing_mode')
                : 'percent_discount';
            $basis = ProductTierRules::effectiveBasis($this->input('tier_basis'), null, 'quantity');

            try {
                ProductTierRules::assertPricingFields([
                    'pricing_mode' => $mode,
                    'tier_basis' => $basis,
                    'discount_percent' => $this->input('discount_percent'),
                    'unit_price' => $this->input('unit_price'),
                ], '');
            } catch (ValidationException $exception) {
                $this->addValidationExceptionErrors($validator, $exception);
            }

            if ($product === null) {
                return;
            }

            $tiers = ProductQuantityDiscount::query()
                ->where('product_id', $product->id)
                ->orderBy('min_qty')
                ->pluck('tier_basis')
                ->filter(static fn (mixed $value): bool => is_string($value) && $value !== '')
                ->map(static fn (string $value): array => ['tier_basis' => $value])
                ->values()
                ->all();
            $tiers[] = ['tier_basis' => $basis];

            try {
                ProductTierRules::assertConsistency($tiers, 'tier_basis');
            } catch (ValidationException $exception) {
                $this->addValidationExceptionErrors($validator, $exception);
            }
        });
    }

    private function resolveProduct(): ?Product
    {
        $productId = $this->input('product_id');

        if (! is_string($productId) || ! Str::isUuid($productId)) {
            return null;
        }

        return Product::query()->find($productId);
    }

    private function addValidationExceptionErrors(Validator $validator, ValidationException $exception): void
    {
        foreach ($exception->errors() as $key => $messages) {
            foreach ((array) $messages as $message) {
                $field = (string) $key;

                if (! $validator->errors()->has($field)) {
                    $validator->errors()->add($field, (string) $message);
                }
            }
        }
    }
}
