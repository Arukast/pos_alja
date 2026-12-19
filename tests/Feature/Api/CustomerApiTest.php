<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Feature coverage for customer creation and search in the Sales module. */
final class CustomerApiTest extends TestCase
{
    use RefreshDatabase;

    /** Guests cannot create customers. */
    public function test_guest_cannot_create_customer(): void
    {
        $this->postJson('/api/v1/customers', [])->assertUnauthorized();
    }

    /** Designers may create a customer with required name and institution only. */
    public function test_designer_creates_customer_with_optional_contact_fields(): void
    {
        $branch = Branch::create(['name' => 'Customer Branch', 'code' => 'CUST']);
        $designer = User::factory()->create(['role' => 'designer', 'branch_id' => $branch->id]);

        $this->actingAs($designer)->postJson('/api/v1/customers', [
            'name' => 'Sekolah Contoh',
            'institution' => 'Sekolah',
        ])->assertCreated()
            ->assertJsonPath('customer.name', 'Sekolah Contoh')
            ->assertJsonPath('customer.institution', 'Sekolah')
            ->assertJsonPath('customer.phone', null)
            ->assertJsonPath('customer.email', null);
    }

    /** Name and institution are required, and the institution must use an allowed category. */
    public function test_customer_requires_name_and_allowed_institution(): void
    {
        $branch = Branch::create(['name' => 'Validation Branch', 'code' => 'VAL']);
        $designer = User::factory()->create(['role' => 'designer', 'branch_id' => $branch->id]);

        $this->actingAs($designer)->postJson('/api/v1/customers', [
            'phone' => '0812345678',
            'institution' => 'Lainnya',
        ])->assertUnprocessable()->assertJsonValidationErrors(['name', 'institution']);
    }

    /** The customer type is limited to the supported pricing tiers. */
    public function test_customer_type_must_be_reguler_or_reseller(): void
    {
        $branch = Branch::create(['name' => 'Type Branch', 'code' => 'TYPE']);
        $designer = User::factory()->create(['role' => 'designer', 'branch_id' => $branch->id]);

        $this->actingAs($designer)->postJson('/api/v1/customers', [
            'name' => 'Mitra Contoh',
            'institution' => 'Sekolah',
            'type' => 'Mitra',
        ])->assertUnprocessable()->assertJsonValidationErrors(['type']);
    }

    /** Creating a customer records the actor, branch, and contact fields. */
    public function test_customer_creation_writes_create_audit(): void
    {
        $branch = Branch::create(['name' => 'Audit Branch', 'code' => 'AUD']);
        $designer = User::factory()->create(['role' => 'designer', 'branch_id' => $branch->id]);

        $response = $this->actingAs($designer)->postJson('/api/v1/customers', [
            'name' => 'Sekolah Audit',
            'phone' => '0812345678',
            'email' => 'audit@example.test',
            'address' => 'Jalan Audit 1',
            'institution' => 'Sekolah',
        ])->assertCreated();

        $customerId = (string) $response->json('customer.id');

        $log = ActivityLog::query()
            ->where('action', 'CREATE')
            ->where('model_type', Customer::class)
            ->where('model_id', $customerId)
            ->firstOrFail();

        $this->assertSame($designer->id, $log->user_id);
        $this->assertSame($designer->username, $log->username);
        $this->assertSame('designer', $log->role);
        $this->assertSame($branch->id, $log->branch_id);

        $this->assertSame('Sekolah Audit', $log->payload['name']);
        $this->assertSame('0812345678', $log->payload['phone']);
        $this->assertSame('audit@example.test', $log->payload['email']);
        $this->assertSame('Jalan Audit 1', $log->payload['address']);
        $this->assertSame('Sekolah', $log->payload['institution']);
        $this->assertSame(['Sekolah'], $log->payload['institutions']);
        $this->assertSame('Reguler', $log->payload['type']);

        $this->assertSame(1, ActivityLog::query()
            ->where('model_type', Customer::class)
            ->where('model_id', $customerId)
            ->count());
    }

