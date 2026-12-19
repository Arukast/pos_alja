<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Requests;

use App\Models\Material;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductQuantityDiscount;
use App\Models\ProductVariant;
use App\Models\User;
use App\Modules\Catalog\Support\ProductTierRules;
use App\Support\ProductSellingUnit;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

final class UpdateProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manageProducts', $this->route('product') ?? Product::class) === true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $product = $this->route('product');
        $product = $product instanceof Product ? $product : null;
        $actor = $this->user();

        $effectiveMaterialIds = is_array($this->input('material_ids'))
            ? $this->input('material_ids')
            : ($product?->materials()->pluck('materials.id')->all() ?? []);
        $effectiveAttributeIds = is_array($this->input('attribute_ids'))
            ? $this->input('attribute_ids')
            : ($product?->compatibleAttributes()->pluck('attribute_product.attribute_id')->all() ?? []);

        $requestedBranch = $this->input('branch_id');
        if ($actor instanceof User && $actor->role === 'owner') {
            $targetBranchId = is_string($requestedBranch) && $requestedBranch !== ''
                ? $requestedBranch
                : $product?->branch_id;
        } else {
            $targetBranchId = $actor instanceof User && $actor->branch_id !== null
                ? $actor->branch_id
                : $product?->branch_id;
        }

        return [
            'name' => ['required', 'string', 'max:255'],
            'branch_id' => ['sometimes', 'bail', 'uuid', Rule::exists('branches', 'id')->whereNull('deleted_at')],
            'sku' => [
                'nullable',
                'string',
                'max:64',
                function (string $attribute, mixed $value, Closure $fail) use ($targetBranchId, $product): void {
                    if (! is_string($value) || $value === '' || ! is_string($targetBranchId) || ! Str::isUuid($targetBranchId)) {
                        return;
                    }

                    $query = Product::query()
                        ->where('branch_id', $targetBranchId)
                        ->where('sku', $value)
                        ->whereNull('deleted_at');

                    if ($product !== null) {
                        $query->whereKeyNot($product->id);
                    }

                    if ($query->exists()) {
                        $fail('SKU sudah digunakan di cabang ini.');
                    }
                },
            ],
            'product_category_id' => [
                'bail',
                'required',
                'uuid',
                'exists:product_categories,id',
                function (string $attribute, mixed $value, Closure $fail) use ($product): void {
                    if (! is_string($value) || ! Str::isUuid($value)) {
                        return;
                    }

                    if ($product !== null && (string) $product->product_category_id === $value) {
                        return;
                    }

                    $category = ProductCategory::query()->find($value);

                    if ($category !== null && ! (bool) $category->is_active) {
                        $fail('Kategori produk tidak aktif.');
                    }
                },
            ],
            'selling_unit' => ['sometimes', 'required', 'string', Rule::in(ProductSellingUnit::VALUES)],
            'price' => ['sometimes', 'numeric', 'min:0', 'max:9999999999.99'],
            'cost' => ['sometimes', 'numeric', 'min:0', 'max:9999999999.99'],
            'estimated_lead_hours' => ['nullable', 'integer', 'min:0', 'max:65535'],
            'fixed_roll_width' => ['nullable', 'numeric', 'gt:0', 'max:20'],
            'min_charge_unit' => ['nullable', 'numeric', 'min:0', 'max:999999.9999'],
            'min_charge_mode' => ['sometimes', 'string', Rule::in(['total', 'per_piece'])],
            'min_charge_amount' => ['sometimes', 'numeric', 'min:0', 'max:9999999999.99'],
            'setup_fee' => ['sometimes', 'numeric', 'min:0', 'max:9999999999.99'],
            'setup_cost' => ['sometimes', 'numeric', 'min:0', 'max:9999999999.99'],
            'supports_double_sided' => ['sometimes', 'boolean'],
            'double_sided_price_multiplier' => ['sometimes', 'numeric', 'min:0', 'max:99.9999'],
            'supports_pages' => ['sometimes', 'boolean'],
            'default_pages' => ['sometimes', 'integer', 'min:1'],
            'pages_per_sheet' => ['sometimes', 'integer', 'min:1'],
            'is_active' => ['sometimes', 'boolean'],
            'requires_material' => ['sometimes', 'boolean'],
            'requires_design' => ['sometimes', 'boolean'],
            'uses_attributes' => ['sometimes', 'boolean'],
            'material_ids' => ['sometimes', 'array'],
            'material_ids.*' => ['bail', 'uuid', 'distinct', Rule::exists('materials', 'id')->whereNull('deleted_at')],
            'attribute_type_ids' => ['sometimes', 'array'],
            'attribute_type_ids.*' => ['bail', 'uuid', 'distinct', 'exists:attribute_types,id'],
            'required_attribute_type_ids' => ['sometimes', 'array'],
            'required_attribute_type_ids.*' => ['bail', 'uuid', 'distinct', 'exists:attribute_types,id'],
            'attribute_ids' => ['sometimes', 'array'],
            'attribute_ids.*' => ['bail', 'uuid', 'distinct', Rule::exists('attributes', 'id')->whereNull('deleted_at')],
            'bom_items' => ['sometimes', 'array'],
            'bom_items.*' => ['array'],
            'bom_items.*.material_id' => [
                'bail',
                'required',
                'uuid',
                'distinct',
                Rule::exists('materials', 'id')->whereNull('deleted_at'),
            ],
            'bom_items.*.usage_per_unit' => ['required', 'numeric', 'gt:0', 'max:99999999.9999'],
            'bom_items.*.usage_basis' => ['sometimes', 'string', Rule::in(['per_unit', 'per_page', 'per_sheet', 'flat'])],
            'bom_items.*.include_price' => ['sometimes', 'boolean'],
            'variants' => ['sometimes', 'array'],
            'variants.*' => ['array'],
            'variants.*.id' => [
                'bail',
                'sometimes',
                'nullable',
                'uuid',
                function (string $attribute, mixed $value, Closure $fail) use ($product): void {
                    if (! is_string($value) || ! Str::isUuid($value)) {
                        return;
                    }

                    $owned = $product !== null && ProductVariant::query()
                        ->whereKey($value)
                        ->where('product_id', $product->id)
                        ->exists();

                    if (! $owned) {
                        $fail('Varian tidak ditemukan pada produk ini.');
                    }
                },
            ],
            'variants.*.name' => ['required', 'string', 'max:120', 'distinct'],
            'variants.*.sku' => ['nullable', 'string', 'max:64'],
            'variants.*.price_delta' => ['sometimes', 'numeric', 'between:-9999999999.99,9999999999.99'],
            'variants.*.cost_delta' => ['sometimes', 'numeric', 'between:-9999999999.99,9999999999.99'],
            'variants.*.material_id' => ['bail', 'nullable', 'uuid', Rule::exists('materials', 'id')->whereNull('deleted_at')],
            'variants.*.sort_order' => ['sometimes', 'integer'],
            'variants.*.is_active' => ['sometimes', 'boolean'],
            'material_yields' => ['sometimes', 'array'],
            'material_yields.*' => ['array'],
            'material_yields.*.material_id' => [
                'bail',
                'required',
                'uuid',
                'distinct',
                Rule::in($effectiveMaterialIds),
            ],
            'material_yields.*.yield_quantity' => ['required', 'numeric', 'gt:0', 'max:100000'],
            'attribute_overrides' => [
                'sometimes',
                'array',
                function (string $attribute, mixed $value, Closure $fail) use ($effectiveAttributeIds): void {
                    if (is_array($value) && $value !== [] && $effectiveAttributeIds === []) {
                        $fail('Override atribut memerlukan daftar atribut yang dipilih secara eksplisit.');
                    }
                },
            ],
            'attribute_overrides.*' => ['array'],
            'attribute_overrides.*.attribute_id' => [
                'bail',
                'required',
                'uuid',
                'distinct',
                Rule::in($effectiveAttributeIds),
            ],
            'attribute_overrides.*.pricing_unit' => [
                'nullable',
                Rule::in(['per_pcs', 'per_m2', 'per_sheet', 'flat']),
            ],
            'attribute_overrides.*.material_usage_per_unit' => ['nullable', 'numeric', 'min:0', 'max:99999999.9999'],
            'tiers' => ['sometimes', 'array'],
            'tiers.*' => ['array'],
            'tiers.*.min_qty' => ['required', 'integer', 'min:1', 'max:100000', 'distinct'],
            'tiers.*.tier_basis' => ['sometimes', 'string', Rule::in(['quantity', 'charge_units'])],
            'tiers.*.pricing_mode' => ['sometimes', 'string', Rule::in(['percent_discount', 'fixed_unit_price'])],
            'tiers.*.discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'tiers.*.unit_price' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'],
            'tiers.*.id' => [
                'bail',
                'sometimes',
                'uuid',
                'distinct',
                function (string $attribute, mixed $value, Closure $fail) use ($product): void {
                    if (! is_string($value) || ! Str::isUuid($value)) {
                        return;
                    }

                    $owned = $product instanceof Product && ProductQuantityDiscount::query()
                        ->whereKey($value)
                        ->where('product_id', $product->id)
                        ->exists();

                    if (! $owned) {
                        $fail('Tier tidak ditemukan pada produk ini.');
                    }
                },
            ],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $this->validateConditionalRollWidth($validator);
            $this->validateRequiredAttributeTypes($validator);
            $this->validateTiers($validator);
        });
    }

    private function validateConditionalRollWidth(Validator $validator): void
    {
        $product = $this->routeProduct();
        $input = $this->all();
        $sellingUnit = is_string($this->input('selling_unit')) && $this->input('selling_unit') !== ''
            ? $this->input('selling_unit')
            : $product?->selling_unit;

        if ($sellingUnit !== 'meter_lari') {
            return;
        }

        $mainMaterialIds = array_key_exists('material_ids', $input) && is_array($input['material_ids'])
            ? array_values(array_filter(
                $input['material_ids'],
                static fn (mixed $id): bool => is_string($id) && Str::isUuid($id)
            ))
            : ($product?->materials()->pluck('materials.id')->all() ?? []);

        $bomMaterialIds = array_key_exists('bom_items', $input) && is_array($input['bom_items'])
            ? collect($input['bom_items'])
                ->filter(static fn (mixed $item): bool => is_array($item))
                ->map(static fn (array $item): mixed => $item['material_id'] ?? null)
                ->filter(static fn (mixed $id): bool => is_string($id) && Str::isUuid($id))
                ->values()
                ->all()
            : ($product?->bomItems()->pluck('material_id')->all() ?? []);

        if (! $this->hasM2Material(array_merge($mainMaterialIds, $bomMaterialIds))) {
            return;
        }

        $fixedRollWidth = array_key_exists('fixed_roll_width', $input)
            ? $input['fixed_roll_width']
            : $product?->fixed_roll_width;

        if ($fixedRollWidth === null || $fixedRollWidth === '') {
            $validator->errors()->add(
                'fixed_roll_width',
                'Lebar roll tetap wajib diisi untuk satuan meter lari dengan bahan m2.'
            );
        }
    }

    private function validateRequiredAttributeTypes(Validator $validator): void
    {
        $input = $this->all();

        if (! array_key_exists('required_attribute_type_ids', $input)
            || ! is_array($input['required_attribute_type_ids'])
        ) {
            return;
        }

        $product = $this->routeProduct();
        $finalTypeIds = array_key_exists('attribute_type_ids', $input) && is_array($input['attribute_type_ids'])
            ? $input['attribute_type_ids']
            : ($product?->attributeTypes()->pluck('attribute_type_product.attribute_type_id')->all() ?? []);
        $finalTypeIdStrings = array_map('strval', $finalTypeIds);

        foreach ($input['required_attribute_type_ids'] as $requiredTypeId) {
            if (! is_string($requiredTypeId) || ! in_array($requiredTypeId, $finalTypeIdStrings, true)) {
                $validator->errors()->add(
                    'required_attribute_type_ids',
                    'Tipe atribut wajib harus termasuk tipe atribut produk.'
                );

                return;
            }
        }
    }

    private function validateTiers(Validator $validator): void
    {
        $tiers = $this->input('tiers');

        if (! is_array($tiers)) {
            return;
        }

        $product = $this->routeProduct();
        $existing = $product !== null
            ? ProductQuantityDiscount::query()
                ->where('product_id', $product->id)
                ->get()
                ->keyBy('id')
            : collect();
        $defaultBasis = $product !== null ? ProductTierRules::defaultBasis($product) : 'quantity';
        $normalized = [];

        foreach (array_values($tiers) as $index => $tier) {
            if (! is_array($tier)) {
                continue;
            }

            $id = is_string($tier['id'] ?? null) && $tier['id'] !== '' ? $tier['id'] : null;
            $row = $id !== null ? $existing->get($id) : null;
            $mode = is_string($tier['pricing_mode'] ?? null) && $tier['pricing_mode'] !== ''
                ? $tier['pricing_mode']
                : ($row?->pricing_mode ?: 'percent_discount');
            $basis = is_string($tier['tier_basis'] ?? null) && $tier['tier_basis'] !== ''
                ? $tier['tier_basis']
                : ($row?->tier_basis ?: $defaultBasis);

            $discountPercent = array_key_exists('discount_percent', $tier)
                && $tier['discount_percent'] !== null
                && $tier['discount_percent'] !== ''
                ? $tier['discount_percent']
                : $row?->discount_percent;
            $unitPrice = array_key_exists('unit_price', $tier)
                && $tier['unit_price'] !== null
                && $tier['unit_price'] !== ''
                ? $tier['unit_price']
                : $row?->unit_price;

            try {
                ProductTierRules::assertPricingFields([
                    'pricing_mode' => $mode,
                    'tier_basis' => $basis,
                    'discount_percent' => $discountPercent,
                    'unit_price' => $unitPrice,
                ], "tiers.{$index}");
            } catch (ValidationException $exception) {
                $this->addValidationExceptionErrors($validator, $exception);
            }

            $normalized[] = ['tier_basis' => $basis];
        }

        try {
            ProductTierRules::assertConsistency($normalized, 'tiers');
        } catch (ValidationException $exception) {
            $this->addValidationExceptionErrors($validator, $exception);
        }
    }

    /**
     * @param  list<string>  $materialIds
     */
    private function hasM2Material(array $materialIds): bool
    {
        $materialIds = array_values(array_filter(
            array_unique($materialIds),
            static fn (string $id): bool => Str::isUuid($id)
        ));

        if ($materialIds === []) {
            return false;
        }

        return Material::withTrashed()
            ->whereIn('id', $materialIds)
            ->where('unit', 'm2')
            ->exists();
    }

    private function routeProduct(): ?Product
    {
        $product = $this->route('product');

        return $product instanceof Product ? $product : null;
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
