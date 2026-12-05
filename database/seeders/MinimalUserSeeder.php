<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class MinimalUserSeeder extends Seeder
{
    public function run(): void
    {
        // Create 1 Main Branch
        $branch = Branch::query()->where('code', 'MAIN')->first()
            ?? Branch::query()->whereNull('code')->orderBy('id')->first();

        if ($branch === null) {
            $branch = Branch::create([
                'code' => 'MAIN',
                'name' => 'Main Branch (Jakarta)',
                'address' => 'Jl. Sudirman No. 1, Jakarta',
                'phone' => '021-123456',
            ]);
        } elseif (trim((string) $branch->code) === '') {
            $branch->update(['code' => 'MAIN']);
        }

        $password = Hash::make('password');

        $accounts = [
            ['name' => 'Owner Account', 'email' => 'owner@example.com', 'username' => 'owner', 'role' => 'owner'],
            ['name' => 'Manager Account', 'email' => 'manager@example.com', 'username' => 'manager', 'role' => 'manager'],
            ['name' => 'Cashier Account', 'email' => 'cashier@example.com', 'username' => 'cashier', 'role' => 'cashier'],
            ['name' => 'Designer Account', 'email' => 'designer@example.com', 'username' => 'designer', 'role' => 'designer'],
            ['name' => 'Production Account', 'email' => 'production@example.com', 'username' => 'production', 'role' => 'production'],
        ];

        foreach ($accounts as $account) {
            $user = User::firstOrCreate(
                ['username' => $account['username']],
                [
                    'name' => $account['name'],
                    'email' => $account['email'],
                    'role' => $account['role'],
                    'branch_id' => $account['role'] === 'owner' ? null : $branch->id,
                    'password' => $password,
                ]
            );

            if ($account['role'] !== 'owner' && $user->branch_id === null) {
                $user->update(['branch_id' => $branch->id]);
            }
        }
    }
}
