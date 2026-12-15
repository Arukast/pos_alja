<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Invoice;
use App\Modules\Identity\Http\Resources\BranchResource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

final class BranchReceiptSettingsApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private const DEFAULT_FOOTER = 'Terima kasih atas pesanan Anda.';

    private const DEFAULT_TERMS = [
        '1. Pesanan ACC & DP tidak dapat dibatalkan.',
        '2. Kesalahan desain/ketik pada file siap cetak di luar tanggung jawab kami.',
        '3. Toleransi perbedaan warna layar & cetak.',
        '4. Komplain maks. 1x24 jam setelah ambil.',
        '5. Batas simpan barang maks. 30 hari.',
        '6. Wajib tunjukkan nota saat pengambilan.',
    ];

    public function test_guests_cannot_manage_branches_or_own_branch_settings(): void
    {
        $branch = $this->makeBranch('Main Branch', 'MAIN');

        $this->getJson('/api/v1/branch-settings')->assertUnauthorized();
        $this->putJson('/api/v1/branch-settings', ['receipt_header_note' => 'x'])
            ->assertUnauthorized();
        $this->postJson('/api/v1/branches', ['name' => 'Nope'])->assertUnauthorized();
        $this->putJson("/api/v1/branches/{$branch->id}", ['name' => 'Nope'])
            ->assertUnauthorized();
        $this->deleteJson("/api/v1/branches/{$branch->id}")->assertUnauthorized();

        $this->assertNotSoftDeleted('branches', ['id' => $branch->id]);
    }

    public function test_non_owner_roles_cannot_write_branches(): void
    {
        $branch = $this->makeBranch('Main Branch', 'MAIN');
        $this->makeBranch('Other Branch', 'OTHER');

        foreach (['manager', 'cashier', 'designer', 'production'] as $role) {
            $user = $this->user($role, $branch);

            $this->actingAs($user)
                ->postJson('/api/v1/branches', ['name' => 'Nope', 'code' => 'NOPE'])
                ->assertForbidden();
            $this->actingAs($user)
                ->putJson("/api/v1/branches/{$branch->id}", [
                    'name' => 'Nope',
                    'receipt_header_note' => 'Nope',
                ])
                ->assertForbidden();
            $this->actingAs($user)
                ->deleteJson("/api/v1/branches/{$branch->id}")
                ->assertForbidden();
        }

        $this->assertNotSoftDeleted('branches', ['id' => $branch->id]);
    }

    public function test_branch_settings_remain_manager_own_branch_only(): void
    {
        $first = $this->makeBranch('First Branch', 'FIRST');
        $second = $this->makeBranch('Second Branch', 'SECOND');
        $owner = $this->user('owner', null);
        $manager = $this->user('manager', $first);
        $branchlessManager = $this->user('manager', null);

        $this->actingAs($owner)
            ->getJson('/api/v1/branch-settings')
            ->assertForbidden();
        $this->actingAs($owner)
            ->putJson('/api/v1/branch-settings', ['receipt_header_note' => 'x'])
            ->assertForbidden();
        $this->actingAs($manager)
            ->putJson("/api/v1/branches/{$second->id}", [
                'name' => 'Hijacked Branch',
                'receipt_header_note' => 'x',
            ])
            ->assertForbidden();
        $this->actingAs($manager)
            ->deleteJson("/api/v1/branches/{$second->id}")
            ->assertForbidden();
        $this->actingAs($manager)
            ->postJson('/api/v1/branches', ['name' => 'New Branch', 'code' => 'NEW'])
            ->assertForbidden();
        $this->actingAs($branchlessManager)
            ->getJson('/api/v1/branch-settings')
            ->assertForbidden();
        $this->actingAs($branchlessManager)
            ->putJson('/api/v1/branch-settings', ['receipt_header_note' => 'x'])
            ->assertForbidden();

        $this->assertSame('Second Branch', $second->fresh()?->name);
        $this->assertNotSoftDeleted('branches', ['id' => $second->id]);
    }

    public function test_branch_store_validation_rejects_invalid_receipt_settings(): void
    {
        $owner = $this->user('owner', null);

        $this->actingAs($owner)
            ->postJson('/api/v1/branches', [
                'name' => 'Invalid Receipt Branch',
                'code' => 'INVRCP',
                'receipt_paper_width' => '100mm',
                'receipt_header_note' => str_repeat('a', 256),
                'receipt_payment_info' => str_repeat('b', 501),
                'receipt_terms' => array_fill(0, 11, 'Baris'),
                'receipt_footer' => str_repeat('c', 256),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'receipt_paper_width' => 'Lebar kertas nota harus 80mm atau 58mm.',
                'receipt_header_note' => 'Catatan header nota maksimal 255 karakter.',
                'receipt_payment_info' => 'Informasi pembayaran nota maksimal 500 karakter.',
                'receipt_terms' => 'Syarat dan ketentuan maksimal 10 baris.',
                'receipt_footer' => 'Footer nota maksimal 255 karakter.',
            ]);

        $this->actingAs($owner)
            ->postJson('/api/v1/branches', [
                'name' => 'Long Term Branch',
                'code' => 'LONGTRM',
                'receipt_terms' => [str_repeat('d', 201)],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'receipt_terms.0' => 'Setiap baris syarat dan ketentuan maksimal 200 karakter.',
            ]);

        $this->actingAs($owner)
            ->postJson('/api/v1/branches', [
                'name' => 'Blank Term Branch',
                'code' => 'BLNKTRM',
                'receipt_terms' => ['   '],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'receipt_terms.0' => 'Setiap baris syarat dan ketentuan tidak boleh kosong.',
            ]);

        $this->actingAs($owner)
            ->postJson('/api/v1/branches', [
                'name' => 'Malformed Legacy Branch',
                'code' => 'MALLEG',
                'settings' => ['receipt_footer' => 'Nested receipt settings are rejected'],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('settings');
    }

    public function test_branch_update_and_own_branch_settings_validate_receipt_fields(): void
    {
        $owner = $this->user('owner', null);
        $branch = $this->makeBranch('Main Branch', 'MAIN');
        $manager = $this->user('manager', $branch);

        $this->actingAs($owner)
            ->putJson("/api/v1/branches/{$branch->id}", [
                'name' => 'Main Branch',
                'code' => 'MAIN',
                'receipt_paper_width' => '58',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('receipt_paper_width');

        $this->actingAs($manager)
            ->putJson('/api/v1/branch-settings', [
                'receipt_terms' => ['Valid term', ''],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['receipt_terms.1']);

        $this->actingAs($manager)
            ->putJson('/api/v1/branch-settings', [
                'settings' => ['receipt_header_note' => 'nested'],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('settings');
    }

    public function test_owner_can_create_and_update_branch_receipt_settings(): void
    {
        $owner = $this->user('owner', null);

        $created = $this->actingAs($owner)
            ->postJson('/api/v1/branches', $this->receiptPayload([
                'name' => 'Nota Branch',
                'code' => 'NOTA',
            ]))
            ->assertCreated()
            ->assertJsonPath('branch.receipt_settings.paper_width', '58mm')
            ->assertJsonPath('branch.receipt_settings.header_note', 'WA CS 0812')
            ->assertJsonPath('branch.receipt_settings.payment_info', 'Transfer BCA 123')
            ->assertJsonPath('branch.receipt_settings.terms', ['Syarat satu', 'Syarat dua'])
            ->assertJsonPath('branch.receipt_settings.footer', 'Sampai jumpa')
            ->assertJsonPath('branch.receipt_settings.has_custom_terms', true)
            ->assertJsonPath('branch.receipt_settings.has_custom_footer', true)
            ->json('branch');

        $id = $created['id'];
        $stored = Branch::query()->findOrFail($id);

        $this->assertSame('58mm', $stored->settings['receipt_paper_width']);
        $this->assertSame('WA CS 0812', $stored->settings['receipt_header_note']);
        $this->assertSame('Transfer BCA 123', $stored->settings['receipt_payment_info']);
        $this->assertSame(['Syarat satu', 'Syarat dua'], $stored->settings['receipt_terms']);
        $this->assertSame('Sampai jumpa', $stored->settings['receipt_footer']);

        $this->actingAs($owner)
            ->putJson("/api/v1/branches/{$id}", [
                'name' => 'Nota Branch',
                'code' => 'NOTA',
                'receipt_paper_width' => '80mm',
                'receipt_header_note' => 'Header baru',
                'receipt_payment_info' => 'Bayar di kasir',
                'receipt_terms' => ['Satu'],
                'receipt_footer' => 'Footer baru',
            ])
            ->assertOk()
            ->assertJsonPath('branch.receipt_settings.paper_width', '80mm')
            ->assertJsonPath('branch.receipt_settings.header_note', 'Header baru')
            ->assertJsonPath('branch.receipt_settings.payment_info', 'Bayar di kasir')
            ->assertJsonPath('branch.receipt_settings.terms', ['Satu'])
            ->assertJsonPath('branch.receipt_settings.footer', 'Footer baru')
            ->assertJsonPath('branch.receipt_settings.has_custom_terms', true)
            ->assertJsonPath('branch.receipt_settings.has_custom_footer', true);
    }

    public function test_partial_branch_update_preserves_unsubmitted_receipt_and_legacy_settings(): void
    {
        $owner = $this->user('owner', null);

        $created = $this->actingAs($owner)
            ->postJson('/api/v1/branches', $this->receiptPayload([
                'name' => 'Partial Branch',
                'code' => 'PARTIAL',
                'reseller_discount_percent' => 7,
            ]))
            ->assertCreated()
            ->assertJsonPath('branch.reseller_discount_percent', '7.00')
            ->json('branch');

        $id = $created['id'];

        $this->actingAs($owner)
            ->putJson("/api/v1/branches/{$id}", [
                'name' => 'Partial Branch',
                'code' => 'PARTIAL',
                'receipt_header_note' => 'Only Header',
            ])
            ->assertOk()
            ->assertJsonPath('branch.receipt_settings.paper_width', '58mm')
            ->assertJsonPath('branch.receipt_settings.header_note', 'Only Header')
            ->assertJsonPath('branch.receipt_settings.payment_info', 'Transfer BCA 123')
            ->assertJsonPath('branch.receipt_settings.terms', ['Syarat satu', 'Syarat dua'])
            ->assertJsonPath('branch.receipt_settings.footer', 'Sampai jumpa')
            ->assertJsonPath('branch.receipt_settings.has_custom_terms', true)
            ->assertJsonPath('branch.receipt_settings.has_custom_footer', true)
            ->assertJsonPath('branch.reseller_discount_percent', '7.00');

        $stored = Branch::query()->findOrFail($id);
        $this->assertSame(7.0, (float) $stored->settings['reseller_discount_percent']);
    }

    public function test_explicit_empty_values_clear_custom_overrides_and_preserve_reseller_setting(): void
    {
        $owner = $this->user('owner', null);

        $created = $this->actingAs($owner)
            ->postJson('/api/v1/branches', $this->receiptPayload([
                'name' => 'Clear Branch',
                'code' => 'CLEAR',
                'reseller_discount_percent' => 9,
            ]))
            ->assertCreated()
            ->json('branch');

        $id = $created['id'];

        $this->actingAs($owner)
            ->putJson("/api/v1/branches/{$id}", [
                'name' => 'Clear Branch',
                'code' => 'CLEAR',
                'receipt_paper_width' => '80mm',
                'receipt_header_note' => '',
                'receipt_payment_info' => null,
                'receipt_terms' => [],
                'receipt_footer' => null,
            ])
            ->assertOk()
            ->assertJsonPath('branch.receipt_settings.paper_width', '80mm')
            ->assertJsonPath('branch.receipt_settings.header_note', null)
            ->assertJsonPath('branch.receipt_settings.payment_info', null)
            ->assertJsonPath('branch.receipt_settings.terms', self::DEFAULT_TERMS)
            ->assertJsonPath('branch.receipt_settings.footer', self::DEFAULT_FOOTER)
            ->assertJsonPath('branch.receipt_settings.has_custom_terms', false)
            ->assertJsonPath('branch.receipt_settings.has_custom_footer', false)
            ->assertJsonPath('branch.reseller_discount_percent', '9.00');

        $stored = Branch::query()->findOrFail($id);

        $this->assertArrayNotHasKey('receipt_header_note', $stored->settings);
        $this->assertArrayNotHasKey('receipt_payment_info', $stored->settings);
        $this->assertArrayNotHasKey('receipt_terms', $stored->settings);
        $this->assertArrayNotHasKey('receipt_footer', $stored->settings);
        $this->assertSame(9.0, (float) $stored->settings['reseller_discount_percent']);
    }

    public function test_branch_resource_exposes_receipt_settings_to_non_production_and_hides_config_from_production(): void
    {
        $branch = $this->makeBranch('Configured Branch', 'CONF', [
            'address' => 'Street 1',
            'phone' => '021-1',
            'reseller_discount_percent' => 12.5,
            'min_dp_percent' => 70,
            'priority_high_fee_type' => 'flat',
            'priority_high_fee_value' => 25000,
            'priority_urgent_fee_type' => 'percent',
            'priority_urgent_fee_value' => 15,
            'settings' => [
                'receipt_paper_width' => '58mm',
                'receipt_header_note' => 'Header',
                'receipt_payment_info' => 'Payment',
                'receipt_terms' => ['Custom term'],
                'receipt_footer' => 'Custom footer',
            ],
        ]);

        foreach (['owner', 'manager', 'cashier', 'designer'] as $role) {
            $request = Request::create('/');
            $request->setUserResolver(fn () => $this->user(
                $role,
                $role === 'owner' ? null : $branch
            ));
            $data = (new BranchResource($branch))->resolve($request);

            $this->assertArrayHasKey('settings', $data);
            $this->assertArrayHasKey('receipt_settings', $data);
            $this->assertSame('58mm', $data['receipt_settings']['paper_width']);
            $this->assertSame('Header', $data['receipt_settings']['header_note']);
            $this->assertSame('Payment', $data['receipt_settings']['payment_info']);
            $this->assertSame(['Custom term'], $data['receipt_settings']['terms']);
            $this->assertSame('Custom footer', $data['receipt_settings']['footer']);
            $this->assertTrue($data['receipt_settings']['has_custom_terms']);
            $this->assertTrue($data['receipt_settings']['has_custom_footer']);
            $this->assertSame('12.50', $data['reseller_discount_percent']);
        }

        $request = Request::create('/');
        $request->setUserResolver(fn () => $this->user('production', $branch));
        $data = (new BranchResource($branch))->resolve($request);

        $this->assertSame(
            ['id', 'name', 'code', 'address', 'phone', 'is_active'],
            array_keys($data)
        );

        foreach ([
            'settings',
            'receipt_settings',
            'reseller_discount_percent',
            'min_dp_percent',
            'priority_high_fee_type',
            'priority_high_fee_value',
            'priority_urgent_fee_type',
            'priority_urgent_fee_value',
        ] as $key) {
            $this->assertArrayNotHasKey($key, $data);
        }
    }

    public function test_invoice_resources_include_branch_receipt_settings_and_production_omits_them(): void
    {
        $branch = $this->makeBranch('Receipt Branch', 'RCPT', [
            'settings' => [
                'receipt_paper_width' => '58mm',
                'receipt_header_note' => 'WA 0812',
                'receipt_payment_info' => 'QRIS',
                'receipt_terms' => ['Satu', 'Dua'],
                'receipt_footer' => 'Terima kasih khusus',
            ],
        ]);
        $defaultBranch = $this->makeBranch('Default Branch', 'DEFR');
        $invoice = $this->makeInvoice($branch);
        $defaultInvoice = $this->makeInvoice($defaultBranch);

        $owner = $this->user('owner', null);
        $manager = $this->user('manager', $branch);
        $cashier = $this->user('cashier', $branch);
        $designer = $this->user('designer', $branch);
        $production = $this->user('production', $branch);

        foreach ([$owner, $manager, $cashier] as $user) {
            $this->actingAs($user)
                ->getJson("/api/v1/invoices/{$invoice->id}/receipt")
                ->assertOk()
                ->assertJsonPath('invoice.branch.receipt_settings.paper_width', '58mm')
                ->assertJsonPath('invoice.branch.receipt_settings.header_note', 'WA 0812')
                ->assertJsonPath('invoice.branch.receipt_settings.payment_info', 'QRIS')
                ->assertJsonPath('invoice.branch.receipt_settings.terms', ['Satu', 'Dua'])
                ->assertJsonPath('invoice.branch.receipt_settings.footer', 'Terima kasih khusus')
                ->assertJsonMissingPath('invoice.branch.receipt_settings.has_custom_terms')
                ->assertJsonMissingPath('invoice.branch.receipt_settings.has_custom_footer');
        }

        $this->actingAs($owner)
            ->getJson("/api/v1/invoices/{$invoice->id}")
            ->assertOk()
            ->assertJsonPath('invoice.branch.receipt_settings.footer', 'Terima kasih khusus');

        $this->actingAs($owner)
            ->getJson("/api/v1/invoices/{$defaultInvoice->id}/receipt")
            ->assertOk()
            ->assertJsonPath('invoice.branch.receipt_settings.paper_width', '80mm')
            ->assertJsonPath('invoice.branch.receipt_settings.header_note', null)
            ->assertJsonPath('invoice.branch.receipt_settings.payment_info', null)
            ->assertJsonPath('invoice.branch.receipt_settings.terms', self::DEFAULT_TERMS)
            ->assertJsonPath('invoice.branch.receipt_settings.footer', self::DEFAULT_FOOTER);

        $this->actingAs($designer)
            ->getJson("/api/v1/invoices/{$invoice->id}/receipt")
            ->assertForbidden();

        foreach ([
            "/api/v1/invoices/{$invoice->id}",
            "/api/v1/invoices/{$invoice->id}/ticket",
        ] as $endpoint) {
            $this->actingAs($production)
                ->getJson($endpoint)
                ->assertOk()
                ->assertJsonMissingPath('invoice.branch.receipt_settings');
        }

        $this->actingAs($production)
            ->getJson('/api/v1/invoices')
            ->assertOk()
            ->assertJsonMissingPath('data.0.branch.receipt_settings');
    }

    public function test_delete_branch_rejects_active_users_and_writes_no_delete_audit(): void
    {
        $owner = $this->user('owner', null);
        $target = $this->makeBranch('Staffed Branch', 'STAFF');
        $this->makeBranch('Other Branch', 'OTHER');
        $this->user('cashier', $target);

        $this->actingAs($owner)
            ->deleteJson("/api/v1/branches/{$target->id}")
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'branch' => 'Cabang masih memiliki pengguna aktif dan tidak dapat dihapus.',
            ]);

        $this->assertNotSoftDeleted('branches', ['id' => $target->id]);
        $this->assertSame(
            0,
            ActivityLog::query()
                ->where('action', 'DELETE')
                ->where('model_type', Branch::class)
                ->where('model_id', $target->id)
                ->count()
        );
    }

    public function test_delete_branch_allows_inactive_or_soft_deleted_users_only(): void
    {
        $owner = $this->user('owner', null);
        $inactiveTarget = $this->makeBranch('Inactive Staff Branch', 'INACT');
        $trashedTarget = $this->makeBranch('Trashed Staff Branch', 'TRASH');
        $other = $this->makeBranch('Other Active Branch', 'OTHER');

        $inactiveUser = $this->user('cashier', $inactiveTarget);
        $inactiveUser->update(['is_active' => false]);
        $deletedUser = $this->user('designer', $trashedTarget);
        $deletedUser->delete();

        $this->actingAs($owner)
            ->deleteJson("/api/v1/branches/{$inactiveTarget->id}")
            ->assertNoContent();
        $this->assertSoftDeleted('branches', ['id' => $inactiveTarget->id]);

        $this->actingAs($owner)
            ->deleteJson("/api/v1/branches/{$trashedTarget->id}")
            ->assertNoContent();
        $this->assertSoftDeleted('branches', ['id' => $trashedTarget->id]);

        $this->assertNotNull($other->fresh());
    }

    public function test_delete_branch_blocks_open_invoices_and_allows_settled_or_cancelled_ones(): void
    {
        $owner = $this->user('owner', null);
        $other = $this->makeBranch('Other Active Branch', 'OTHER');

        $cases = [
            ['status' => 0, 'pickup_status' => 0, 'allowed' => false],
            ['status' => 1, 'pickup_status' => 0, 'allowed' => false],
            ['status' => 2, 'pickup_status' => 0, 'allowed' => false],
            ['status' => 2, 'pickup_status' => 1, 'allowed' => true],
            ['status' => 3, 'pickup_status' => 0, 'allowed' => true],
        ];

        foreach ($cases as $index => $case) {
            $target = $this->makeBranch("Invoice Case {$index}", "CASE{$index}");
            $invoice = $this->makeInvoice($target, [
                'status' => $case['status'],
                'pickup_status' => $case['pickup_status'],
            ]);

            if ($case['allowed']) {
                $this->actingAs($owner)
                    ->deleteJson("/api/v1/branches/{$target->id}")
                    ->assertNoContent();
                $this->assertSoftDeleted('branches', ['id' => $target->id]);
                $this->assertDatabaseHas('activity_logs', [
                    'action' => 'DELETE',
                    'model_type' => Branch::class,
                    'model_id' => $target->id,
                ]);
            } else {
                $this->actingAs($owner)
                    ->deleteJson("/api/v1/branches/{$target->id}")
                    ->assertStatus(422)
                    ->assertJsonValidationErrors([
                        'branch' => 'Cabang masih memiliki pesanan aktif yang belum selesai atau belum diambil.',
                    ]);
                $this->assertNotSoftDeleted('branches', ['id' => $target->id]);
                $this->assertSame(
                    0,
                    ActivityLog::query()
                        ->where('action', 'DELETE')
                        ->where('model_type', Branch::class)
                        ->where('model_id', $target->id)
                        ->count()
                );
                $this->assertNotNull($invoice->fresh());
            }
        }

        $this->assertNotNull($other->fresh());
    }

    public function test_delete_branch_keeps_last_active_branch_guard_before_other_guards(): void
    {
        $owner = $this->user('owner', null);
        $only = $this->makeBranch('Only Branch', 'ONLY');
        $this->user('cashier', $only);

        $this->actingAs($owner)
            ->deleteJson("/api/v1/branches/{$only->id}")
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'branch' => 'Cabang aktif terakhir tidak dapat dihapus.',
            ]);

        $this->assertNotSoftDeleted('branches', ['id' => $only->id]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function receiptPayload(array $overrides = []): array
    {
        return array_merge([
            'receipt_paper_width' => '58mm',
            'receipt_header_note' => '  WA CS 0812  ',
            'receipt_payment_info' => '  Transfer BCA 123  ',
            'receipt_terms' => ['  Syarat satu  ', ' Syarat dua '],
            'receipt_footer' => '  Sampai jumpa  ',
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeBranch(string $name, string $code, array $overrides = []): Branch
    {
        return Branch::create(array_merge([
            'name' => $name,
            'code' => $code,
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeInvoice(Branch $branch, array $overrides = []): Invoice
    {
        $customer = Customer::create([
            'name' => 'Receipt Customer '.Str::random(5),
            'phone' => '08123456789',
            'type' => 'Reguler',
        ]);

        return Invoice::create(array_merge([
            'invoice_number' => 'INV-RCP-'.Str::upper(Str::random(8)),
            'branch_id' => $branch->id,
            'created_date' => now()->toDateString(),
            'customer_id' => $customer->id,
            'status' => 0,
            'discount' => 0,
            'dp_amount' => 0,
            'accounts_receivable' => 0,
            'grand_total' => 100000,
            'total_cost' => 60000,
            'total_profit' => 40000,
            'deadline' => now()->addDay()->toDateString(),
            'pickup_status' => 0,
            'source' => 0,
        ], $overrides));
    }
}
