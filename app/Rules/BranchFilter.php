<?php

declare(strict_types=1);

namespace App\Rules;

use App\Models\Branch;
use App\Models\User;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Str;

final class BranchFilter implements ValidationRule
{
    public function __construct(private readonly ?User $actor) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }

        if (! is_string($value)) {
            $fail('Cabang tidak valid.');

            return;
        }

        if ($value === 'all') {
            if ($this->actor?->role !== 'owner') {
                $fail('Cabang tidak valid.');
            }

            return;
        }

        if (! Str::isUuid($value) || ! Branch::query()->whereKey($value)->exists()) {
            $fail('Cabang tidak valid.');

            return;
        }

        if ($this->actor !== null && $this->actor->role !== 'owner' && $value !== (string) $this->actor->branch_id) {
            $fail('Cabang tidak valid.');
        }
    }

    public static function allowsRequest(?User $actor, mixed $requested): bool
    {
        if ($actor?->role === 'owner') {
            return true;
        }

        if ($requested === null || $requested === '') {
            return true;
        }

        if (! is_string($requested)) {
            return true;
        }

        if ($requested === 'all') {
            return false;
        }

        if ($actor === null) {
            return false;
        }

        if ($requested === (string) $actor->branch_id) {
            return true;
        }

        if (! Str::isUuid($requested)) {
            return true;
        }

        return ! Branch::query()->whereKey($requested)->exists();
    }
}
