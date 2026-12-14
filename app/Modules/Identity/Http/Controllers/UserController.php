<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Identity\Http\Requests\ListUsersRequest;
use App\Modules\Identity\Http\Requests\ResetUserPasswordRequest;
use App\Modules\Identity\Http\Requests\StoreUserRequest;
use App\Modules\Identity\Http\Requests\UpdateUserRequest;
use App\Modules\Identity\Http\Resources\UserResource;
use App\Services\UserService;
use App\Support\Sorting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class UserController extends Controller
{
    public function index(ListUsersRequest $request): AnonymousResourceCollection
    {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $search = trim($request->string('search')->toString());
        $role = $request->filled('role') ? $request->string('role')->toString() : null;
        $branchId = $request->filled('branch_id') ? $request->string('branch_id')->toString() : null;
        $hasIsActive = $request->filled('is_active');
        $isActive = $request->boolean('is_active');
        $perPage = (int) ($request->validated('per_page') ?? 20);
        $includeDeleted = $request->boolean('include_deleted') && $actor->role === 'owner';

        $sort = Sorting::resolve(
            $request->only(['sort', 'direction']),
            $actor->role,
            [
                'name',
                'username',
                'email',
                'role',
                'is_active',
                'branch_id',
                'branch_name',
                'last_login_at',
                'created_at',
            ]
        );

        $query = User::query()
            ->with('branch')
            ->when($actor->role === 'manager', function (Builder $query) use ($actor): void {
                $query->where('users.branch_id', $actor->branch_id)
                    ->whereIn('users.role', ['cashier', 'designer', 'production']);
            })
            ->when(
                $actor->role === 'owner' && $branchId !== null && $branchId !== '' && $branchId !== 'all',
                fn (Builder $query) => $query->where('users.branch_id', $branchId)
            )
            ->when(
                $includeDeleted,
                fn (Builder $query) => $query->withTrashed()
            )
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->whereLike('users.name', "%{$search}%", false)
                        ->orWhereLike('users.username', "%{$search}%", false)
                        ->orWhereLike('users.email', "%{$search}%", false)
                        ->orWhereLike('users.phone', "%{$search}%", false);
                });
            })
            ->when(
                $role !== null && $role !== '',
                fn (Builder $query) => $query->where('users.role', $role)
            )
            ->when(
                $hasIsActive,
                fn (Builder $query) => $query->where('users.is_active', $isActive)
            );

        if ($sort !== null && in_array($sort['column'], ['branch_id', 'branch_name'], true)) {
            $query->leftJoin('branches', 'branches.id', '=', 'users.branch_id')
                ->select('users.*')
                ->orderByRaw('CASE WHEN branches.name IS NULL THEN 1 ELSE 0 END ASC')
                ->orderBy('branches.name', $sort['direction'])
                ->orderBy('users.id', $sort['direction']);
        } elseif ($sort === null) {
            $query->orderBy('users.name');
        } else {
            Sorting::apply($query, $sort);
        }

        return UserResource::collection($query->paginate($perPage)->withQueryString());
    }

    public function show(User $user): JsonResponse
    {
        Gate::authorize('view', $user);

        $user->loadMissing('branch');

        return response()->json([
            'user' => new UserResource($user),
        ]);
    }

    public function store(StoreUserRequest $request, UserService $service): JsonResponse
    {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $created = $service->createUser($request->validated(), $actor);

        return response()->json([
            'user' => new UserResource($created->loadMissing('branch')),
        ], 201);
    }

    public function update(
        UpdateUserRequest $request,
        User $user,
        UserService $service
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $updated = $service->updateUser($user, $request->validated(), $actor);

        return response()->json([
            'user' => new UserResource($updated->loadMissing('branch')),
        ]);
    }

    public function resetPassword(
        ResetUserPasswordRequest $request,
        User $user,
        UserService $service
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $updated = $service->resetPassword(
            $user,
            (string) $request->validated('password'),
            $actor
        );

        return response()->json([
            'message' => 'Kata sandi pengguna berhasil direset.',
            'user' => new UserResource($updated->loadMissing('branch')),
        ]);
    }

    public function revokeSessions(User $user, UserService $service): JsonResponse
    {
        Gate::authorize('revokeSessions', $user);

        $actor = request()->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $service->revokeSessions($user, $actor);

        return response()->json([
            'message' => 'Semua sesi pengguna telah diakhiri.',
        ]);
    }

    public function status(User $user, UserService $service): JsonResponse
    {
        Gate::authorize('update', $user);

        $actor = request()->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $updated = $service->toggleUserStatus($user, $actor);

        return response()->json([
            'user' => new UserResource($updated->loadMissing('branch')),
        ]);
    }

    public function destroy(User $user, UserService $service): Response
    {
        Gate::authorize('delete', $user);

        $actor = request()->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $service->deleteUser($user, $actor);

        return response()->noContent();
    }

    public function restore(string $user, UserService $service): JsonResponse
    {
        $target = User::query()->withTrashed()->findOrFail($user);

        Gate::authorize('restore', $target);

        $actor = request()->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $service->restoreUser($target, $actor);

        return response()->json([
            'user' => new UserResource($target->refresh()->loadMissing('branch')),
        ]);
    }
}
