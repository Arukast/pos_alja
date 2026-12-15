<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Requests;

use App\Models\User;
use App\Rules\BranchFilter;
use Illuminate\Validation\Rule;

final class ExportStockLedgersRequest extends ListStockLedgersRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();

        return parent::authorize()
            && $actor instanceof User
            && BranchFilter::allowsRequest($actor, $this->query('branch_id'));
    }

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
