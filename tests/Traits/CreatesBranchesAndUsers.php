<?php

declare(strict_types=1);

namespace Tests\Traits;

use App\Models\Branch;
use App\Models\User;
use Illuminate\Support\Str;

trait CreatesBranchesAndUsers
{
    private function branch(string $name): Branch
    {
        return Branch::create([
            'name' => $name,
            'code' => Str::upper(Str::random(6)),
        ]);
    }

    private function user(string $role, ?Branch $branch): User
    {
        return User::factory()->create([
            'role' => $role,
            'branch_id' => $branch?->id,
        ]);
    }
}
