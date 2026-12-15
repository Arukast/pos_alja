<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Branch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class UserListFilterApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branchOne;

    private Branch $branchTwo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branchOne = $this->branch('Alpha Branch');
        $this->branchTwo = $this->branch('Beta Branch');
    }

    public function test_guest_cannot_list_users(): void
    {
        $this->getJson('/api/v1/users')->assertUnauthorized();
    }

    public function test_non_privileged_roles_cannot_list_users(): void
    {
        foreach (['cashier', 'designer', 'production'] as $role) {
            $user = $this->makeUser($role, $this->branchOne);

            $this->actingAs($user)->getJson('/api/v1/users')->assertForbidden();
        }
    }

    public function test_branchless_manager_cannot_list_users(): void
    {
        $manager = $this->makeUser('manager', null);

        $this->actingAs($manager)->getJson('/api/v1/users')->assertForbidden();
    }

    public function test_manager_cannot_request_all_branches_or_a_foreign_branch(): void
    {
        $manager = $this->makeUser('manager', $this->branchOne);
        $otherCashier = $this->makeUser('cashier', $this->branchTwo);

        $this->actingAs($manager)
            ->getJson('/api/v1/users?branch_id=all')
            ->assertForbidden();

        $this->actingAs($manager)
            ->getJson('/api/v1/users?branch_id='.$this->branchTwo->id)
            ->assertForbidden();

        $this->actingAs($manager)
            ->getJson('/api/v1/users?branch_id='.$this->branchOne->id)
            ->assertOk()
            ->assertJsonMissing(['id' => $otherCashier->id]);
    }

    public function test_invalid_branch_filter_returns_validation_error(): void
    {
        $owner = $this->makeUser('owner', null);

        $this->actingAs($owner)
            ->getJson('/api/v1/users?branch_id=not-a-uuid')
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');

        $this->actingAs($owner)
            ->getJson('/api/v1/users?branch_id='.Str::uuid()->toString())
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');

        $manager = $this->makeUser('manager', $this->branchOne);

        $this->actingAs($manager)
            ->getJson('/api/v1/users?branch_id=not-a-uuid')
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');

        $this->actingAs($manager)
            ->getJson('/api/v1/users?branch_id='.Str::uuid()->toString())
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');
    }

    public function test_invalid_list_filters_return_validation_errors(): void
    {
        $owner = $this->makeUser('owner', null);

        $this->actingAs($owner)
            ->getJson('/api/v1/users?role=superadmin')
            ->assertStatus(422)
            ->assertJsonValidationErrors('role');

        $this->actingAs($owner)
            ->getJson('/api/v1/users?is_active=maybe')
            ->assertStatus(422)
            ->assertJsonValidationErrors('is_active');

        $this->actingAs($owner)
            ->getJson('/api/v1/users?per_page=0')
            ->assertStatus(422)
            ->assertJsonValidationErrors('per_page');

        $this->actingAs($owner)
            ->getJson('/api/v1/users?per_page=101')
            ->assertStatus(422)
            ->assertJsonValidationErrors('per_page');
    }

    public function test_owner_filters_users_by_branch_id_and_ignores_all(): void
    {
        $owner = $this->makeUser('owner', null);
        $alphaCashier = $this->makeUser('cashier', $this->branchOne);
        $betaCashier = $this->makeUser('cashier', $this->branchTwo);
        $globalOwner = $this->makeUser('owner', null);

        $this->actingAs($owner)
            ->getJson('/api/v1/users?branch_id='.$this->branchOne->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $alphaCashier->id)
            ->assertJsonMissing(['id' => $betaCashier->id])
            ->assertJsonMissing(['id' => $globalOwner->id]);

        $this->actingAs($owner)
            ->getJson('/api/v1/users?branch_id=all')
            ->assertOk()
            ->assertJsonFragment(['id' => $alphaCashier->id])
            ->assertJsonFragment(['id' => $betaCashier->id])
            ->assertJsonFragment(['id' => $globalOwner->id]);
    }

    public function test_owner_filters_users_by_role(): void
    {
        $owner = $this->makeUser('owner', null);
        $designerOne = $this->makeUser('designer', $this->branchOne);
        $designerTwo = $this->makeUser('designer', $this->branchTwo);
        $cashier = $this->makeUser('cashier', $this->branchOne);

        $response = $this->actingAs($owner)
            ->getJson('/api/v1/users?role=designer')
            ->assertOk();

        $ids = collect($response->json('data'))->pluck('id')->all();

        $this->assertEqualsCanonicalizing([$designerOne->id, $designerTwo->id], $ids);
        $this->assertNotContains($cashier->id, $ids);
    }

    public function test_owner_filters_users_by_is_active_boolean_values(): void
    {
        $owner = $this->makeUser('owner', null);
        $active = $this->makeUser('cashier', $this->branchOne, [
            'name' => 'StatusFilter Active',
            'is_active' => true,
        ]);
        $inactive = $this->makeUser('cashier', $this->branchOne, [
            'name' => 'StatusFilter Inactive',
            'is_active' => false,
        ]);

        foreach ([
            ['0', $inactive],
            ['false', $inactive],
            ['1', $active],
            ['true', $active],
        ] as [$value, $expected]) {
            $this->actingAs($owner)
                ->getJson('/api/v1/users?search=StatusFilter&is_active='.$value)
                ->assertOk()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.id', $expected->id);
        }
    }

    public function test_owner_searches_by_email_and_phone_case_insensitively(): void
    {
        $owner = $this->makeUser('owner', null);
        $target = $this->makeUser('cashier', $this->branchOne, [
            'name' => 'Contact Person',
            'email' => 'contact.person@example.com',
            'phone' => '081298765432',
        ]);
        $this->makeUser('cashier', $this->branchTwo, [
            'name' => 'Other Person',
            'email' => 'other.person@example.com',
            'phone' => '089900001111',
        ]);

        $this->actingAs($owner)
            ->getJson('/api/v1/users?search=CONTACT.PERSON@EXAMPLE.COM')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $target->id);

        $this->actingAs($owner)
            ->getJson('/api/v1/users?search=298765')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $target->id);
    }

    public function test_manager_filters_own_branch_staff_only(): void
    {
        $manager = $this->makeUser('manager', $this->branchOne, ['name' => 'Manager Scope']);
        $cashier = $this->makeUser('cashier', $this->branchOne, [
            'name' => 'Scope Active Cashier',
            'email' => 'scope.active@example.com',
            'phone' => '081200001111',
            'is_active' => true,
        ]);
        $designer = $this->makeUser('designer', $this->branchOne, [
            'name' => 'Scope Inactive Designer',
            'is_active' => false,
        ]);
        $production = $this->makeUser('production', $this->branchOne, [
            'name' => 'Scope Production',
            'is_active' => true,
        ]);
        $peerManager = $this->makeUser('manager', $this->branchOne, ['name' => 'Scope Peer Manager']);
        $owner = $this->makeUser('owner', null, ['name' => 'Scope Owner']);
        $otherBranchCashier = $this->makeUser('cashier', $this->branchTwo, ['name' => 'Scope Other Cashier']);

        $response = $this->actingAs($manager)
            ->getJson('/api/v1/users?search=Scope')
            ->assertOk();

        $ids = collect($response->json('data'))->pluck('id')->all();

        $this->assertEqualsCanonicalizing([$cashier->id, $designer->id, $production->id], $ids);
        $this->assertNotContains($peerManager->id, $ids);
        $this->assertNotContains($owner->id, $ids);
        $this->assertNotContains($otherBranchCashier->id, $ids);

        $this->actingAs($manager)
            ->getJson('/api/v1/users?search=Scope&role=designer&is_active=0')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $designer->id);

        $this->actingAs($manager)
            ->getJson('/api/v1/users?search=Scope&role=cashier&is_active=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $cashier->id);

        $this->actingAs($manager)
            ->getJson('/api/v1/users?search=Scope&role=owner')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->actingAs($manager)
            ->getJson('/api/v1/users?search=SCOPE.ACTIVE@EXAMPLE.COM')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $cashier->id);

        $this->actingAs($manager)
            ->getJson('/api/v1/users?search=081200001111')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $cashier->id);

        $this->actingAs($manager)
            ->getJson('/api/v1/users?search=Scope&branch_id='.$this->branchOne->id)
            ->assertOk()
            ->assertJsonCount(3, 'data');
    }

    public function test_branch_sorting_orders_by_branch_name_with_global_users_last_and_id_tiebreaker(): void
    {
        $owner = $this->makeUser('owner', null, ['name' => 'Sortable Global Owner']);
        $alphaOne = $this->makeUser('cashier', $this->branchOne, ['name' => 'Sortable Alpha One']);
        $alphaTwo = $this->makeUser('cashier', $this->branchOne, ['name' => 'Sortable Alpha Two']);
        $betaOne = $this->makeUser('cashier', $this->branchTwo, ['name' => 'Sortable Beta One']);
        $betaTwo = $this->makeUser('cashier', $this->branchTwo, ['name' => 'Sortable Beta Two']);

        foreach (['branch_id', 'branch_name'] as $column) {
            foreach (['asc', 'desc'] as $direction) {
                $response = $this->actingAs($owner)
                    ->getJson("/api/v1/users?search=Sortable&sort={$column}&direction={$direction}")
                    ->assertOk()
                    ->assertJsonCount(5, 'data');

                $ids = collect($response->json('data'))->pluck('id')->all();
                $alphaIds = [$alphaOne->id, $alphaTwo->id];
                $betaIds = [$betaOne->id, $betaTwo->id];

                if ($direction === 'asc') {
                    sort($alphaIds);
                    sort($betaIds);
                    $expected = array_merge($alphaIds, $betaIds, [$owner->id]);
                } else {
                    rsort($alphaIds);
                    rsort($betaIds);
                    $expected = array_merge($betaIds, $alphaIds, [$owner->id]);
                }

                $this->assertSame($expected, $ids, "Unexpected order for {$column} {$direction}");
            }
        }
    }

    public function test_sorting_by_last_login_at_works(): void
    {
        $owner = $this->makeUser('owner', null);
        $earlier = $this->makeUser('cashier', $this->branchOne, [
            'name' => 'LoginSort Earlier',
            'last_login_at' => '2026-12-10 08:00:00',
        ]);
        $later = $this->makeUser('cashier', $this->branchOne, [
            'name' => 'LoginSort Later',
            'last_login_at' => '2026-12-12 09:00:00',
        ]);

        $this->actingAs($owner)
            ->getJson('/api/v1/users?search=LoginSort&sort=last_login_at&direction=asc')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $earlier->id)
            ->assertJsonPath('data.1.id', $later->id);

        $this->actingAs($owner)
            ->getJson('/api/v1/users?search=LoginSort&sort=last_login_at&direction=desc')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $later->id)
            ->assertJsonPath('data.1.id', $earlier->id);
    }

    public function test_list_items_expose_security_fields_and_no_sensitive_keys(): void
    {
        $owner = $this->makeUser('owner', null);
        $target = $this->makeUser('cashier', $this->branchOne, [
            'username' => 'filter.resource.target',
            'must_change_password' => true,
            'last_login_at' => '2026-12-13 11:22:33',
        ]);

        $response = $this->actingAs($owner)
            ->getJson('/api/v1/users?search=filter.resource.target')
            ->assertOk()
            ->assertJsonPath('data.0.id', $target->id)
            ->assertJsonPath('data.0.must_change_password', true);

        $this->assertNotNull($response->json('data.0.last_login_at'));

        $data = $response->json('data');
        $this->assertIsArray($data);
        $this->assertNoSensitiveKeys($data);
    }

    public function test_per_page_is_honored_and_pagination_links_keep_query_string(): void
    {
        $owner = $this->makeUser('owner', null);

        for ($index = 1; $index <= 3; $index++) {
            $this->makeUser('cashier', $this->branchOne, ['name' => "Paged User {$index}"]);
        }

        $response = $this->actingAs($owner)
            ->getJson('/api/v1/users?search=Paged&per_page=2')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 2)
            ->assertJsonPath('meta.total', 3)
            ->assertJsonCount(2, 'data');

        $next = $response->json('links.next');
        $this->assertIsString($next);
        $this->assertStringContainsString('per_page=2', $next);
        $this->assertStringContainsString('search=Paged', $next);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeUser(string $role, ?Branch $branch, array $overrides = []): User
    {
        return User::factory()->create(array_merge([
            'role' => $role,
            'branch_id' => $branch?->id,
        ], $overrides));
    }

    /**
     * @param  array<mixed>  $data
     */
    private function assertNoSensitiveKeys(array $data): void
    {
        $forbidden = [
            'password',
            'password_hash',
            'remember_token',
            'session_version',
            'token',
            'access_token',
        ];

        foreach ($data as $key => $value) {
            if (is_string($key)) {
                $this->assertNotContains($key, $forbidden);
            }

            if (is_array($value)) {
                $this->assertNoSensitiveKeys($value);
            }
        }
    }
}
