<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\StockLedger;
use App\Models\User;
use App\Modules\Catalog\Actions\ExportStockLedgers;
use App\Modules\Catalog\Http\Requests\ExportStockLedgersRequest;
use App\Modules\Catalog\Http\Requests\ListStockLedgersRequest;
use App\Modules\Catalog\Http\Resources\StockLedgerResource;
use App\Modules\Catalog\Queries\CatalogQueries;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class StockLedgerController extends Controller
{
    public function index(ListStockLedgersRequest $request, CatalogQueries $queries): AnonymousResourceCollection
    {
        $actor = $this->resolveActor($request);

        Gate::authorize('viewStockLedgers', StockLedger::class);

        return StockLedgerResource::collection($queries->stockLedgers($actor, $request->validated()));
    }

    public function export(
        ExportStockLedgersRequest $request,
        CatalogQueries $queries,
        ExportStockLedgers $action
    ): StreamedResponse {
        $actor = $this->resolveActor($request);
        $filters = $request->validated();
        $format = is_string($filters['format'] ?? null) ? $filters['format'] : 'xlsx';
        unset($filters['format']);

        return $action->execute($actor, $filters, $format);
    }

    private function resolveActor(Request $request): User
    {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        return $actor;
    }
}