    /** Rejected or invalid customer writes leave no audit row. */
    public function test_unauthorized_and_invalid_customer_writes_do_not_write_audit(): void
    {
        $branch = Branch::create(['name' => 'Guard Branch', 'code' => 'GRD']);
        $designer = User::factory()->create(['role' => 'designer', 'branch_id' => $branch->id]);
        $production = User::factory()->create(['role' => 'production', 'branch_id' => $branch->id]);

        $this->postJson('/api/v1/customers', [
            'name' => 'Guest',
            'institution' => 'Sekolah',
        ])->assertUnauthorized();

        $this->actingAs($production)->postJson('/api/v1/customers', [
            'name' => 'Blocked',
            'institution' => 'Sekolah',
        ])->assertForbidden();

        $this->actingAs($designer)->postJson('/api/v1/customers', [
            'name' => 'Tanpa Institusi',
        ])->assertUnprocessable();

        $this->assertDatabaseCount('customers', 0);
        $this->assertDatabaseCount('activity_logs', 0);
    }

    /** A reseller customer keeps the type that drives the reseller discount path. */
    public function test_designer_creates_reseller_customer(): void
    {
        $branch = Branch::create(['name' => 'Reseller Branch', 'code' => 'RSL']);
        $designer = User::factory()->create(['role' => 'designer', 'branch_id' => $branch->id]);

        $this->actingAs($designer)->postJson('/api/v1/customers', [
            'name' => 'Toko Reseller',
            'institution' => 'Masyarakat/Retail',
            'type' => 'Reseller',
        ])->assertCreated()->assertJsonPath('customer.type', 'Reseller');
    }

    /** Production cannot create or search customer records. */
    public function test_production_cannot_create_customer(): void
    {
        $branch = Branch::create(['name' => 'Production Branch', 'code' => 'PROD']);
        $production = User::factory()->create(['role' => 'production', 'branch_id' => $branch->id]);

        $this->actingAs($production)->postJson('/api/v1/customers', [
            'name' => 'Blocked',
            'institution' => 'Universitas',
        ])->assertForbidden();
    }

    /** Customer resource exposes institution and contact fields in search results. */
    public function test_customer_search_returns_institution_and_address(): void
    {
        $branch = Branch::create(['name' => 'Search Branch', 'code' => 'SRCH']);
        $designer = User::factory()->create(['role' => 'designer', 'branch_id' => $branch->id]);
        $customer = Customer::create([
            'name' => 'Universitas Contoh',
            'institution' => 'Universitas',
            'address' => 'Jalan Contoh',
        ]);

        $this->actingAs($designer)->getJson('/api/v1/customers?search=Universitas')
            ->assertOk()
            ->assertJsonFragment(['id' => $customer->id, 'institution' => 'Universitas', 'address' => 'Jalan Contoh']);
    }

    /** Name search stays case-insensitive on PostgreSQL, not just SQLite. */
    public function test_customer_search_matches_name_case_insensitively(): void
    {
        $branch = Branch::create(['name' => 'Case Branch', 'code' => 'CASE']);
        $designer = User::factory()->create(['role' => 'designer', 'branch_id' => $branch->id]);
        $customer = Customer::create([
            'name' => 'SAMA',
            'institution' => 'Universitas',
        ]);

        $this->actingAs($designer)->getJson('/api/v1/customers?search=sama')
            ->assertOk()
            ->assertJsonFragment(['id' => $customer->id, 'name' => 'SAMA']);
    }

