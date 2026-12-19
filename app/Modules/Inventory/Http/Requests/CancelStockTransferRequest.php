<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Http\Requests;

use App\Models\StockTransfer;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

final class CancelStockTransferRequest extends FormRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();
        $transfer = $this->route('transfer');

        return $actor instanceof User
            && $transfer instanceof StockTransfer
            && Gate::forUser($actor)->allows('cancel', $transfer);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:3', 'max:255'],
        ];
    }
}
