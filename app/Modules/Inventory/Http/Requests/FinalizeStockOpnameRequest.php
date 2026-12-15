<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Http\Requests;

use App\Models\StockOpname;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

final class FinalizeStockOpnameRequest extends FormRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();
        $opname = $this->route('opname');

        return $actor instanceof User
            && $opname instanceof StockOpname
            && Gate::forUser($actor)->allows('finalize', $opname);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [];
    }
}
