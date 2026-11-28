<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\Sorting;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\TestCase;

class SortingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $capsule = new Capsule;
        $capsule->addConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        $capsule->bootEloquent();

        $app = new Container;
        $app->singleton('validator', static fn (): Factory => new Factory(
            new Translator(new ArrayLoader, 'en')
        ));
        Facade::setFacadeApplication($app);
    }

    protected function tearDown(): void
    {
        Model::unsetConnectionResolver();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);

        parent::tearDown();
    }

    public function test_resolve_returns_null_when_no_sort_is_requested(): void
    {
        $this->assertNull(Sorting::resolve([], 'owner', ['name', 'created_at']));
    }

    public function test_resolve_defaults_direction_to_asc(): void
    {
        $this->assertSame(
            ['column' => 'name', 'direction' => 'asc'],
            Sorting::resolve(['sort' => 'name'], 'owner', ['name', 'created_at'])
        );
    }

    public function test_resolve_accepts_allowed_column_and_desc_direction(): void
    {
        $this->assertSame(
            ['column' => 'created_at', 'direction' => 'desc'],
            Sorting::resolve(['sort' => 'created_at', 'direction' => 'desc'], 'owner', ['name', 'created_at'])
        );
    }

    public function test_resolve_rejects_unknown_column(): void
    {
        try {
            Sorting::resolve(['sort' => 'secret'], 'owner', ['name', 'created_at']);
            $this->fail('Expected a ValidationException for an unknown column.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('sort', $exception->errors());
        }
    }

    public function test_resolve_rejects_invalid_direction(): void
    {
        try {
            Sorting::resolve(['sort' => 'name', 'direction' => 'sideways'], 'owner', ['name']);
            $this->fail('Expected a ValidationException for an invalid direction.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('direction', $exception->errors());
        }
    }

    public function test_resolve_rejects_column_restricted_for_role(): void
    {
        try {
            Sorting::resolve(
                ['sort' => 'cost'],
                'production',
                ['name', 'cost'],
                ['cost' => ['production']]
            );
            $this->fail('Expected a ValidationException for a role-restricted column.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('sort', $exception->errors());
        }
    }

    public function test_resolve_rejects_column_in_flat_restricted_list(): void
    {
        try {
            Sorting::resolve(['sort' => 'cost'], 'owner', ['name', 'cost'], ['cost']);
            $this->fail('Expected a ValidationException for a flat restricted column.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('sort', $exception->errors());
        }
    }

    public function test_resolve_rejects_non_string_sort(): void
    {
        try {
            Sorting::resolve(['sort' => ['name']], 'owner', ['name']);
            $this->fail('Expected a ValidationException for a non-string sort.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('sort', $exception->errors());
        }
    }

    public function test_resolve_honours_custom_default_direction(): void
    {
        $this->assertSame(
            ['column' => 'name', 'direction' => 'desc'],
            Sorting::resolve(['sort' => 'name'], 'owner', ['name'], [], 'desc')
        );
    }

    public function test_apply_adds_requested_order_then_id_tiebreaker(): void
    {
        $query = Sorting::apply(SortableItem::query(), ['column' => 'name', 'direction' => 'asc']);

        $this->assertSame(
            'select * from "sortable_items" order by "name" asc, "id" asc',
            $query->toSql()
        );
    }

    public function test_apply_leaves_default_order_untouched_when_sort_is_null(): void
    {
        $query = SortableItem::query()->orderBy('created_at', 'desc');
        $before = $query->toSql();

        $result = Sorting::apply($query, null);

        $this->assertSame($query, $result);
        $this->assertSame($before, $result->toSql());
        $this->assertSame(
            'select * from "sortable_items" order by "created_at" desc',
            $result->toSql()
        );
    }
}

final class SortableItem extends Model
{
    protected $table = 'sortable_items';

    public $timestamps = false;
}
