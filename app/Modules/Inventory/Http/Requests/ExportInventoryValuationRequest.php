<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Http\Requests;

use Illuminate\Validation\Rule;

final class ExportInventoryValuationRequest extends ListInventoryValuationRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'format' => ['required', 'string', Rule::in(['xlsx', 'csv'])],
        ]);
    }
}
