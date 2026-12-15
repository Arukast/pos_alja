<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

final class UuidValidationPortabilityApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branch;

    private User $owner;

    private User $designer;

    private Customer $customer;

    private ProductCategory $category;

    private Product $product;

    /** @var list<list<mixed>> */
    private array $capturedBindings = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = $this->branch('UUID Branch');
        $this->owner = $this->user('owner', null);
        $this->designer = $this->user('designer', $this->branch);
        $this->customer = Customer::create([
            'name' => 'UUID Customer',
            'type' => 'Reguler',
        ]);
        $this->category = ProductCategory::create(['name' => 'UUID Category']);
        $this->product = Product::forceCreate([
            'branch_id' => $this->branch->id,
            'name' => 'UUID Product',
            'selling_unit' => 'pcs',
            'product_category_id' => $this->category->id,
            'price' => '1000.00',
            'cost' => '500.00',
            'requires_material' => false,
            'requires_design' => false,
            'uses_attributes' => false,
            'is_active' => true,
        ]);

        DB::listen(function (QueryExecuted $query): void {
            $this->capturedBindings[] = $query->bindings;
        });
    }

    public function test_store_product_malformed_uuid_arrays_are_rejected_without_db_queries(): void
    {
        $requiredTypeToken = 'malformed-required-type-id';
        $this->assertMalformedUuidRejected(
            $this->owner,
            'POST',
            '/api/v1/products',
            $this->productPayload([
                'required_attribute_type_ids' => [$requiredTypeToken],
            ]),
            [$requiredTypeToken],
            ['required_attribute_type_ids.0'],
        );

        $variantMaterialToken = 'malformed-variant-material';
        $this->assertMalformedUuidRejected(
            $this->owner,
            'POST',
            '/api/v1/products',
            $this->productPayload([
                'variants' => [[
                    'name' => 'Variant A',
                    'material_id' => $variantMaterialToken,
                ]],
            ]),
            [$variantMaterialToken],
            ['variants.0.material_id'],
        );
    }

    public function test_store_product_other_malformed_uuid_fields_are_rejected_without_db_queries(): void
    {
        $token = 'malformed-store-product-id';
        $this->assertMalformedUuidRejected(
            $this->owner,
            'POST',
            '/api/v1/products',
            $this->productPayload([
                'branch_id' => $token,
            ]),
            [$token],
            ['branch_id'],
        );

        $materialToken = 'malformed-material-ids';
        $this->assertMalformedUuidRejected(
            $this->owner,
            'POST',
            '/api/v1/products',
            $this->productPayload([
                'material_ids' => [$materialToken],
            ]),
            [$materialToken],
            ['material_ids.0'],
        );

        $attributeTypeToken = 'malformed-attribute-type-ids';
        $this->assertMalformedUuidRejected(
            $this->owner,
            'POST',
            '/api/v1/products',
            $this->productPayload([
                'attribute_type_ids' => [$attributeTypeToken],
            ]),
            [$attributeTypeToken],
            ['attribute_type_ids.0'],
        );

        $attributeToken = 'malformed-attribute-ids';
        $this->assertMalformedUuidRejected(
            $this->owner,
            'POST',
            '/api/v1/products',
            $this->productPayload([
                'attribute_ids' => [$attributeToken],
            ]),
            [$attributeToken],
            ['attribute_ids.0'],
        );
    }

    public function test_product_malformed_uuid_rules_bail_before_other_rules(): void
    {
        $storeToken = 'malformed-duplicate-store-material';
        $store = $this->actingAs($this->owner)->postJson('/api/v1/products', $this->productPayload([
            'material_ids' => [$storeToken, $storeToken],
        ]));
        $store->assertStatus(422);
        $storeErrors = $store->json('errors');
        $this->assertIsArray($storeErrors);
        $this->assertCount(1, $storeErrors['material_ids.0']);

        $requiredToken = 'malformed-duplicate-required-type';
        $required = $this->actingAs($this->owner)->postJson('/api/v1/products', $this->productPayload([
            'required_attribute_type_ids' => [$requiredToken, $requiredToken],
        ]));
        $required->assertStatus(422);
        $requiredErrors = $required->json('errors');
        $this->assertIsArray($requiredErrors);
        $this->assertCount(1, $requiredErrors['required_attribute_type_ids.0']);

        $updateToken = 'malformed-duplicate-update-material';
        $update = $this->actingAs($this->owner)->putJson(
            "/api/v1/products/{$this->product->id}",
            $this->productPayload([
                'material_ids' => [$updateToken, $updateToken],
            ]),
        );
        $update->assertStatus(422);
        $updateErrors = $update->json('errors');
        $this->assertIsArray($updateErrors);
        $this->assertCount(1, $updateErrors['material_ids.0']);

        $updateRequiredToken = 'malformed-duplicate-update-required-type';
        $updateRequired = $this->actingAs($this->owner)->putJson(
            "/api/v1/products/{$this->product->id}",
            $this->productPayload([
                'required_attribute_type_ids' => [$updateRequiredToken, $updateRequiredToken],
            ]),
        );
        $updateRequired->assertStatus(422);
        $updateRequiredErrors = $updateRequired->json('errors');
        $this->assertIsArray($updateRequiredErrors);
        $this->assertCount(1, $updateRequiredErrors['required_attribute_type_ids.0']);
    }

    public function test_update_product_malformed_uuid_fields_are_rejected_without_db_queries(): void
    {
        $requiredTypeToken = 'malformed-update-required-type';
        $this->assertMalformedUuidRejected(
            $this->owner,
            'PUT',
            "/api/v1/products/{$this->product->id}",
            $this->productPayload([
                'required_attribute_type_ids' => [$requiredTypeToken],
            ]),
            [$requiredTypeToken],
            ['required_attribute_type_ids.0'],
        );

        $variantMaterialToken = 'malformed-update-variant-material';
        $this->assertMalformedUuidRejected(
            $this->owner,
            'PUT',
            "/api/v1/products/{$this->product->id}",
            $this->productPayload([
                'variants' => [[
                    'name' => 'Variant B',
                    'material_id' => $variantMaterialToken,
                ]],
            ]),
            [$variantMaterialToken],
            ['variants.0.material_id'],
        );

        foreach ([
            ['branch_id', ['branch_id' => 'malformed-update-branch'], 'malformed-update-branch'],
            ['material_ids.0', ['material_ids' => ['malformed-update-material-id']], 'malformed-update-material-id'],
            ['attribute_type_ids.0', ['attribute_type_ids' => ['malformed-update-type-id']], 'malformed-update-type-id'],
            ['attribute_ids.0', ['attribute_ids' => ['malformed-update-attribute-id']], 'malformed-update-attribute-id'],
        ] as [$key, $override, $token]) {
            $this->assertMalformedUuidRejected(
                $this->owner,
                'PUT',
                "/api/v1/products/{$this->product->id}",
                $this->productPayload($override),
                [$token],
                [$key],
            );
        }
    }

    public function test_quote_malformed_uuid_fields_are_rejected_without_db_queries(): void
    {
        $productToken = 'malformed-quote-product';
        $this->assertMalformedUuidRejected(
            $this->designer,
            'POST',
            '/api/v1/quotes',
            $this->quotePayload(['product_id' => $productToken]),
            [$productToken],
            ['product_id'],
        );

        $materialToken = 'malformed-quote-material';
        $this->assertMalformedUuidRejected(
            $this->designer,
            'POST',
            '/api/v1/quotes',
            $this->quotePayload(['material_id' => $materialToken]),
            [$materialToken],
            ['material_id'],
        );

        $variantToken = 'malformed-quote-variant';
        $this->assertMalformedUuidRejected(
            $this->designer,
            'POST',
            '/api/v1/quotes',
            $this->quotePayload(['variant_id' => $variantToken]),
            [$variantToken],
            ['variant_id'],
        );

        $attributeToken = 'malformed-quote-attribute';
        $this->assertMalformedUuidRejected(
            $this->designer,
            'POST',
            '/api/v1/quotes',
            $this->quotePayload([
                'selected_attributes' => [$attributeToken],
                'attribute_quantities' => [$attributeToken => 1],
            ]),
            [$attributeToken],
            ['selected_attributes.0'],
        );
    }

    public function test_quote_malformed_selected_attributes_without_quantities_are_rejected_without_db_queries(): void
    {
        $attributeToken = 'malformed-quote-selected-attribute';

        $this->assertMalformedUuidRejected(
            $this->designer,
            'POST',
            '/api/v1/quotes',
            $this->quotePayload([
                'selected_attributes' => [$attributeToken],
            ]),
            [$attributeToken],
            ['selected_attributes.0'],
        );
    }

    public function test_store_invoice_malformed_uuid_fields_are_rejected_without_db_queries(): void
    {
        $customerToken = 'malformed-invoice-customer';
        $this->assertMalformedUuidRejected(
            $this->designer,
            'POST',
            '/api/v1/invoices',
            $this->invoicePayload(['customer_id' => $customerToken]),
            [$customerToken],
            ['customer_id'],
        );

        $productToken = 'malformed-invoice-product';
        $this->assertMalformedUuidRejected(
            $this->designer,
            'POST',
            '/api/v1/invoices',
            $this->invoicePayload([
                'items' => [[
                    'product_id' => $productToken,
                    'quantity' => 1,
                ]],
            ]),
            [$productToken],
            ['items.0.product_id'],
        );

        $materialToken = 'malformed-invoice-material';
        $this->assertMalformedUuidRejected(
            $this->designer,
            'POST',
            '/api/v1/invoices',
            $this->invoicePayload([
                'items' => [[
                    'product_id' => $this->product->id,
                    'material_id' => $materialToken,
                    'quantity' => 1,
                ]],
            ]),
            [$materialToken],
            ['items.0.material_id'],
        );

        $variantToken = 'malformed-invoice-variant';
        $this->assertMalformedUuidRejected(
            $this->designer,
            'POST',
            '/api/v1/invoices',
            $this->invoicePayload([
                'items' => [[
                    'product_id' => $this->product->id,
                    'variant_id' => $variantToken,
                    'quantity' => 1,
                ]],
            ]),
            [$variantToken],
            ['items.0.variant_id'],
        );

        $attributeToken = 'malformed-invoice-attribute';
        $this->assertMalformedUuidRejected(
            $this->designer,
            'POST',
            '/api/v1/invoices',
            $this->invoicePayload([
                'items' => [[
                    'product_id' => $this->product->id,
                    'selected_attributes' => [$attributeToken],
                    'quantity' => 1,
                ]],
            ]),
            [$attributeToken],
            ['items.0.selected_attributes.0'],
        );
    }

    public function test_update_invoice_items_malformed_uuid_fields_are_rejected_without_db_queries(): void
    {
        $invoiceId = $this->createInvoiceId();

        $idToken = 'malformed-order-item-id';
        $this->assertMalformedUuidRejected(
            $this->designer,
            'PUT',
            "/api/v1/invoices/{$invoiceId}/items",
            ['items' => [[
                'id' => $idToken,
                'product_id' => $this->product->id,
                'quantity' => 1,
            ]]],
            [$idToken],
            ['items.0.id'],
        );

        $productToken = 'malformed-update-invoice-product';
        $this->assertMalformedUuidRejected(
            $this->designer,
            'PUT',
            "/api/v1/invoices/{$invoiceId}/items",
            ['items' => [[
                'product_id' => $productToken,
                'quantity' => 1,
            ]]],
            [$productToken],
            ['items.0.product_id'],
        );

        $materialToken = 'malformed-update-invoice-material';
        $this->assertMalformedUuidRejected(
            $this->designer,
            'PUT',
            "/api/v1/invoices/{$invoiceId}/items",
            ['items' => [[
                'product_id' => $this->product->id,
                'material_id' => $materialToken,
                'quantity' => 1,
            ]]],
            [$materialToken],
            ['items.0.material_id'],
        );

        $variantToken = 'malformed-update-invoice-variant';
        $this->assertMalformedUuidRejected(
            $this->designer,
            'PUT',
            "/api/v1/invoices/{$invoiceId}/items",
            ['items' => [[
                'product_id' => $this->product->id,
                'variant_id' => $variantToken,
                'quantity' => 1,
            ]]],
            [$variantToken],
            ['items.0.variant_id'],
        );

        $attributeToken = 'malformed-update-invoice-attribute';
        $this->assertMalformedUuidRejected(
            $this->designer,
            'PUT',
            "/api/v1/invoices/{$invoiceId}/items",
            ['items' => [[
                'product_id' => $this->product->id,
                'selected_attributes' => [$attributeToken],
                'quantity' => 1,
            ]]],
            [$attributeToken],
            ['items.0.selected_attributes.0'],
        );
    }

    public function test_guest_and_wrong_role_behavior_is_unchanged(): void
    {
        $this->postJson('/api/v1/quotes', $this->quotePayload([
            'product_id' => 'malformed-guest-product',
        ]))->assertUnauthorized();

        $this->actingAs($this->designer)
            ->postJson('/api/v1/products', $this->productPayload([
                'required_attribute_type_ids' => ['malformed-forbidden-type'],
            ]))
            ->assertForbidden();
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $tokens
     * @param  list<string>  $expectedKeys
     */
    private function assertMalformedUuidRejected(
        User $actor,
        string $method,
        string $uri,
        array $payload,
        array $tokens,
        array $expectedKeys,
    ): void {
        $this->actingAs($actor);
        $this->capturedBindings = [];

        /** @var TestResponse<mixed> $response */
        $response = $this->json($method, $uri, $payload);

        $response->assertStatus(422)->assertJsonValidationErrors($expectedKeys);

        foreach ($this->capturedBindings as $bindings) {
            foreach ($bindings as $binding) {
                if (! is_string($binding)) {
                    continue;
                }

                foreach ($tokens as $token) {
                    $this->assertStringNotContainsString(
                        $token,
                        $binding,
                        "Malformed UUID token [{$token}] was bound in a database query.",
                    );
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function productPayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'UUID Product Payload',
            'branch_id' => $this->branch->id,
            'product_category_id' => $this->category->id,
            'selling_unit' => 'pcs',
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function quotePayload(array $overrides = []): array
    {
        return array_merge([
            'product_id' => $this->product->id,
            'quantity' => 1,
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function invoicePayload(array $overrides = []): array
    {
        return array_merge([
            'customer_id' => $this->customer->id,
            'items' => [[
                'product_id' => $this->product->id,
                'quantity' => 1,
            ]],
        ], $overrides);
    }

    private function createInvoiceId(): string
    {
        $response = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->invoicePayload())
            ->assertCreated();

        return (string) $response->json('invoice.id');
    }
}
