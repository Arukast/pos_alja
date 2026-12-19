<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Branch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

final class AttributeTypeAllowMultipleApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branch;

    private User $owner;

    private User $manager;

    private User $cashier;

    private User $designer;

    private User $production;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = $this->branch('Branch One');
        $this->owner = $this->user('owner', null);
        $this->manager = $this->user('manager', $this->branch);
        $this->cashier = $this->user('cashier', $this->branch);
        $this->designer = $this->user('designer', $this->branch);
        $this->production = $this->user('production', $this->branch);
    }

    public function test_guest_receives_401_when_writing_attribute_types(): void
    {
        $this->postJson('/api/v1/attribute-types', [
            'name' => 'Guest Type',
            'allow_multiple' => true,
        ])->assertUnauthorized();

        $this->putJson('/api/v1/attribute-types/cut', [
            'name' => 'Cut',
            'allow_multiple' => true,
        ])->assertUnauthorized();
    }

    public function test_non_owner_roles_receive_403_when_writing_attribute_types(): void
    {
        $branchlessManager = $this->user('manager', null);

        foreach ([
            $this->manager,
            $branchlessManager,
            $this->cashier,
            $this->designer,
            $this->production,
        ] as $actor) {
            $this->actingAs($actor)
                ->postJson('/api/v1/attribute-types', [
                    'name' => 'Forbidden Type',
                    'allow_multiple' => true,
                ])
                ->assertForbidden();

            $this->actingAs($actor)
                ->putJson('/api/v1/attribute-types/cut', [
                    'name' => 'Cut',
                    'allow_multiple' => true,
                ])
                ->assertForbidden();
        }

        $this->assertDatabaseMissing('attribute_types', ['name' => 'Forbidden Type']);
        $this->assertDatabaseHas('attribute_types', ['slug' => 'cut', 'allow_multiple' => false]);
    }

    public function test_manager_lists_allow_multiple_but_branchless_manager_and_other_roles_cannot(): void
    {
        $rows = $this->actingAs($this->manager)
            ->getJson('/api/v1/attribute-types')
            ->assertOk()
            ->json('data');

        foreach ($rows as $row) {
            $this->assertArrayHasKey('allow_multiple', $row);
            $this->assertIsBool($row['allow_multiple']);
        }

        $cut = collect($rows)->firstWhere('slug', 'cut');
        $this->assertNotNull($cut);
        $this->assertFalse($cut['allow_multiple']);

        $this->actingAs($this->user('manager', null))
            ->getJson('/api/v1/attribute-types')
            ->assertForbidden();
        $this->actingAs($this->cashier)
            ->getJson('/api/v1/attribute-types')
            ->assertForbidden();
        $this->actingAs($this->designer)
            ->getJson('/api/v1/attribute-types')
            ->assertForbidden();
        $this->actingAs($this->production)
            ->getJson('/api/v1/attribute-types')
            ->assertForbidden();
    }

    public function test_paginated_list_exposes_allow_multiple_on_later_pages(): void
    {
        $this->actingAs($this->owner)
            ->postJson('/api/v1/attribute-types', [
                'name' => 'Paged Multi',
                'allow_multiple' => true,
            ])
            ->assertCreated();

        $pageOne = $this->actingAs($this->manager)
            ->getJson('/api/v1/attribute-types?per_page=2&page=1')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 2)
            ->assertJsonPath('meta.total', 4)
            ->assertJsonPath('meta.last_page', 2);

        $pageTwo = $this->actingAs($this->manager)
            ->getJson('/api/v1/attribute-types?per_page=2&page=2')
            ->assertOk()
            ->json('data');

        foreach ([...$pageOne->json('data'), ...$pageTwo] as $row) {
            $this->assertArrayHasKey('allow_multiple', $row);
            $this->assertIsBool($row['allow_multiple']);
        }

        $pagedMulti = collect($pageTwo)->firstWhere('slug', 'paged-multi');
        $this->assertNotNull($pagedMulti);
        $this->assertTrue($pagedMulti['allow_multiple']);
    }

    public function test_validation_rejects_non_boolean_allow_multiple(): void
    {
        foreach (['not-a-bool', 2, null, ['yes']] as $value) {
            $this->actingAs($this->owner)
                ->postJson('/api/v1/attribute-types', [
                    'name' => 'Invalid '.Str::random(6),
                    'allow_multiple' => $value,
                ])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('allow_multiple');

            $this->actingAs($this->owner)
                ->putJson('/api/v1/attribute-types/cut', [
                    'name' => 'Cut',
                    'allow_multiple' => $value,
                ])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('allow_multiple');
        }

        $this->assertDatabaseHas('attribute_types', ['slug' => 'cut', 'allow_multiple' => false]);
    }

    public function test_owner_creates_and_updates_allow_multiple_and_endpoints_expose_boolean(): void
    {
        $default = $this->actingAs($this->owner)
            ->postJson('/api/v1/attribute-types', ['name' => 'Default Single'])
            ->assertCreated()
            ->assertJsonPath('attribute_type.allow_multiple', false)
            ->json('attribute_type');

        $this->assertDatabaseHas('attribute_types', [
            'id' => $default['id'],
            'allow_multiple' => false,
        ]);

        $multiple = $this->actingAs($this->owner)
            ->postJson('/api/v1/attribute-types', [
                'name' => 'Multi Finishing',
                'allow_multiple' => true,
            ])
            ->assertCreated()
            ->assertJsonPath('attribute_type.allow_multiple', true)
            ->json('attribute_type');

        $this->assertDatabaseHas('attribute_types', [
            'id' => $multiple['id'],
            'allow_multiple' => true,
        ]);

        $single = $this->actingAs($this->owner)
            ->postJson('/api/v1/attribute-types', [
                'name' => 'Explicit Single',
                'allow_multiple' => false,
            ])
            ->assertCreated()
            ->assertJsonPath('attribute_type.allow_multiple', false)
            ->json('attribute_type');

        $this->assertDatabaseHas('attribute_types', [
            'id' => $single['id'],
            'allow_multiple' => false,
        ]);

        $rows = collect(
            $this->actingAs($this->owner)
                ->getJson('/api/v1/attribute-types')
                ->assertOk()
                ->json('data')
        )->keyBy('slug');

        $this->assertTrue($rows['multi-finishing']['allow_multiple']);
        $this->assertFalse($rows['explicit-single']['allow_multiple']);
        $this->assertFalse($rows['default-single']['allow_multiple']);
        $this->assertFalse($rows['cut']['allow_multiple']);

        $this->actingAs($this->owner)
            ->putJson('/api/v1/attribute-types/multi-finishing', [
                'name' => 'Multi Finishing',
                'allow_multiple' => false,
            ])
            ->assertOk()
            ->assertJsonPath('attribute_type.allow_multiple', false);

        $this->assertDatabaseHas('attribute_types', [
            'slug' => 'multi-finishing',
            'allow_multiple' => false,
        ]);

        $this->actingAs($this->owner)
            ->putJson('/api/v1/attribute-types/cut', [
                'name' => 'Cut',
                'allow_multiple' => true,
            ])
            ->assertOk()
            ->assertJsonPath('attribute_type.allow_multiple', true);

        $this->assertDatabaseHas('attribute_types', [
            'slug' => 'cut',
            'allow_multiple' => true,
        ]);

        $this->actingAs($this->owner)
            ->putJson('/api/v1/attribute-types/cut', ['name' => 'Cutting'])
            ->assertOk()
            ->assertJsonPath('attribute_type.allow_multiple', true);

        $this->assertDatabaseHas('attribute_types', [
            'slug' => 'cut',
            'allow_multiple' => true,
        ]);
    }

    public function test_production_forbidden_responses_contain_no_data_or_money_keys(): void
    {
        $responses = [
            $this->actingAs($this->production)
                ->getJson('/api/v1/attribute-types')
                ->assertForbidden(),
            $this->actingAs($this->production)
                ->postJson('/api/v1/attribute-types', [
                    'name' => 'Production Type',
                    'allow_multiple' => true,
                ])
                ->assertForbidden(),
            $this->actingAs($this->production)
                ->putJson('/api/v1/attribute-types/cut', [
                    'name' => 'Cut',
                    'allow_multiple' => true,
                ])
                ->assertForbidden(),
        ];

        foreach ($responses as $response) {
            $json = $response->json();
            $this->assertIsArray($json);

            foreach (['data', 'attribute_type', 'price', 'cost', 'allow_multiple'] as $key) {
                $this->assertArrayNotHasKey($key, $json);
            }
        }
    }
}
