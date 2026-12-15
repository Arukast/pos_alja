<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Requests;

use App\Models\Product;
use App\Models\ProductQuantityDiscount;
use App\Models\User;
use App\Modules\Catalog\Support\ProductTierRules;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

final class UpdateProductQuantityDiscountRequest extends FormRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();
        $tier = $this->route('tier');

        if (! $actor instanceof User || ! $tier instanceof ProductQuantityDiscount) {
            return false;
        }

        $product = Product::withTrashed()->find($tier->product_id);

        return $product !== null && $actor->can('manageProductQuantityDiscounts', $product);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $tier = $this->route('tier');

        return [
            'min_qty' => [
                'required',
                'integer',
                'min:1',
                'max:100000',
                Rule::unique('product_quantity_discounts', 'min_qty')
                    ->where(fn (Builder $query): Builder => $query->where(
                        'product_id',
                        $tier instanceof ProductQuantityDiscount ? $tier->product_id : null
                    ))
                    ->ignore($tier instanceof ProductQuantityDiscount ? $tier->id : null),
            ],
            'tier_basis' => ['sometimes', 'string', Rule::in(['quantity', 'charge_units'])],
            'pricing_mode' => ['sometimes', 'string', Rule::in(['percent_discount', 'fixed_unit_price'])],
            'discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'unit_price' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $tier = $this->route('tier');

            if (! $tier instanceof ProductQuantityDiscount) {
                return;
            }

            $product = Product::withTrashed()->find($tier->product_id);
            $defaultBasis = $product !== null ? ProductTierRules::defaultBasis($product) : 'quantity';
            $mode = $this->submittedString('pricing_mode')
                ?? (filled($tier->pricing_mode) ? $tier->pricing_mode : 'percent_discount');
            $basis = ProductTierRules::effectiveBasis($this->input('tier_basis'), $tier, $defaultBasis);
            $discountPercent = $this->hasSubmittedValue('discount_percent')
                ? $this->input('discount_percent')
                : $tier->discount_percent;
            $unitPrice = $this->hasSubmittedValue('unit_price')
                ? $this->input('unit_price')
                : $tier->unit_price;

            try {
                ProductTierRules::assertPricingFields([
                    'pricing_mode' => $mode,
                    'tier_basis' => $basis,
                    'discount_percent' => $discountPercent,
                    'unit_price' => $unitPrice,
                ], '');
            } catch (ValidationException $exception) {
                $this->addValidationExceptionErrors($validator, $exception);
            }

            $others = ProductQuantityDiscount::query()
                ->where('product_id', $tier->product_id)
                ->whereKeyNot($tier->id)
                ->orderBy('min_qty')
                ->pluck('tier_basis')
                ->filter(static fn (mixed $value): bool => is_string($value) && $value !== '')
                ->map(static fn (string $value): array => ['tier_basis' => $value])
                ->values()
                ->all();
            $others[] = ['tier_basis' => $basis];

            try {
                ProductTierRules::assertConsistency($others, 'tier_basis');
            } catch (ValidationException $exception) {
                $this->addValidationExceptionErrors($validator, $exception);
            }
        });
    }

    private function submittedString(string $key): ?string
    {
        $value = $this->input($key);

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function hasSubmittedValue(string $key): bool
    {
        if (! $this->exists($key)) {
            return false;
        }

        $value = $this->input($key);

        return $value !== null && $value !== '';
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