    /** Legacy singular payloads keep working and unknown labels 422 on the carrying field. */
    public function test_legacy_singular_institution_still_works_and_invalid_label_is_rejected(): void
    {
        $branch = Branch::create(['name' => 'Legacy Branch', 'code' => 'LEG']);
        $designer = User::factory()->create(['role' => 'designer', 'branch_id' => $branch->id]);

        $this->actingAs($designer)->postJson('/api/v1/customers', [
            'name' => 'Legacy Sekolah',
            'institution' => 'Sekolah',
        ])->assertCreated()
            ->assertJsonPath('customer.institution', 'Sekolah')
            ->assertJsonPath('customer.institutions', ['Sekolah']);

        $this->actingAs($designer)->postJson('/api/v1/customers', [
            'name' => 'Legacy Lainnya',
            'institution' => 'Lainnya',
        ])->assertUnprocessable()->assertJsonValidationErrors(['institution']);

        $this->actingAs($designer)->postJson('/api/v1/customers', [
            'name' => 'Array Lainnya',
            'institutions' => ['Lainnya'],
        ])->assertUnprocessable()->assertJsonValidationErrors(['institutions.0']);
    }

    /** When both label fields are sent, the array wins over the legacy field. */
    public function test_institutions_wins_when_both_fields_are_sent(): void
    {
        $branch = Branch::create(['name' => 'Both Branch', 'code' => 'BTH']);
        $designer = User::factory()->create(['role' => 'designer', 'branch_id' => $branch->id]);

        $response = $this->actingAs($designer)->postJson('/api/v1/customers', [
            'name' => 'Both Fields',
            'institution' => 'Universitas',
            'institutions' => ['Sekolah', 'Universitas'],
        ])->assertCreated()
            ->assertJsonPath('customer.institution', 'Sekolah')
            ->assertJsonPath('customer.institutions', ['Sekolah', 'Universitas']);

        $customer = Customer::query()->findOrFail($response->json('customer.id'));
        $this->assertSame(['Sekolah', 'Universitas'], $customer->institutions);
    }

    /** Labels are stored in canonical constant order regardless of request order. */
    public function test_institutions_are_normalized_to_constant_order(): void
    {
        $branch = Branch::create(['name' => 'Order Branch', 'code' => 'ORD']);
        $designer = User::factory()->create(['role' => 'designer', 'branch_id' => $branch->id]);

        $response = $this->actingAs($designer)->postJson('/api/v1/customers', [
            'name' => 'Ordered Labels',
            'institutions' => ['Organisasi/Yayasan', 'Masyarakat/Retail'],
        ])->assertCreated()
            ->assertJsonPath('customer.institutions', ['Masyarakat/Retail', 'Organisasi/Yayasan']);

        $customer = Customer::query()->findOrFail($response->json('customer.id'));
        $this->assertSame(['Masyarakat/Retail', 'Organisasi/Yayasan'], $customer->institutions);
        $this->assertSame('Masyarakat/Retail', $customer->institution);
    }

    /** At least one label must be supplied through either field. */
    public function test_empty_or_missing_institutions_are_rejected(): void
    {
        $branch = Branch::create(['name' => 'Empty Branch', 'code' => 'EMP']);
        $designer = User::factory()->create(['role' => 'designer', 'branch_id' => $branch->id]);

        $this->actingAs($designer)->postJson('/api/v1/customers', [
            'name' => 'Empty Labels',
            'institutions' => [],
        ])->assertUnprocessable()->assertJsonValidationErrors(['institutions']);

        $this->actingAs($designer)->postJson('/api/v1/customers', [
            'name' => 'No Labels',
        ])->assertUnprocessable()->assertJsonValidationErrors(['institution', 'institutions']);
    }

    /** Owner and manager may create customers directly. */
    public function test_owner_and_manager_can_create_customer(): void
    {
        $branch = Branch::create(['name' => 'Write Branch', 'code' => 'WRT']);

        foreach (['owner', 'manager'] as $role) {
            $user = User::factory()->create(['role' => $role, 'branch_id' => $branch->id]);

            $this->actingAs($user)->postJson('/api/v1/customers', [
                'name' => ucfirst($role).' Created',
                'institution' => 'Sekolah',
            ])->assertCreated()->assertJsonPath('customer.institution', 'Sekolah');
        }
    }

