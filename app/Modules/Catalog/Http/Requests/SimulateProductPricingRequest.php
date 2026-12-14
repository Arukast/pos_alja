<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Requests;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Modules\Catalog\Support\ProductTierRules;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class SimulateProductPricingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manageProducts', $this->route('product')) === true;
    }

    protected function prepareForValidation(): void
    {
        $selected = $this->input('selected_attributes');

        if (is_array($selected)) {
            $this->merge([
                'selected_attributes' => array_map(
                    static fn (mixed $id): mixed => is_string($id) ? strtolower($id) : $id,
                    $selected
                ),
            ]);
        }

        $quantities = $this->input('attribute_quantities');

        if (is_array($quantities)) {
            $this->merge([
                'attribute_quantities' => array_change_key_case($quantities, CASE_LOWER),
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'material_id' => ['bail', 'nullable', 'uuid', 'exists:materials,id'],
            'variant_id' => ['bail', 'nullable', 'uuid', 'exists:product_variants,id'],
            'width' => ['nullable', 'numeric', 'gt:0', 'max:999'],
            'length' => ['nullable', 'numeric', 'gt:0', 'max:999'],
            'sides' => ['sometimes', 'integer', 'in:1,2'],
            'page_count' => ['sometimes', 'integer', 'min:1'],
            'selected_attributes' => ['nullable', 'array'],
            'selected_attributes.*' => ['bail', 'uuid', 'exists:attributes,id'],
            'attribute_quantities' => ['nullable', 'array'],
            'attribute_quantities.*' => ['integer:strict', 'min:1', 'max:1000'],
            'sample_quantities' => ['sometimes', 'array'],
            'sample_quantities.*' => ['integer', 'min:1', 'max:100000'],
            'draft' => ['sometimes', 'array'],
            'draft.price' => ['sometimes', 'numeric', 'min:0'],
            'draft.cost' => ['sometimes', 'numeric', 'min:0'],
            'draft.setup_fee' => ['sometimes', 'numeric', 'min:0'],
            'draft.setup_cost' => ['sometimes', 'numeric', 'min:0'],
            'draft.min_charge_amount' => ['sometimes', 'numeric', 'min:0'],
            'draft.min_charge_unit' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'draft.min_charge_mode' => ['sometimes', 'string', Rule::in(['total', 'per_piece'])],
            'draft.double_sided_price_multiplier' => ['sometimes', 'numeric', 'min:0', 'max:99.9999'],
            'draft.pages_per_sheet' => ['sometimes', 'integer', 'min:1'],
            'draft.tiers' => ['sometimes', 'array'],
            'draft.tiers.*' => ['array'],
            'draft.tiers.*.min_qty' => ['required', 'integer', 'min:1'],
            'draft.tiers.*.tier_basis' => ['required', 'string', Rule::in(['quantity', 'charge_units'])],
            'draft.tiers.*.pricing_mode' => ['required', 'string', Rule::in(['percent_discount', 'fixed_unit_price'])],
            'draft.tiers.*.discount_percent' => ['nullable', 'numeric', 'between:0,100'],
            'draft.tiers.*.unit_price' => ['nullable', 'numeric', 'min:0'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $this->validateAttributeQuantities($validator);
            $this->validateVariant($validator);
            $this->validateDraftTiers($validator);
        });
    }

    private function validateAttributeQuantities(Validator $validator): void
    {
        $quantities = $this->input('attribute_quantities');

        if (! is_array($quantities)) {
            return;
        }

        $selected = $this->input('selected_attributes');
        $selectedIds = is_array($selected)
            ? array_map(
                static fn (mixed $id): string => is_string($id) ? strtolower($id) : '',
                $selected
            )
            : [];

        foreach (array_keys($quantities) as $key) {
            if (! is_string($key) || Str::isUuid($key) !== true) {
                $validator->errors()->add('attribute_quantities', 'Kunci jumlah atribut tidak valid.');

                continue;
            }

            if (! in_array(strtolower($key), $selectedIds, true)) {
                $validator->errors()->add(
                    'attribute_quantities',
                    'Jumlah hanya dapat ditentukan untuk atribut yang dipilih.'
                );
            }
        }
    }

    private function validateVariant(Validator $validator): void
    {
        $product = $this->route('product');

        if (! $product instanceof Product || $validator->errors()->has('variant_id')) {
            return;
        }

        $variantId = $this->input('variant_id');

        if (! is_string($variantId) || $variantId === '' || ! Str::isUuid($variantId)) {
            return;
        }

        $variant = ProductVariant::query()
            ->whereKey($variantId)
            ->where('product_id', $product->id)
            ->first();

        if (! $variant instanceof ProductVariant || ! (bool) $variant->is_active) {
            $validator->errors()->add('variant_id', 'Varian tidak aktif atau tidak ditemukan.');
        }
    }

    private function validateDraftTiers(Validator $validator): void
    {
        $draft = $this->input('draft');

        if (! is_array($draft) || ! array_key_exists('tiers', $draft) || ! is_array($draft['tiers'])) {
            return;
        }

        $normalized = [];

        foreach ($draft['tiers'] as $index => $tier) {
            if (! is_array($tier)) {
                continue;
            }

            $mode = $tier['pricing_mode'] ?? null;
            $basis = $tier['tier_basis'] ?? null;

            if (is_string($mode) && in_array($mode, ['percent_discount', 'fixed_unit_price'], true)) {
                try {
                    ProductTierRules::assertPricingFields([
                        'pricing_mode' => $mode,
                        'tier_basis' => is_string($basis) ? $basis : 'quantity',
                        'discount_percent' => $tier['discount_percent'] ?? null,
                        'unit_price' => $tier['unit_price'] ?? null,
                    ], "draft.tiers.{$index}");
                } catch (ValidationException $exception) {
                    $this->addValidationExceptionErrors($validator, $exception);
                }
            }

            if (is_string($basis) && $basis !== '') {
                $normalized[] = ['tier_basis' => $basis];
            }
        }

        try {
            ProductTierRules::assertConsistency($normalized, 'draft.tiers');
        } catch (ValidationException $exception) {
            $this->addValidationExceptionErrors($validator, $exception);
        }
    }

    private function addValidationExceptionErrors(Validator $validator, ValidationException $exception): void
    {
        foreach ($exception->errors() as $key => $messages) {
            foreach ((array) $messages as $message) {
                $validator->errors()->add((string) $key, (string) $message);
            }
        }
    }
}
