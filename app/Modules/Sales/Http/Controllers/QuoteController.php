<?php

declare(strict_types=1);

namespace App\Modules\Sales\Http\Controllers;

use App\Exceptions\InvalidMaterialSelectionException;
use App\Exceptions\InvalidProductAttributeSelectionException;
use App\Exceptions\InvalidVariantSelectionException;
use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\Material;
use App\Models\User;
use App\Modules\Sales\Actions\CalculateQuote;
use App\Modules\Sales\Http\Requests\QuoteRequest;
use App\Services\MaterialAvailability;
use App\Support\Decimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class QuoteController extends Controller
{
    public function store(
        QuoteRequest $request,
        CalculateQuote $quote,
        MaterialAvailability $availability
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        Gate::authorize('createQuote', Invoice::class);

        if ($actor->branch_id === null) {
            abort(403, 'Desainer harus ditugaskan ke cabang.');
        }

        $data = $request->validated();
        $materialId = $data['material_id'] ?? null;

        if ($materialId !== null) {
            $material = Material::query()->find($materialId);

            if (! $availability->isAvailable($material, $actor->branch_id)) {
                throw ValidationException::withMessages([
                    'material_id' => 'Bahan tidak aktif atau tidak tersedia di cabang ini.',
                ]);
            }
        }

        try {
            $result = $quote->execute([
                'product_id' => $data['product_id'],
                'material_id' => $materialId,
                'variant_id' => $data['variant_id'] ?? null,
                'sides' => $data['sides'] ?? null,
                'page_count' => $data['page_count'] ?? null,
                'selected_attributes' => $data['selected_attributes'] ?? [],
                'attribute_quantities' => $data['attribute_quantities'] ?? [],
                'quantity' => $data['quantity'],
                'width' => $data['width'] ?? 0,
                'length' => $data['length'] ?? 0,
                'customer_type' => $data['customer_type'] ?? 'Reguler',
                'branch_id' => $actor->branch_id,
            ]);
        } catch (InvalidVariantSelectionException $exception) {
            throw ValidationException::withMessages([
                'variant_id' => $exception->getMessage(),
            ]);
        } catch (InvalidMaterialSelectionException $exception) {
            throw ValidationException::withMessages([
                'material_id' => $exception->getMessage(),
            ]);
        } catch (InvalidProductAttributeSelectionException $exception) {
            throw ValidationException::withMessages([
                'selected_attributes' => $exception->getMessage(),
            ]);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages([
                'quote' => $exception->getMessage(),
            ]);
        }

        return response()->json([
            'quote' => [
                'unit_price' => Decimal::money($result['unit_price']),
                'area' => $result['area'],
                'quantity' => $result['quantity'],
                'quantity_discount_percent' => Decimal::money($result['quantity_discount_percent']),
                'discount_amount' => Decimal::money($result['discount_amount']),
                'subtotal' => Decimal::money($result['subtotal']),
                'charge_multiplier' => $result['charge_multiplier'],
                'applied_unit_price' => Decimal::money($result['applied_unit_price']),
                'setup_fee' => Decimal::money($result['setup_fee']),
                'bom_sell' => Decimal::money($result['bom_sell']),
                'tier_pricing_mode' => (string) $result['tier_pricing_mode'],
                'min_charge_applied' => (bool) $result['min_charge_applied'],
                'sides' => (int) $result['sides'],
                'page_count' => (int) $result['page_count'],
                'variant_id' => $result['variant_id'],
            ],
        ]);
    }
}
