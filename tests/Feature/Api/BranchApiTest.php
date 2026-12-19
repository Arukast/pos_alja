<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\ActivityLog;
use App\Models\Branch;
use App\Modules\Identity\Http\Resources\BranchResource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class BranchApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    public function test_owner_can_list_and_view_branches(): void
    {
        $owner = $this->user('owner', null);
        $branch = $this->branch('Main Branch');

        $this->actingAs($owner)
            ->getJson('/api/v1/branches')
            ->assertOk()
            ->assertJsonStructure(['data', 'links', 'meta'])
            ->assertJsonFragment(['id' => $branch->id, 'name' => 'Main Branch']);

        $this->actingAs($owner)
            ->getJson("/api/v1/branches/{$branch->id}")
            ->assertOk()
            ->assertJsonPath('branch.id', $branch->id)
            ->assertJsonPath('branch.name', 'Main Branch');
    }

    public function test_guest_cannot_list_branches(): void
    {
        $this->getJson('/api/v1/branches')->assertUnauthorized();
    }

    public function test_non_owner_roles_cannot_list_or_view_branches(): void
    {
        $branch = $this->branch('Main Branch');

        foreach (['manager', 'cashier', 'designer', 'production'] as $role) {
            $user = $this->user($role, $branch);

            $this->actingAs($user)->getJson('/api/v1/branches')->assertForbidden();
            $this->actingAs($user)->getJson("/api/v1/branches/{$branch->id}")->assertForbidden();
        }
    }

    public function test_branch_resource_omits_reseller_discount_percent_for_production(): void
    {
        $branch = $this->branch('Main Branch');
        $branch->update([
            'reseller_discount_percent' => 12.5,
            'min_dp_percent' => 70,
            'priority_high_fee_type' => 'flat',
            'priority_high_fee_value' => 25000,
            'priority_urgent_fee_type' => 'percent',
            'priority_urgent_fee_value' => 15,
        ]);

        foreach (['owner', 'manager', 'cashier', 'designer', 'production'] as $role) {
            $request = Request::create('/');
            $request->setUserResolver(fn () => $this->user($role, $role === 'owner' ? null : $branch));
            $data = (new BranchResource($branch))->resolve($request);

            if ($role === 'production') {
                $this->assertArrayNotHasKey('settings', $data);
                $this->assertArrayNotHasKey('receipt_settings', $data);
                $this->assertArrayNotHasKey('reseller_discount_percent', $data);
                $this->assertArrayNotHasKey('min_dp_percent', $data);
                $this->assertArrayNotHasKey('priority_high_fee_type', $data);
                $this->assertArrayNotHasKey('priority_high_fee_value', $data);
                $this->assertArrayNotHasKey('priority_urgent_fee_type', $data);
                $this->assertArrayNotHasKey('priority_urgent_fee_value', $data);
            } else {
                $this->assertArrayHasKey('settings', $data);
                $this->assertArrayHasKey('receipt_settings', $data);
                $this->assertSame('12.50', $data['reseller_discount_percent']);
                $this->assertSame('70.00', $data['min_dp_percent']);
                $this->assertSame('flat', $data['priority_high_fee_type']);
                $this->assertSame('25000.00', $data['priority_high_fee_value']);
                $this->assertSame('percent', $data['priority_urgent_fee_type']);
                $this->assertSame('15.00', $data['priority_urgent_fee_value']);
            }
        }
    }

    public function test_branch_search_matches_name_or_code(): void
    {
        $owner = $this->user('owner', null);
        $this->branch('Main Branch', 'MAIN');
        $this->branch('Second Branch', 'SECOND');

        $this->actingAs($owner)
            ->getJson('/api/v1/branches?search=Second')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Second Branch');

        $this->actingAs($owner)
            ->getJson('/api/v1/branches?search=MAIN')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.code', 'MAIN');
    }

    public function test_branch_search_is_case_insensitive_for_name_and_code(): void
    {
        $owner = $this->user('owner', null);
        $this->branch('Cabang Utama', 'JKT-01');
        $this->branch('Cabang Kedua', 'BDG-02');

        $this->actingAs($owner)
            ->getJson('/api/v1/branches?search=cabang utama')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Cabang Utama');

        $this->actingAs($owner)
            ->getJson('/api/v1/branches?search=jkt')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.code', 'JKT-01');
    }

    public function test_include_deleted_includes_soft_deleted_branches(): void
    {
        $owner = $this->user('owner', null);
        $branch = $this->branch('Old Branch');
        $branch->delete();

        $this->actingAs($owner)
            ->getJson('/api/v1/branches')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->actingAs($owner)
            ->getJson('/api/v1/branches?include_deleted=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $branch->id);
    }

    public function test_branches_are_paginated_at_twenty_per_page(): void
    {
        $owner = $this->user('owner', null);

        for ($index = 1; $index <= 21; $index++) {
            $this->branch("Branch {$index}");
        }

        $this->actingAs($owner)
            ->getJson('/api/v1/branches')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 20)
            ->assertJsonPath('meta.total', 21)
            ->assertJsonCount(20, 'data');
    }

    public function test_branches_accept_per_page_and_reject_above_one_hundred(): void
    {
        $owner = $this->user('owner', null);

        for ($index = 1; $index <= 25; $index++) {
            $this->branch(sprintf('Branch %02d', $index));
        }

        $this->actingAs($owner)
            ->getJson('/api/v1/branches?per_page=100')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 100)
            ->assertJsonCount(25, 'data');

        $this->actingAs($owner)
            ->getJson('/api/v1/branches?per_page=101')
            ->assertStatus(422)
            ->assertJsonValidationErrors('per_page');
    }

    public function test_list_rejects_unknown_sort_column(): void
    {
        $owner = $this->user('owner', null);

        $this->actingAs($owner)
            ->getJson('/api/v1/branches?sort=not_a_column')
            ->assertStatus(422)
            ->assertJsonValidationErrors('sort');
    }

    public function test_list_rejects_invalid_direction(): void
    {
        $owner = $this->user('owner', null);

        $this->actingAs($owner)
            ->getJson('/api/v1/branches?sort=name&direction=sideways')
            ->assertStatus(422)
            ->assertJsonValidationErrors('direction');
    }

    public function test_list_sorts_by_allowed_column_in_both_directions(): void
    {
        $owner = $this->user('owner', null);
        $this->branch('Aaa Sort Branch');
        $this->branch('Zzz Sort Branch');

        $this->actingAs($owner)
            ->getJson('/api/v1/branches?sort=name')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Aaa Sort Branch');

        $this->actingAs($owner)
            ->getJson('/api/v1/branches?sort=name&direction=desc')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Zzz Sort Branch');
    }

    public function test_owner_can_create_update_toggle_and_delete_a_branch(): void
    {
        $owner = $this->user('owner', null);

        $created = $this->actingAs($owner)
            ->postJson('/api/v1/branches', [
                'name' => 'New Branch',
                'code' => 'NEW',
                'address' => 'Street 1',
                'phone' => '021-1',
            ])
            ->assertCreated()
            ->assertJsonPath('branch.name', 'New Branch')
            ->assertJsonPath('branch.code', 'NEW');

        $branchId = $created->json('branch.id');

        $this->actingAs($owner)
            ->putJson("/api/v1/branches/{$branchId}", [
                'name' => 'Renamed Branch',
                'code' => 'NEW',
                'is_active' => true,
            ])
            ->assertOk()
            ->assertJsonPath('branch.name', 'Renamed Branch');

        $this->branch('Second Branch', 'SECOND');

        $this->actingAs($owner)
            ->patchJson("/api/v1/branches/{$branchId}/status")
            ->assertOk()
            ->assertJsonPath('branch.is_active', false);

        $log = ActivityLog::query()
            ->where('model_id', $branchId)
            ->where('description', 'Mengubah status aktif cabang: Renamed Branch menjadi nonaktif')
            ->firstOrFail();
        $this->assertSame('UPDATE', $log->action);
        $this->assertSame(
            'Mengubah status aktif cabang: Renamed Branch menjadi nonaktif',
            $log->description
        );
        $this->assertSame($branchId, $log->model_id);
        $this->assertTrue($log->payload['before']['is_active']);
        $this->assertFalse($log->payload['after']['is_active']);

        $this->actingAs($owner)
            ->deleteJson("/api/v1/branches/{$branchId}")
            ->assertNoContent();

        $this->assertSoftDeleted('branches', ['id' => $branchId]);
    }

    public function test_last_active_branch_cannot_be_deactivated_or_deleted(): void
    {
        $owner = $this->user('owner', null);
        $first = $this->branch('First Branch', 'FIRST');
        $second = $this->branch('Second Branch', 'SECOND');

        $this->actingAs($owner)
            ->patchJson("/api/v1/branches/{$first->id}/status")
            ->assertOk()
            ->assertJsonPath('branch.is_active', false);

        $this->actingAs($owner)
            ->patchJson("/api/v1/branches/{$second->id}/status")
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'is_active' => 'Cabang aktif terakhir tidak dapat dinonaktifkan.',
            ]);

        $this->actingAs($owner)
            ->putJson("/api/v1/branches/{$second->id}", [
                'name' => 'Second Branch',
                'is_active' => false,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('is_active');

        $this->actingAs($owner)
            ->deleteJson("/api/v1/branches/{$second->id}")
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'branch' => 'Cabang aktif terakhir tidak dapat dihapus.',
            ]);

        $this->actingAs($owner)
            ->deleteJson("/api/v1/branches/{$first->id}")
            ->assertNoContent();

        $this->assertSoftDeleted('branches', ['id' => $first->id]);
        $this->assertTrue($second->fresh()->is_active);
    }

    public function test_deactivating_second_of_three_branches_allowed(): void
    {
        $owner = $this->user('owner', null);
        $first = $this->branch('First Branch', 'FIRST');
        $second = $this->branch('Second Branch', 'SECOND');
        $third = $this->branch('Third Branch', 'THIRD');

        $this->actingAs($owner)
            ->patchJson("/api/v1/branches/{$second->id}/status")
            ->assertOk()
            ->assertJsonPath('branch.is_active', false);

        $this->assertSame(2, Branch::query()->where('is_active', true)->count());
        $this->assertTrue($first->fresh()->is_active);
        $this->assertTrue($third->fresh()->is_active);
    }

    public function test_settings_only_accepts_whitelisted_keys(): void
    {
        $owner = $this->user('owner', null);

        $this->actingAs($owner)
            ->postJson('/api/v1/branches', [
                'name' => 'Unknown Settings Branch',
                'code' => 'UNKSET',
                'settings' => ['foo' => 'bar'],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('settings');

        $created = $this->actingAs($owner)
            ->postJson('/api/v1/branches', [
                'name' => 'Whitelisted Settings Branch',
                'code' => 'WLSET',
                'settings' => ['reseller_discount_percent' => 5],
            ])
            ->assertCreated()
            ->assertJsonPath('branch.reseller_discount_percent', '5.00')
            ->json('branch');

        $stored = Branch::query()->findOrFail($created['id']);
        $this->assertSame(['reseller_discount_percent'], array_keys($stored->settings ?? []));
        $this->assertSame(5.0, (float) $stored->settings['reseller_discount_percent']);

        $this->actingAs($owner)
            ->putJson("/api/v1/branches/{$created['id']}", [
                'name' => 'Whitelisted Settings Branch',
                'code' => 'WLSET',
                'settings' => ['foo' => 'bar'],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('settings');
    }

    public function test_reseller_percent_reads_column_when_settings_is_zero(): void
    {
        $branch = Branch::create([
            'name' => 'Column Source Branch',
            'code' => 'COLSRC',
            'reseller_discount_percent' => 5,
            'settings' => ['reseller_discount_percent' => 0],
        ]);

        $this->assertSame(5.0, $branch->getResellerDiscountPercent());

        $legacy = Branch::create([
            'name' => 'Legacy Settings Branch',
            'code' => 'LEGSET',
            'reseller_discount_percent' => 0,
            'settings' => ['reseller_discount_percent' => 7],
        ]);

        $this->assertSame(0.0, $legacy->getResellerDiscountPercent());
    }

    public function test_non_owner_cannot_write_branches(): void
    {
        $branch = $this->branch('Main Branch');
        $manager = $this->user('manager', $branch);

        $this->actingAs($manager)
            ->postJson('/api/v1/branches', ['name' => 'Nope', 'code' => 'NOPE'])
            ->assertForbidden();

        $this->actingAs($manager)
            ->putJson("/api/v1/branches/{$branch->id}", ['name' => 'Nope'])
            ->assertForbidden();

        $this->actingAs($manager)
            ->deleteJson("/api/v1/branches/{$branch->id}")
            ->assertForbidden();
    }

    public function test_guest_cannot_toggle_branch_status(): void
    {
        $branch = $this->branch('Main Branch');

        $this->patchJson("/api/v1/branches/{$branch->id}/status")->assertUnauthorized();

        $this->assertTrue($branch->fresh()->is_active);
    }

    public function test_manager_cannot_toggle_branch_status(): void
    {
        $branch = $this->branch('Main Branch');
        $manager = $this->user('manager', $branch);

        $this->actingAs($manager)
            ->patchJson("/api/v1/branches/{$branch->id}/status")
            ->assertForbidden();

        $this->assertTrue($branch->fresh()->is_active);
    }

    public function test_branch_code_must_be_unique(): void
    {
        $owner = $this->user('owner', null);
        $this->branch('Main Branch', 'MAIN');

        $this->actingAs($owner)
            ->postJson('/api/v1/branches', [
                'name' => 'Duplicate',
                'code' => 'MAIN',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('code');
    }

    public function test_owner_can_configure_branch_reseller_discount_percent_and_validates_bounds(): void
    {
        $owner = $this->user('owner', null);

        $defaultBranch = $this->actingAs($owner)
            ->postJson('/api/v1/branches', [
                'name' => 'Default Discount Branch',
                'code' => 'DEFDISC',
            ])
            ->assertCreated()
            ->assertJsonPath('branch.reseller_discount_percent', '0.00')
            ->json('branch');

        $this->assertSame(0.0, Branch::query()->findOrFail($defaultBranch['id'])->getResellerDiscountPercent());

        $configured = $this->actingAs($owner)
            ->postJson('/api/v1/branches', [
                'name' => 'Reseller Discount Branch',
                'code' => 'RESDISC',
                'reseller_discount_percent' => 12.5,
            ])
            ->assertCreated()
            ->assertJsonPath('branch.reseller_discount_percent', '12.50')
            ->json('branch');

        $this->actingAs($owner)
            ->putJson("/api/v1/branches/{$configured['id']}", [
                'name' => 'Reseller Discount Branch',
                'code' => 'RESDISC',
                'reseller_discount_percent' => 15,
            ])
            ->assertOk()
            ->assertJsonPath('branch.reseller_discount_percent', '15.00');

        $this->assertSame(15.0, Branch::query()->findOrFail($configured['id'])->getResellerDiscountPercent());

        $this->actingAs($owner)
            ->postJson('/api/v1/branches', [
                'name' => 'Negative Discount',
                'code' => 'NEGDISC',
                'reseller_discount_percent' => -1,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('reseller_discount_percent');

        $this->actingAs($owner)
            ->putJson("/api/v1/branches/{$configured['id']}", [
                'name' => 'Reseller Discount Branch',
                'code' => 'RESDISC',
                'reseller_discount_percent' => 100.01,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('reseller_discount_percent');
    }

    public function test_owner_can_configure_branch_min_dp_percent_and_validates_bounds(): void
    {
        $owner = $this->user('owner', null);

        $this->actingAs($owner)
            ->postJson('/api/v1/branches', [
                'name' => 'Default DP Branch',
                'code' => 'DEFDP',
            ])
            ->assertCreated()
            ->assertJsonPath('branch.min_dp_percent', '70.00');

        $configured = $this->actingAs($owner)
            ->postJson('/api/v1/branches', [
                'name' => 'Configured DP Branch',
                'code' => 'CFGDP',
                'min_dp_percent' => 60,
            ])
            ->assertCreated()
            ->assertJsonPath('branch.min_dp_percent', '60.00')
            ->json('branch');

        $this->actingAs($owner)
            ->putJson("/api/v1/branches/{$configured['id']}", [
                'name' => 'Configured DP Branch',
                'code' => 'CFGDP',
                'min_dp_percent' => 12.5,
            ])
            ->assertOk()
            ->assertJsonPath('branch.min_dp_percent', '12.50');

        $this->actingAs($owner)
            ->postJson('/api/v1/branches', [
                'name' => 'Negative DP Branch',
                'code' => 'NEGDP',
                'min_dp_percent' => -1,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('min_dp_percent');

        $this->actingAs($owner)
            ->putJson("/api/v1/branches/{$configured['id']}", [
                'name' => 'Configured DP Branch',
                'code' => 'CFGDP',
                'min_dp_percent' => 100.01,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('min_dp_percent');
    }

    public function test_branch_update_without_is_active_preserves_current_status(): void
    {
        $owner = $this->user('owner', null);
        $branch = $this->branch('Inactive Branch');
        $branch->update(['is_active' => false]);

        $this->actingAs($owner)
            ->putJson("/api/v1/branches/{$branch->id}", ['name' => 'Renamed Branch'])
            ->assertOk()
            ->assertJsonPath('branch.is_active', false);
    }

    public function test_owner_can_configure_branch_priority_surcharges(): void
    {
        $owner = $this->user('owner', null);

        $this->actingAs($owner)
            ->postJson('/api/v1/branches', [
                'name' => 'Default Priority Branch',
                'code' => 'DEFPRIO',
            ])
            ->assertCreated()
            ->assertJsonPath('branch.priority_high_fee_type', 'percent')
            ->assertJsonPath('branch.priority_high_fee_value', '0.00')
            ->assertJsonPath('branch.priority_urgent_fee_type', 'percent')
            ->assertJsonPath('branch.priority_urgent_fee_value', '0.00');

        $configured = $this->actingAs($owner)
            ->postJson('/api/v1/branches', [
                'name' => 'Priority Branch',
                'code' => 'PRIO',
                'priority_high_fee_type' => 'flat',
                'priority_high_fee_value' => 25000,
                'priority_urgent_fee_type' => 'percent',
                'priority_urgent_fee_value' => 15,
            ])
            ->assertCreated()
            ->assertJsonPath('branch.priority_high_fee_type', 'flat')
            ->assertJsonPath('branch.priority_high_fee_value', '25000.00')
            ->assertJsonPath('branch.priority_urgent_fee_type', 'percent')
            ->assertJsonPath('branch.priority_urgent_fee_value', '15.00')
            ->json('branch');

        $stored = Branch::query()->findOrFail($configured['id']);
        $this->assertSame('flat', $stored->priority_high_fee_type);
        $this->assertSame('25000.00', $stored->priority_high_fee_value);

        $this->actingAs($owner)
            ->putJson("/api/v1/branches/{$configured['id']}", [
                'name' => 'Priority Branch',
                'code' => 'PRIO',
                'priority_urgent_fee_value' => 12.5,
            ])
            ->assertOk()
            ->assertJsonPath('branch.priority_high_fee_type', 'flat')
            ->assertJsonPath('branch.priority_high_fee_value', '25000.00')
            ->assertJsonPath('branch.priority_urgent_fee_type', 'percent')
            ->assertJsonPath('branch.priority_urgent_fee_value', '12.50');
    }

    public function test_priority_surcharge_percent_cannot_exceed_one_hundred(): void
    {
        $owner = $this->user('owner', null);

        $this->actingAs($owner)
            ->postJson('/api/v1/branches', [
                'name' => 'Invalid Priority Branch',
                'code' => 'INVPRIO',
                'priority_high_fee_type' => 'percent',
                'priority_high_fee_value' => 101,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'priority_high_fee_value' => 'Persentase biaya prioritas harus antara 0 dan 100.',
            ]);
    }

    public function test_switching_flat_surcharge_to_percent_requires_value_within_bounds(): void
    {
        $owner = $this->user('owner', null);
        $branch = $this->branch('Flat Branch');
        $branch->update([
            'priority_high_fee_type' => 'flat',
            'priority_high_fee_value' => 25000,
        ]);

        $this->actingAs($owner)
            ->putJson("/api/v1/branches/{$branch->id}", [
                'name' => 'Flat Branch',
                'priority_high_fee_type' => 'percent',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'priority_high_fee_value' => 'Persentase biaya prioritas harus antara 0 dan 100.',
            ]);
    }

    private function branch(string $name, ?string $code = null): Branch
    {
        return Branch::create([
            'name' => $name,
            'code' => $code ?? Str::upper(Str::random(6)),
        ]);
    }
}