    /** Branchless cashiers and designers cannot write customers. */
    public function test_branchless_cashier_and_designer_customer_writes_are_denied(): void
    {
        $customer = Customer::create([
            'name' => 'Existing Customer',
            'institution' => 'Sekolah',
            'institutions' => ['Sekolah'],
        ]);

        $cashier = User::factory()->create(['role' => 'cashier', 'branch_id' => null]);
        $designer = User::factory()->create(['role' => 'designer', 'branch_id' => null]);

        foreach ([$cashier, $designer] as $user) {
            $this->actingAs($user)->postJson('/api/v1/customers', [
                'name' => 'Branchless Create',
                'institution' => 'Sekolah',
            ])->assertForbidden();

            $this->actingAs($user)->putJson("/api/v1/customers/{$customer->id}", [
                'name' => 'Branchless Update',
                'institution' => 'Sekolah',
            ])->assertForbidden();
        }

        $this->assertDatabaseCount('customers', 1);
        $this->assertDatabaseCount('activity_logs', 0);
    }

    /** Branchless managers cannot list customers. */
    public function test_branchless_manager_cannot_list_customers(): void
    {
        $manager = User::factory()->create(['role' => 'manager', 'branch_id' => null]);

        $this->actingAs($manager)->getJson('/api/v1/customers')->assertForbidden();
    }

    /** Cashiers have read-only customer access. */
    public function test_cashier_cannot_create_customer(): void
    {
        $branch = Branch::create(['name' => 'Cashier Branch', 'code' => 'CSH']);
        $cashier = User::factory()->create(['role' => 'cashier', 'branch_id' => $branch->id]);

        $this->actingAs($cashier)->postJson('/api/v1/customers', [
            'name' => 'Blocked By Cashier',
            'institution' => 'Sekolah',
        ])->assertForbidden();

        $this->assertDatabaseCount('customers', 0);
        $this->assertDatabaseCount('activity_logs', 0);
    }

    /** Guests cannot authenticate and production cannot read or create customers. */
    public function test_guest_and_production_cannot_read_or_create_customers(): void
    {
        $this->getJson('/api/v1/customers')->assertUnauthorized();
        $this->postJson('/api/v1/customers', [
            'name' => 'Guest Create',
            'institution' => 'Sekolah',
        ])->assertUnauthorized();

        $branch = Branch::create(['name' => 'Guard Branch', 'code' => 'GBD']);
        $production = User::factory()->create(['role' => 'production', 'branch_id' => $branch->id]);

        $this->actingAs($production)->getJson('/api/v1/customers')->assertForbidden();
        $this->actingAs($production)->postJson('/api/v1/customers', [
            'name' => 'Production Create',
            'institution' => 'Sekolah',
        ])->assertForbidden();
    }

    /** Owner, manager and designer may update a customer's labels in canonical order. */
    public function test_owner_manager_and_designer_can_update_customer(): void
    {
        $branch = Branch::create(['name' => 'Update Branch', 'code' => 'UPD']);
        $customer = Customer::create([
            'name' => 'Pelanggan Lama',
            'institution' => 'Sekolah',
            'institutions' => ['Sekolah'],
        ]);

        foreach (['owner', 'manager', 'designer'] as $role) {
            $user = User::factory()->create(['role' => $role, 'branch_id' => $branch->id]);

            $this->actingAs($user)->putJson("/api/v1/customers/{$customer->id}", [
                'name' => ucfirst($role).' Updated',
                'institutions' => ['Bisnis/Perusahaan', 'Masyarakat/Retail'],
                'phone' => '0812345678',
            ])->assertOk()
                ->assertJsonPath('customer.name', ucfirst($role).' Updated')
                ->assertJsonPath('customer.phone', '0812345678')
                ->assertJsonPath('customer.institution', 'Masyarakat/Retail')
                ->assertJsonPath('customer.institutions', ['Masyarakat/Retail', 'Bisnis/Perusahaan']);
        }
    }

