<?php

declare(strict_types=1);

namespace App\Modules\Sales\Http\Requests;

use App\Models\Attribute;
use App\Models\Invoice;
use App\Models\Product;
use App\Support\AttributeQuantities;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class QuoteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('createQuote', Invoice::class) === true;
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
            'product_id' => ['bail', 'required', 'uuid', 'exists:products,id'],
            'material_id' => ['bail', 'nullable', 'uuid', 'exists:materials,id'],
            'variant_id' => ['bail', 'nullable', 'uuid', 'exists:product_variants,id'],
            'sides' => ['sometimes', 'nullable', 'integer', 'in:1,2'],
            'page_count' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'selected_attributes' => ['nullable', 'array'],
            'selected_attributes.*' => ['bail', 'uuid', 'exists:attributes,id'],
            'attribute_quantities' => ['nullable', 'array'],
            'attribute_quantities.*' => ['integer:strict', 'min:1', 'max:1000'],
            'quantity' => ['required', 'numeric', 'gt:0', 'max:100000'],
            'width' => ['nullable', 'numeric', 'gt:0', 'max:999'],
            'length' => ['nullable', 'numeric', 'gt:0', 'max:999'],
            'customer_type' => ['nullable', 'string', 'max:50'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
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

                if (! in_array($key, $selectedIds, true)) {
                    $validator->errors()->add(
                        'attribute_quantities',
                        'Jumlah hanya dapat ditentukan untuk atribut yang dipilih.'
                    );
                }
            }
        });

        $validator->after(function (Validator $validator): void {
            $productId = $this->input('product_id');

            if (! is_string($productId) || ! Str::isUuid($productId)) {
                return;
            }

            $product = Product::query()->find($productId);

            if ($product === null) {
                return;
            }

            $material = $this->input('material_id');
            $hasMaterial = is_string($material) && $material !== '';

            if ($product->requires_material && ! $hasMaterial) {
                $validator->errors()->add('material_id', 'Bahan wajib dipilih untuk produk ini.');
            }

            if (! $product->requires_material && $hasMaterial) {
                $validator->errors()->add('material_id', 'Produk ini tidak menggunakan bahan.');
            }
        });

        $validator->after(function (Validator $validator): void {
            $productId = $this->input('product_id');

            if (! is_string($productId) || ! Str::isUuid($productId)) {
                return;
            }

            $product = Product::query()->find($productId);

            if ($product === null) {
                return;
            }

            if ($product->selling_unit === 'm2') {
                $area = (float) $this->input('width') * (float) $this->input('length');
            } elseif ($product->selling_unit === 'meter_lari') {
                $rollWidth = $product->fixed_roll_width;
                $area = $rollWidth === null
                    ? 0.0
                    : round((float) $this->input('length') * (float) $rollWidth, 4);
            } else {
                $area = 0.0;
            }

            if ($area > 0) {
                return;
            }

            $selected = $this->input('selected_attributes');

            if (! is_array($selected) || $selected === []) {
                return;
            }

            $ids = array_values(array_filter(array_map(
                static fn (mixed $id): ?string => is_string($id) && Str::isUuid($id) ? strtolower($id) : null,
                $selected
            )));

            if ($ids === []) {
                return;
            }

            $overrides = DB::table('attribute_product')
                ->where('product_id', $productId)
                ->whereIn('attribute_id', $ids)
                ->pluck('pricing_unit', 'attribute_id');

            foreach (Attribute::query()->whereIn('id', $ids)->get(['id', 'pricing_unit']) as $attribute) {
                $override = $overrides->get(strtolower($attribute->id));
                $unit = AttributeQuantities::effectiveUnit(
                    is_string($override) ? $override : null,
                    (string) ($attribute->pricing_unit ?: 'per_pcs')
                );

                if ($unit === 'per_m2') {
                    $validator->errors()->add(
                        'selected_attributes',
                        'Atribut per m2 memerlukan lebar dan panjang.'
                    );

                    return;
                }
            }
        });
    }
}
