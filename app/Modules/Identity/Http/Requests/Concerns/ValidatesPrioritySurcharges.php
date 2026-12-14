<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Requests\Concerns;

use App\Models\Branch;
use Closure;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

trait ValidatesPrioritySurcharges
{
    /**
     * @return array<string, mixed>
     */
    protected function prioritySurchargeRules(): array
    {
        $rules = [];

        foreach (['high', 'urgent'] as $priority) {
            $rules["priority_{$priority}_fee_type"] = [
                'sometimes',
                'string',
                Rule::in(['percent', 'flat']),
            ];
            $rules["priority_{$priority}_fee_value"] = [
                'sometimes',
                'numeric',
                'min:0',
                'max:999999999.99',
            ];
        }

        return $rules;
    }

    /**
     * The branch whose stored surcharges seed the effective pair.
     */
    protected function prioritySurchargeBranch(): ?Branch
    {
        $branch = $this->route('branch');

        return $branch instanceof Branch ? $branch : null;
    }

    /**
     * Reject a percent surcharge above 100 using the effective pair, so switching a
     * stored flat fee to percent without a new value is still validated.
     */
    public function after(): Closure
    {
        return function (Validator $validator): void {
            $branch = $this->prioritySurchargeBranch();

            $stored = [
                'high' => [$branch?->priority_high_fee_type, $branch?->priority_high_fee_value],
                'urgent' => [$branch?->priority_urgent_fee_type, $branch?->priority_urgent_fee_value],
            ];

            foreach ($stored as $priority => [$storedType, $storedValue]) {
                $type = $this->input("priority_{$priority}_fee_type") ?? $storedType ?? 'percent';
                $value = $this->input("priority_{$priority}_fee_value") ?? $storedValue ?? 0;

                if ($type === 'percent' && (float) $value > 100.0) {
                    $validator->errors()->add(
                        "priority_{$priority}_fee_value",
                        'Persentase biaya prioritas harus antara 0 dan 100.',
                    );
                }
            }
        };
    }
}