    /** Cashier and production cannot update a customer, leaving data and audit untouched. */
    public function test_cashier_and_production_cannot_update_customer(): void
    {
        $branch = Branch::create(['name' => 'Readonly Branch', 'code' => 'RO']);
        $customer = Customer::create([
            'name' => 'Pelanggan Terkunci',
            'institution' => 'Sekolah',
            'institutions' => ['Sekolah'],
            'phone' => '0811111111',
        ]);

        foreach (['cashier', 'production'] as $role) {
            $user = User::factory()->create(['role' => $role, 'branch_id' => $branch->id]);

            $this->actingAs($user)->putJson("/api/v1/customers/{$customer->id}", [
                'name' => 'Blocked By '.$role,
                'institutions' => ['Universitas'],
            ])->assertForbidden();
        }

        $customer->refresh();
        $this->assertSame('Pelanggan Terkunci', $customer->name);
        $this->assertSame('Sekolah', $customer->institution);
        $this->assertSame(['Sekolah'], $customer->institutions);
        $this->assertSame('0811111111', $customer->phone);
        $this->assertDatabaseCount('activity_logs', 0);
    }

    /** Guests cannot update a customer. */
    public function test_guest_cannot_update_customer(): void
    {
        $customer = Customer::create([
            'name' => 'Guest Target',
            'institution' => 'Sekolah',
            'institutions' => ['Sekolah'],
        ]);

        $this->putJson("/api/v1/customers/{$customer->id}", [
            'name' => 'Guest Update',
            'institutions' => ['Universitas'],
        ])->assertUnauthorized();

        $this->assertDatabaseCount('activity_logs', 0);
    }

    /** Updating an unknown customer returns 404 without writing an audit row. */
    public function test_unknown_customer_update_returns_404(): void
    {
        $branch = Branch::create(['name' => 'Missing Branch', 'code' => 'MIS']);
        $designer = User::factory()->create(['role' => 'designer', 'branch_id' => $branch->id]);

        $this->actingAs($designer)->putJson('/api/v1/customers/'.Str::uuid()->toString(), [
            'name' => 'Missing Customer',
            'institutions' => ['Universitas'],
        ])->assertNotFound();

        $this->assertDatabaseCount('activity_logs', 0);
    }

    /** Updating a customer writes one UPDATE audit row with actor, branch and labels. */
    public function test_update_writes_single_update_audit_with_branch(): void
    {
        $branch = Branch::create(['name' => 'Update Audit Branch', 'code' => 'UAD']);
        $designer = User::factory()->create(['role' => 'designer', 'branch_id' => $branch->id]);
        $customer = Customer::create([
            'name' => 'Audit Update',
            'institution' => 'Sekolah',
            'institutions' => ['Sekolah'],
        ]);

        $this->actingAs($designer)->putJson("/api/v1/customers/{$customer->id}", [
            'name' => 'Audit Update Baru',
            'institutions' => ['Organisasi/Yayasan', 'Bisnis/Perusahaan'],
        ])->assertOk();

        $log = ActivityLog::query()
            ->where('action', 'UPDATE')
            ->where('model_type', Customer::class)
            ->where('model_id', $customer->id)
            ->firstOrFail();

        $this->assertSame($designer->id, $log->user_id);
        $this->assertSame($designer->username, $log->username);
        $this->assertSame('designer', $log->role);
        $this->assertSame($branch->id, $log->branch_id);
        $this->assertSame('Audit Update', $log->payload['before']['name']);
        $this->assertSame(['Sekolah'], $log->payload['before']['institutions']);
        $this->assertSame('Audit Update Baru', $log->payload['after']['name']);
        $this->assertSame(['Bisnis/Perusahaan', 'Organisasi/Yayasan'], $log->payload['after']['institutions']);

        $this->assertSame(1, ActivityLog::query()
            ->where('model_type', Customer::class)
            ->where('model_id', $customer->id)
            ->count());
    }

