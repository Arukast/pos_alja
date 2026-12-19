<?php

declare(strict_types=1);

namespace App\Modules\Sales\Http\Resources;

use App\Models\Customer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Customer */
final class CustomerResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'phone' => $this->phone,
            'email' => $this->email,
            'address' => $this->address,
            'institution' => $this->institution,
            'institutions' => $this->institutions ?? [],
            'type' => $this->type,
            'deleted_at' => $this->deleted_at?->toIso8601String(),
            'is_archived' => $this->trashed(),
        ];
    }
}
