<?php

declare(strict_types=1);

namespace App\Modules\Sales\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Expense;
use App\Models\User;
use App\Modules\Sales\Actions\RecordExpense;
use App\Modules\Sales\Actions\VoidExpense;
use App\Modules\Sales\Http\Requests\ListExpensesRequest;
use App\Modules\Sales\Http\Requests\StoreExpenseRequest;
use App\Modules\Sales\Http\Requests\VoidExpenseRequest;
use App\Modules\Sales\Http\Resources\ExpenseResource;
use App\Modules\Sales\Queries\ExpenseList;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

final class ExpenseController extends Controller
{
    public function index(ListExpensesRequest $request, ExpenseList $expenses): AnonymousResourceCollection
    {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $filters = $request->validated();
        $branchId = $filters['branch_id'] ?? null;
        $from = $filters['from'] ?? null;
        $to = $filters['to'] ?? null;
        $sort = $filters['sort'] ?? null;
        $direction = $filters['direction'] ?? null;
        $category = $filters['category'] ?? null;
        $paymentMethod = $filters['payment_method'] ?? null;

        return ExpenseResource::collection($expenses->paginate(
            $actor,
            [
                'branch_id' => is_string($branchId) ? $branchId : null,
                'from' => is_string($from) ? $from : null,
                'to' => is_string($to) ? $to : null,
                'category' => is_string($category) ? $category : null,
                'payment_method' => is_string($paymentMethod) ? $paymentMethod : null,
                'sort' => is_string($sort) ? $sort : null,
                'direction' => is_string($direction) ? $direction : null,
            ],
            (int) ($filters['per_page'] ?? 20),
        ));
    }

    public function store(
        StoreExpenseRequest $request,
        RecordExpense $action
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $expense = $action->execute($request->validated(), $actor);

        return response()->json([
            'expense' => new ExpenseResource($expense),
        ], 201);
    }

    public function void(
        VoidExpenseRequest $request,
        Expense $expense,
        VoidExpense $action
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $voided = $action->execute($expense, (string) $request->validated('reason'), $actor);

        return response()->json([
            'expense' => new ExpenseResource($voided),
        ], 200);
    }
}