    /** Invalid label payloads are rejected without mutating the customer or auditing. */
    public function test_update_validation_rejects_invalid_labels(): void
    {
        $branch = Branch::create(['name' => 'Invalid Branch', 'code' => 'INV']);
        $designer = User::factory()->create(['role' => 'designer', 'branch_id' => $branch->id]);
        $customer = Customer::create([
            'name' => 'Valid Labels',
            'institution' => 'Sekolah',
            'institutions' => ['Sekolah'],
        ]);

        $this->actingAs($designer)->putJson("/api/v1/customers/{$customer->id}", [
            'name' => 'Invalid Singular',
            'institution' => 'Lainnya',
        ])->assertUnprocessable()->assertJsonValidationErrors(['institution']);

        $this->actingAs($designer)->putJson("/api/v1/customers/{$customer->id}", [
            'name' => 'Invalid Array',
            'institutions' => ['Lainnya'],
        ])->assertUnprocessable()->assertJsonValidationErrors(['institutions.0']);

        $customer->refresh();
        $this->assertSame('Valid Labels', $customer->name);
        $this->assertSame(['Sekolah'], $customer->institutions);
        $this->assertDatabaseCount('activity_logs', 0);
    }

    /** The customer index paginates twenty rows per page with links and meta. */
    public function test_customer_index_is_paginated_twenty_per_page(): void
    {
        $branch = Branch::create(['name' => 'Paginate Branch', 'code' => 'PAG']);
        $designer = User::factory()->create(['role' => 'designer', 'branch_id' => $branch->id]);

        foreach (range(1, 21) as $number) {
            Customer::create([
                'name' => sprintf('Pelanggan %02d', $number),
                'institution' => 'Sekolah',
                'institutions' => ['Sekolah'],
            ]);
        }

        $response = $this->actingAs($designer)->getJson('/api/v1/customers')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 20)
            ->assertJsonPath('meta.total', 21)
            ->assertJsonCount(20, 'data');

        $this->assertNotNull($response->json('links.next'));

        $this->actingAs($designer)->getJson('/api/v1/customers?page=2')
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    /** Cashier and designer can still search by name or phone and see institution labels. */
    public function test_customer_search_still_matches_name_and_phone_and_returns_institutions(): void
    {
        $branch = Branch::create(['name' => 'Index Search Branch', 'code' => 'IDX']);
        $customer = Customer::create([
            'name' => 'Jane Contoh',
            'phone' => '0812345678',
            'institution' => 'Sekolah',
            'institutions' => ['Sekolah'],
        ]);

        foreach (['designer', 'cashier'] as $role) {
            $user = User::factory()->create(['role' => $role, 'branch_id' => $branch->id]);

            $this->actingAs($user)->getJson('/api/v1/customers?search=Jane')
                ->assertOk()
                ->assertJsonFragment(['id' => $customer->id, 'institutions' => ['Sekolah']]);

            $this->actingAs($user)->getJson('/api/v1/customers?search=081234')
                ->assertOk()
                ->assertJsonFragment(['id' => $customer->id, 'institutions' => ['Sekolah']]);
        }
    }

    /** Guests and production are denied the customer index. */
    public function test_customer_index_guest_and_production_statuses(): void
    {
        $this->getJson('/api/v1/customers')->assertUnauthorized();

        $branch = Branch::create(['name' => 'Index Guard Branch', 'code' => 'IGR']);
        $production = User::factory()->create(['role' => 'production', 'branch_id' => $branch->id]);

        $this->actingAs($production)->getJson('/api/v1/customers')->assertForbidden();
    }

    /** Sorting rejects an unknown column with a 422 on the sort key. */
    public function test_customer_list_rejects_unknown_sort_column(): void
    {
        $branch = Branch::create(['name' => 'Sort Guard Branch', 'code' => 'SGD']);
        $designer = User::factory()->create(['role' => 'designer', 'branch_id' => $branch->id]);

        $this->actingAs($designer)->getJson('/api/v1/customers?sort=not_a_column')
            ->assertUnprocessable()->assertJsonValidationErrors(['sort']);
    }

