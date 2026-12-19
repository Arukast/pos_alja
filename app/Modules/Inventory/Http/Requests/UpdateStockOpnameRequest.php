<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Http\Requests;

use App\Models\StockOpname;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

final class UpdateStockOpnameRequest extends FormRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();
        $opname = $this->route('opname');

        return $actor instanceof User
            && $opname instanceof StockOpname
            && Gate::forUser($actor)->allows('update', $opname);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.material_id' => ['bail', 'required', 'uuid', 'distinct'],
            'items.*.physical_quantity' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'items.*.notes' => ['nullable', 'string', 'max:255'],
        ];
    }
}
