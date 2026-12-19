<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\User;
use App\Support\BranchReceiptSettings;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * Clean bootstrap (design §5.2): one configured Jakarta branch and five
 * role accounts with realistic Indonesian names. No products, materials,
 * customers, or transactions are seeded, so a fresh install starts from a
 * clean slate for onboarding or manual-entry testing.
 *
 * Login is by username (not email), so the login table lists Username
 * first. Production is a no-op: demo credentials must never be seeded
 * into a live environment.
 */
class MinimalUserSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            if (isset($this->command)) {
                $this->command->warn('Seeding is disabled in production.');
            }

            return;
        }

        $definition = PrintShopCatalog::branches()['JKT'];

        $existing = Branch::query()->where('code', 'JKT')->first();
        $existingSettings = $existing !== null && is_array($existing->settings)
            ? $existing->settings
            : [];

        // The catalog stores receipt terms as a single line; the merge
        // helper expects the list shape the settings column persists.
        $settings = BranchReceiptSettings::merge($existingSettings, [
            'receipt_paper_width' => $definition['receipt_paper_width'],
            'receipt_header_note' => $definition['receipt_header_note'],
            'receipt_payment_info' => $definition['receipt_payment_info'],
            'receipt_terms' => [(string) $definition['receipt_terms']],
            'receipt_footer' => $definition['receipt_footer'],
        ]);

        $branch = Branch::updateOrCreate(
            ['code' => 'JKT'],
            [
                'name' => $definition['name'],
                'address' => $definition['address'],
                'phone' => $definition['phone'],
                'is_active' => $definition['is_active'],
                'reseller_discount_percent' => $definition['reseller_discount_percent'],
                'min_dp_percent' => $definition['min_dp_percent'],
                'priority_high_fee_type' => $definition['priority_high_fee_type'],
                'priority_high_fee_value' => $definition['priority_high_fee_value'],
                'priority_urgent_fee_type' => $definition['priority_urgent_fee_type'],
                'priority_urgent_fee_value' => $definition['priority_urgent_fee_value'],
                'settings' => $settings,
            ]
        );

        $password = Hash::make('password');

        foreach (PrintShopCatalog::minimalUsers() as $account) {
            $user = User::firstOrCreate(
                ['username' => $account['username']],
                [
                    'name' => $account['name'],
                    'email' => $account['email'],
                    'role' => $account['role'],
                    'branch_id' => $account['role'] === 'owner' ? null : $branch->id,
                    'phone' => $account['phone'],
                    'is_active' => $account['is_active'],
                    'must_change_password' => false,
                    'password' => $password,
                ]
            );

            if ($account['role'] !== 'owner' && $user->branch_id === null) {
                $user->update(['branch_id' => $branch->id]);
            }
        }

        $this->printLoginSummary();
    }

    private function printLoginSummary(): void
    {
        if (! isset($this->command)) {
            return;
        }

        $rows = User::query()->with('branch')->orderBy('username')->get()->map(
            static fn (User $user): array => [
                $user->username,
                $user->email,
                $user->role,
                $user->branch?->code ?? '-',
                'password',
            ]
        )->all();

        $this->command->table(['Username', 'Email', 'Role', 'Branch', 'Password'], $rows);
    }
}