    /** Sorting rejects an invalid direction with a 422 on the direction key. */
    public function test_customer_list_rejects_invalid_direction(): void
    {
        $branch = Branch::create(['name' => 'Direction Guard Branch', 'code' => 'DGD']);
        $designer = User::factory()->create(['role' => 'designer', 'branch_id' => $branch->id]);

        $this->actingAs($designer)->getJson('/api/v1/customers?sort=name&direction=sideways')
            ->assertUnprocessable()->assertJsonValidationErrors(['direction']);
    }

    /** The customer list sorts a visible persisted column in both directions. */
    public function test_customer_list_sorts_by_allowed_column_in_both_directions(): void
    {
        $branch = Branch::create(['name' => 'Sort Branch', 'code' => 'SRT']);
        $designer = User::factory()->create(['role' => 'designer', 'branch_id' => $branch->id]);

        foreach (['Aaa Sortable Customer', 'Zzz Sortable Customer'] as $name) {
            Customer::create([
                'name' => $name,
                'institution' => 'Sekolah',
                'institutions' => ['Sekolah'],
            ]);
        }

        $this->actingAs($designer)->getJson('/api/v1/customers?search=Sortable&sort=name')
            ->assertOk()->assertJsonPath('data.0.name', 'Aaa Sortable Customer');

        $this->actingAs($designer)->getJson('/api/v1/customers?search=Sortable&sort=name&direction=desc')
            ->assertOk()->assertJsonPath('data.0.name', 'Zzz Sortable Customer');
    }

    /** Role guards still deny guests and production when a sort is supplied. */
    public function test_customer_sort_does_not_bypass_role_guards(): void
    {
        $this->getJson('/api/v1/customers?sort=name')->assertUnauthorized();

        $branch = Branch::create(['name' => 'Sort Role Branch', 'code' => 'SRB']);
        $production = User::factory()->create(['role' => 'production', 'branch_id' => $branch->id]);

        $this->actingAs($production)->getJson('/api/v1/customers?sort=name')->assertForbidden();
    }

    /** A sorted customer list keeps twenty rows on page one and does not repeat rows across pages. */
    public function test_customer_sorted_pagination_keeps_twenty_rows_per_page(): void
    {
        $branch = Branch::create(['name' => 'Sort Page Branch', 'code' => 'SPG']);
        $designer = User::factory()->create(['role' => 'designer', 'branch_id' => $branch->id]);

        foreach (range(1, 21) as $number) {
            Customer::create([
                'name' => sprintf('Sortable %02d', $number),
                'institution' => 'Sekolah',
                'institutions' => ['Sekolah'],
            ]);
        }

        $pageOne = $this->actingAs($designer)
            ->getJson('/api/v1/customers?search=Sortable&sort=name&direction=desc')
            ->assertOk()->assertJsonPath('meta.per_page', 20)->assertJsonCount(20, 'data');

        $pageTwo = $this->actingAs($designer)
            ->getJson('/api/v1/customers?search=Sortable&sort=name&direction=desc&page=2')
            ->assertOk()->assertJsonCount(1, 'data');

        $this->assertSame('Sortable 21', $pageOne->json('data.0.name'));
        $this->assertSame('Sortable 01', $pageTwo->json('data.0.name'));
    }

