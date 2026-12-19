<?php

declare(strict_types=1);

namespace App\Modules\Sales\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\User;
use App\Modules\Sales\Actions\ArchiveCustomer;
use App\Modules\Sales\Actions\CreateCustomer;
use App\Modules\Sales\Actions\RestoreCustomer;
use App\Modules\Sales\Actions\UpdateCustomer;
use App\Modules\Sales\Http\Requests\CustomerSummaryRequest;
use App\Modules\Sales\Http\Requests\ListCustomersRequest;
use App\Modules\Sales\Http\Requests\StoreCustomerRequest;
use App\Modules\Sales\Http\Requests\UpdateCustomerRequest;
use App\Modules\Sales\Http\Resources\CustomerResource;
use App\Modules\Sales\Http\Resources\InvoiceResource;
use App\Modules\Sales\Queries\CustomerList;
use App\Modules\Sales\Queries\CustomerSummaryQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class CustomerController extends Controller
{
    public function index(ListCustomersRequest $request, CustomerList $customers): AnonymousResourceCollection
    {
        $actor = $this->resolveActor($request);
        $filters = $request->validated();
        $rawSearch = $filters['search'] ?? null;
        $search = is_string($rawSearch) ? trim($rawSearch) : '';

        return CustomerResource::collection(
            $customers->paginate(
                $search === '' ? null : $search,
                $actor->role,
                $filters
            )
        );
    }

    public function summary(
        CustomerSummaryRequest $request,
        string $customer,
        CustomerSummaryQuery $query
    ): JsonResponse {
        $actor = $this->resolveActor($request);
        $model = $actor->role === 'owner'
            ? Customer::query()->withTrashed()->find($customer)
            : Customer::query()->find($customer);

        if (! $model instanceof Customer) {
            abort(404);
        }

        $data = $query->get(
            $model,
            $request->resolvedBranchId(),
            $request->page()
        );

        return response()->json([
            'customer' => new CustomerResource($model),
            'summary' => $data['summary'],
            'recent_invoices' => InvoiceResource::collection($data['recent_invoices'])
                ->response($request)
                ->getData(true),
        ]);
    }

    public function store(
        StoreCustomerRequest $request,
        CreateCustomer $action
    ): JsonResponse {
        $actor = $this->resolveActor($request);
        $customer = $action->execute($request->validated(), $actor);

        return response()->json([
            'customer' => new CustomerResource($customer),
        ], 201);
    }

    public function update(
        UpdateCustomerRequest $request,
        Customer $customer,
        UpdateCustomer $action
    ): JsonResponse {
        $actor = $this->resolveActor($request);
        $updated = $action->execute($customer, $request->validated(), $actor);

        return response()->json([
            'customer' => new CustomerResource($updated),
        ]);
    }

    public function destroy(
        Request $request,
        Customer $customer,
        ArchiveCustomer $action
    ): Response {
        $actor = $this->resolveActor($request);
        Gate::authorize('delete', $customer);
        $action->execute($customer, $actor);

        return response()->noContent();
    }

    public function restore(
        Request $request,
        string $customer,
        RestoreCustomer $action
    ): JsonResponse {
        $actor = $this->resolveActor($request);
        $model = Customer::query()->withTrashed()->findOrFail($customer);
        Gate::authorize('restore', $model);
        $restored = $action->execute($model, $actor);

        return response()->json([
            'customer' => new CustomerResource($restored),
        ]);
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
