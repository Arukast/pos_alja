<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\ActivityLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

final class BranchSettingsApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    public function test_guest_cannot_access_branch_settings(): void
    {
        $this->getJson('/api/v1/branch-settings')->assertUnauthorized();

        $this->putJson('/api/v1/branch-settings', ['phone' => '021'])
            ->assertUnauthorized();
    }

    public function test_non_manager_roles_cannot_access_branch_settings(): void
    {
        $branch = $this->branch('Main Branch');

        foreach (['owner', 'cashier', 'designer', 'production'] as $role) {
            $user = $this->user($role, $role === 'owner' ? null : $branch);

            $this->actingAs($user)->getJson('/api/v1/branch-settings')->assertForbidden();
            $this->actingAs($user)
                ->putJson('/api/v1/branch-settings', ['phone' => '021'])
                ->assertForbidden();
        }
    }

    public function test_branchless_manager_cannot_access_branch_settings(): void
    {
        $manager = $this->user('manager', null);

        $this->actingAs($manager)->getJson('/api/v1/branch-settings')->assertForbidden();
        $this->actingAs($manager)
            ->putJson('/api/v1/branch-settings', ['phone' => '021'])
            ->assertForbidden();
    }

    public function test_manager_sees_only_own_branch(): void
    {
        $own = $this->branch('Own Branch');
        $this->branch('Other Branch');
        $manager = $this->user('manager', $own);

        $this->actingAs($manager)
            ->getJson('/api/v1/branch-settings')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('branch.id', $own->id)
            ->assertJsonPath('branch.name', 'Own Branch');
    }

    public function test_manager_can_update_writable_fields_but_not_identity_fields(): void
    {
        $branch = $this->branch('Main Branch');
        $branch->update(['code' => 'MAIN']);
        $manager = $this->user('manager', $branch);

        $this->actingAs($manager)
            ->putJson('/api/v1/branch-settings', [
                'name' => 'Renamed Branch',
                'code' => 'RENAMED',
                'is_active' => false,
                'phone' => '021-555',
                'address' => 'Jl. Baru 1',
                'reseller_discount_percent' => 12.5,
                'min_dp_percent' => 60,
                'priority_high_fee_type' => 'flat',
                'priority_high_fee_value' => 25000,
                'priority_urgent_fee_type' => 'percent',
                'priority_urgent_fee_value' => 15,
            ])
            ->assertOk()
            ->assertJsonPath('branch.id', $branch->id)
            ->assertJsonPath('branch.name', 'Main Branch')
            ->assertJsonPath('branch.code', 'MAIN')
            ->assertJsonPath('branch.is_active', true)
            ->assertJsonPath('branch.phone', '021-555')
            ->assertJsonPath('branch.address', 'Jl. Baru 1')
            ->assertJsonPath('branch.reseller_discount_percent', '12.50')
            ->assertJsonPath('branch.min_dp_percent', '60.00')
            ->assertJsonPath('branch.priority_high_fee_type', 'flat')
            ->assertJsonPath('branch.priority_high_fee_value', '25000.00')
            ->assertJsonPath('branch.priority_urgent_fee_type', 'percent')
            ->assertJsonPath('branch.priority_urgent_fee_value', '15.00');

        $fresh = $branch->fresh();
        $this->assertNotNull($fresh);

        $this->assertSame('Main Branch', $fresh->name);
        $this->assertSame('MAIN', $fresh->code);
        $this->assertTrue($fresh->is_active);
        $this->assertSame('021-555', $fresh->phone);
        $this->assertSame('Jl. Baru 1', $fresh->address);
        $this->assertSame(12.5, (float) $fresh->reseller_discount_percent);
        $this->assertSame(60.0, (float) $fresh->min_dp_percent);
        $this->assertSame('flat', $fresh->priority_high_fee_type);
        $this->assertSame(25000.0, (float) $fresh->priority_high_fee_value);
        $this->assertSame('percent', $fresh->priority_urgent_fee_type);
        $this->assertSame(15.0, (float) $fresh->priority_urgent_fee_value);

        $this->assertIsArray($fresh->settings);
        $this->assertSame(12.5, (float) $fresh->settings['reseller_discount_percent']);
    }

    public function test_update_preserves_omitted_values(): void
    {
        $branch = $this->branch('Main Branch');
        $branch->update([
            'phone' => '021-111',
            'address' => 'Jl. Lama 1',
            'reseller_discount_percent' => 5,
            'min_dp_percent' => 50,
            'priority_high_fee_type' => 'flat',
            'priority_high_fee_value' => 10000,
            'priority_urgent_fee_type' => 'percent',
            'priority_urgent_fee_value' => 7.5,
        ]);
        $manager = $this->user('manager', $branch);

        $this->actingAs($manager)
            ->putJson('/api/v1/branch-settings', ['phone' => '021-999'])
            ->assertOk()
            ->assertJsonPath('branch.address', 'Jl. Lama 1')
            ->assertJsonPath('branch.reseller_discount_percent', '5.00')
            ->assertJsonPath('branch.min_dp_percent', '50.00')
            ->assertJsonPath('branch.priority_high_fee_type', 'flat')
            ->assertJsonPath('branch.priority_high_fee_value', '10000.00')
            ->assertJsonPath('branch.priority_urgent_fee_type', 'percent')
            ->assertJsonPath('branch.priority_urgent_fee_value', '7.50');

        $this->assertSame('021-999', $branch->fresh()?->phone);
    }

    public function test_managers_cannot_change_each_others_branch(): void
    {
        $first = $this->branch('First Branch');
        $second = $this->branch('Second Branch');
        $firstManager = $this->user('manager', $first);
        $secondManager = $this->user('manager', $second);

        $this->actingAs($firstManager)
            ->putJson('/api/v1/branch-settings', [
                'phone' => '111',
                'priority_high_fee_type' => 'percent',
                'priority_high_fee_value' => 10,
            ])
            ->assertOk()
            ->assertJsonPath('branch.id', $first->id);

        $this->actingAs($secondManager)
            ->putJson('/api/v1/branch-settings', ['phone' => '222'])
            ->assertOk()
            ->assertJsonPath('branch.id', $second->id);

        $this->assertSame('111', $first->fresh()?->phone);
        $this->assertSame('222', $second->fresh()?->phone);
        $this->assertSame(0.0, (float) $second->fresh()?->priority_high_fee_value);
        $this->assertSame('percent', $second->fresh()?->priority_high_fee_type);
    }

    public function test_percent_fields_cannot_exceed_one_hundred(): void
    {
        $branch = $this->branch('Main Branch');
        $manager = $this->user('manager', $branch);

        $this->actingAs($manager)
            ->putJson('/api/v1/branch-settings', [
                'reseller_discount_percent' => 101,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('reseller_discount_percent');

        $this->actingAs($manager)
            ->putJson('/api/v1/branch-settings', [
                'min_dp_percent' => 101,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('min_dp_percent');

        $this->actingAs($manager)
            ->putJson('/api/v1/branch-settings', [
                'priority_high_fee_type' => 'percent',
                'priority_high_fee_value' => 101,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'priority_high_fee_value' => 'Persentase biaya prioritas harus antara 0 dan 100.',
            ]);
    }

    public function test_switching_stored_flat_surcharge_to_percent_requires_value_within_bounds(): void
    {
        $branch = $this->branch('Flat Branch');
        $branch->update([
            'priority_high_fee_type' => 'flat',
            'priority_high_fee_value' => 25000,
        ]);
        $manager = $this->user('manager', $branch);

        $this->actingAs($manager)
            ->putJson('/api/v1/branch-settings', [
                'priority_high_fee_type' => 'percent',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'priority_high_fee_value' => 'Persentase biaya prioritas harus antara 0 dan 100.',
            ]);
    }

    public function test_manager_can_update_whitelisted_settings_and_unknown_keys_are_rejected(): void
    {
        $branch = $this->branch('Main Branch');
        $manager = $this->user('manager', $branch);

        $this->actingAs($manager)
            ->putJson('/api/v1/branch-settings', [
                'settings' => ['reseller_discount_percent' => 7],
            ])
            ->assertOk()
            ->assertJsonPath('branch.reseller_discount_percent', '7.00');

        $fresh = $branch->fresh();
        $this->assertSame(7.0, (float) $fresh?->reseller_discount_percent);
        $this->assertSame(7.0, (float) ($fresh?->settings['reseller_discount_percent'] ?? 0));

        $this->actingAs($manager)
            ->putJson('/api/v1/branch-settings', [
                'settings' => ['unknown_key' => 'value'],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('settings');

        $this->assertSame(7.0, (float) $branch->fresh()?->reseller_discount_percent);
    }

    public function test_manager_can_read_and_update_receipt_settings_for_own_branch(): void
    {
        $branch = $this->branch('Nota Branch');
        $branch->update(['reseller_discount_percent' => 5]);
        $manager = $this->user('manager', $branch);

        $defaultTerms = [
            '1. Pesanan ACC & DP tidak dapat dibatalkan.',
            '2. Kesalahan desain/ketik pada file siap cetak di luar tanggung jawab kami.',
            '3. Toleransi perbedaan warna layar & cetak.',
            '4. Komplain maks. 1x24 jam setelah ambil.',
            '5. Batas simpan barang maks. 30 hari.',
            '6. Wajib tunjukkan nota saat pengambilan.',
        ];

        $this->actingAs($manager)
            ->getJson('/api/v1/branch-settings')
            ->assertOk()
            ->assertJsonPath('branch.receipt_settings.paper_width', '80mm')
            ->assertJsonPath('branch.receipt_settings.header_note', null)
            ->assertJsonPath('branch.receipt_settings.payment_info', null)
            ->assertJsonPath('branch.receipt_settings.terms', $defaultTerms)
            ->assertJsonPath('branch.receipt_settings.footer', 'Terima kasih atas pesanan Anda.')
            ->assertJsonPath('branch.receipt_settings.has_custom_terms', false)
            ->assertJsonPath('branch.receipt_settings.has_custom_footer', false);

        $this->actingAs($manager)
            ->putJson('/api/v1/branch-settings', [
                'receipt_paper_width' => '58mm',
                'receipt_header_note' => '  Header Manager  ',
                'receipt_payment_info' => '  Info Bayar  ',
                'receipt_terms' => ['  Satu  ', ' Dua '],
                'receipt_footer' => '  Footer Manager  ',
            ])
            ->assertOk()
            ->assertJsonPath('branch.receipt_settings.paper_width', '58mm')
            ->assertJsonPath('branch.receipt_settings.header_note', 'Header Manager')
            ->assertJsonPath('branch.receipt_settings.payment_info', 'Info Bayar')
            ->assertJsonPath('branch.receipt_settings.terms', ['Satu', 'Dua'])
            ->assertJsonPath('branch.receipt_settings.footer', 'Footer Manager')
            ->assertJsonPath('branch.receipt_settings.has_custom_terms', true)
            ->assertJsonPath('branch.receipt_settings.has_custom_footer', true);

        $this->actingAs($manager)
            ->putJson('/api/v1/branch-settings', [
                'receipt_header_note' => 'Header saja',
            ])
            ->assertOk()
            ->assertJsonPath('branch.receipt_settings.paper_width', '58mm')
            ->assertJsonPath('branch.receipt_settings.header_note', 'Header saja')
            ->assertJsonPath('branch.receipt_settings.payment_info', 'Info Bayar')
            ->assertJsonPath('branch.receipt_settings.terms', ['Satu', 'Dua'])
            ->assertJsonPath('branch.receipt_settings.footer', 'Footer Manager')
            ->assertJsonPath('branch.reseller_discount_percent', '5.00');
    }

    public function test_update_writes_audit_row_with_before_and_after(): void
    {
        $branch = $this->branch('Audit Branch');
        $branch->update(['phone' => '000']);
        $manager = $this->user('manager', $branch);

        $this->actingAs($manager)
            ->putJson('/api/v1/branch-settings', ['phone' => '999'])
            ->assertOk();

        $log = ActivityLog::query()
            ->where('model_id', $branch->id)
            ->where('action', 'UPDATE')
            ->firstOrFail();

        $this->assertSame('000', $log->payload['before']['phone']);
        $this->assertSame('999', $log->payload['after']['phone']);
    }
}