    /** Search matches customer email addresses case-insensitively. */
    public function test_customer_search_matches_email_case_insensitively(): void
    {
        $branch = Branch::create(['name' => 'Email Search Branch', 'code' => 'EML']);
        $designer = User::factory()->create(['role' => 'designer', 'branch_id' => $branch->id]);
        $customer = Customer::create([
            'name' => 'Email Search Customer',
            'email' => 'Budi.Santoso@Example.Test',
            'institution' => 'Sekolah',
            'institutions' => ['Sekolah'],
        ]);

        $this->actingAs($designer)
            ->getJson('/api/v1/customers?search=budi.santoso@example.test')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $customer->id);
    }

    /** The customer list filters by customer type and rejects unknown types. */
    public function test_customer_list_filters_by_type_and_rejects_invalid_type(): void
    {
        $branch = Branch::create(['name' => 'Type Filter Branch', 'code' => 'TFL']);
        $designer = User::factory()->create(['role' => 'designer', 'branch_id' => $branch->id]);

        $reseller = Customer::create([
            'name' => 'Reseller Filter',
            'institution' => 'Sekolah',
            'institutions' => ['Sekolah'],
            'type' => 'Reseller',
        ]);
        Customer::create([
            'name' => 'Reguler Filter',
            'institution' => 'Sekolah',
            'institutions' => ['Sekolah'],
            'type' => 'Reguler',
        ]);

        $this->actingAs($designer)
            ->getJson('/api/v1/customers?type=Reseller')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $reseller->id);

        $this->actingAs($designer)
            ->getJson('/api/v1/customers?type=Mitra')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['type']);
    }

    /** The customer list accepts per_page up to one hundred and rejects larger pages. */
    public function test_customer_list_supports_per_page_and_rejects_out_of_range_values(): void
    {
        $branch = Branch::create(['name' => 'Per Page Branch', 'code' => 'PPG']);
        $designer = User::factory()->create(['role' => 'designer', 'branch_id' => $branch->id]);

        foreach (range(1, 7) as $number) {
            Customer::create([
                'name' => sprintf('Per Page Customer %02d', $number),
                'institution' => 'Sekolah',
                'institutions' => ['Sekolah'],
            ]);
        }

        $this->actingAs($designer)
            ->getJson('/api/v1/customers?per_page=5')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 5)
            ->assertJsonCount(5, 'data');

        $this->actingAs($designer)
            ->getJson('/api/v1/customers?per_page=101')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['per_page']);

        $this->actingAs($designer)
            ->getJson('/api/v1/customers?per_page=0')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['per_page']);
    }

    /** Only the owner can include archived customers and archived rows expose archive metadata. */
    public function test_owner_can_include_archived_customers_with_archive_metadata(): void
    {
        $owner = User::factory()->create(['role' => 'owner', 'branch_id' => null]);

        $active = Customer::create([
            'name' => 'Active Archive Meta',
            'institution' => 'Sekolah',
            'institutions' => ['Sekolah'],
        ]);
        $archived = Customer::create([
            'name' => 'Archived Archive Meta',
            'institution' => 'Sekolah',
            'institutions' => ['Sekolah'],
        ]);
        $archived->delete();
        $archived->refresh();

        $response = $this->actingAs($owner)
            ->getJson('/api/v1/customers?include_archived=1')
            ->assertOk();

        $rows = collect($response->json('data'))->keyBy('id');

        $this->assertTrue($rows[$archived->id]['is_archived']);
        $this->assertSame($archived->deleted_at?->toIso8601String(), $rows[$archived->id]['deleted_at']);
        $this->assertFalse($rows[$active->id]['is_archived']);
        $this->assertNull($rows[$active->id]['deleted_at']);

        $this->actingAs($owner)
            ->getJson('/api/v1/customers')
            ->assertOk()
            ->assertJsonMissing(['id' => $archived->id]);
    }

    /** Non-owner roles cannot widen the customer list to archived customers. */
    public function test_non_owner_include_archived_still_excludes_archived_customers(): void
    {
        $branch = Branch::create(['name' => 'Archive Guard Branch', 'code' => 'AGB']);
        $designer = User::factory()->create(['role' => 'designer', 'branch_id' => $branch->id]);

        $active = Customer::create([
            'name' => 'Active Guard',
            'institution' => 'Sekolah',
            'institutions' => ['Sekolah'],
        ]);
        $archived = Customer::create([
            'name' => 'Archived Guard',
            'institution' => 'Sekolah',
            'institutions' => ['Sekolah'],
        ]);
        $archived->delete();

        $this->actingAs($designer)
            ->getJson('/api/v1/customers?include_archived=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $active->id)
            ->assertJsonMissing(['id' => $archived->id]);
    }
}
