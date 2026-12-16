<?php

declare(strict_types=1);

namespace App\Modules\Sales\Http\Requests;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Product;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class StoreInvoiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Invoice::class) === true;
    }

    protected function prepareForValidation(): void
    {
        $items = $this->input('items');

        if (! is_array($items)) {
            return;
        }

        foreach ($items as $index => $item) {
            if (! is_array($item) || ! is_array($item['attribute_quantities'] ?? null)) {
                continue;
            }

            $items[$index]['attribute_quantities'] = array_change_key_case(
                $item['attribute_quantities'],
                CASE_LOWER
            );
        }

        $this->merge(['items' => $items]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'customer_id' => ['bail', 'required', 'uuid', Rule::exists('customers', 'id')->whereNull('deleted_at')],
            'institution' => ['nullable', 'string', Rule::in(Customer::INSTITUTIONS)],
            'discount' => ['nullable', 'numeric', 'min:0', 'max:999999999.99'],
            'priority' => ['sometimes', 'integer', 'min:1', 'max:3'],
            'deadline' => ['nullable', 'date'],
            'source' => ['nullable', 'string', 'in:Offline,Online'],
            'delivery_method' => ['sometimes', 'string', Rule::in(['pickup', 'delivery'])],
            'delivery_fee' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'],
            'delivery_address' => ['nullable', 'string', 'max:500'],
            'delivery_courier' => ['nullable', 'string', 'max:100'],
            'delivery_tracking_number' => ['nullable', 'string', 'max:100'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['bail', 'required', 'uuid', 'exists:products,id'],
            'items.*.material_id' => ['bail', 'nullable', 'uuid', 'exists:materials,id'],
            'items.*.deadline' => ['nullable', 'date'],
            'items.*.variant_id' => ['bail', 'nullable', 'uuid', 'exists:product_variants,id'],
            'items.*.sides' => ['sometimes', 'nullable', 'integer', 'in:1,2'],
            'items.*.page_count' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'items.*.file_name' => ['nullable', 'string', 'max:255'],
            'items.*.notes' => ['nullable', 'string', 'max:1000'],
            'items.*.width' => ['nullable', 'numeric', 'gt:0', 'max:999'],
            'items.*.length' => ['nullable', 'numeric', 'gt:0', 'max:999'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'max:100000'],
            'items.*.selected_attributes' => ['nullable', 'array'],
            'items.*.selected_attributes.*' => ['bail', 'uuid', 'distinct', 'exists:attributes,id'],
            'items.*.attribute_quantities' => ['nullable', 'array'],
            'items.*.attribute_quantities.*' => ['integer:strict', 'min:1', 'max:1000'],
            'items.*.is_manual_price' => ['sometimes', 'boolean'],
            'items.*.design_mode' => ['nullable', 'string', Rule::in(['file_ready', 'design_service'])],
            'items.*.design_fee' => ['nullable', 'numeric', 'min:0', 'max:999999999.99'],
            'items.*.unit_price' => ['nullable', 'numeric', 'min:0', 'max:999999999.99'],
            'items.*.cost' => ['nullable', 'numeric', 'min:0', 'max:999999999.99'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $items = $this->input('items', []);

            if (! is_array($items)) {
                return;
            }

            foreach ($items as $index => $item) {
                if (! is_array($item) || ! is_array($item['attribute_quantities'] ?? null)) {
                    continue;
                }

                $selected = $item['selected_attributes'] ?? [];
                $selectedIds = is_array($selected)
                    ? array_map(
                        static fn (mixed $id): string => is_string($id) ? strtolower($id) : '',
                        $selected
                    )
                    : [];

                foreach (array_keys($item['attribute_quantities']) as $key) {
                    if (! is_string($key) || Str::isUuid($key) !== true) {
                        $validator->errors()->add(
                            "items.{$index}.attribute_quantities",
                            'Kunci jumlah atribut tidak valid.'
                        );

                        continue;
                    }

                    if (! in_array($key, $selectedIds, true)) {
                        $validator->errors()->add(
                            "items.{$index}.attribute_quantities",
                            'Jumlah hanya dapat ditentukan untuk atribut yang dipilih.'
                        );
                    }
                }
            }
        });

        $validator->after(function (Validator $validator): void {
            $items = $this->input('items', []);

            if (! is_array($items)) {
                return;
            }

            foreach ($items as $index => $item) {
                if (! is_array($item)) {
                    continue;
                }

                $productId = $item['product_id'] ?? null;

                if (! is_string($productId) || ! Str::isUuid($productId)) {
                    continue;
                }

                $product = Product::query()->find($productId);

                if ($product === null) {
                    continue;
                }

                $materialId = $item['material_id'] ?? null;
                $hasMaterial = is_string($materialId) && $materialId !== '';

                if ($product->requires_material && ! $hasMaterial) {
                    $validator->errors()->add("items.{$index}.material_id", 'Bahan wajib dipilih untuk produk ini.');
                }

                if (! $product->requires_material && $hasMaterial) {
                    $validator->errors()->add("items.{$index}.material_id", 'Produk ini tidak menggunakan bahan.');
                }
            }
        });
    }
}
