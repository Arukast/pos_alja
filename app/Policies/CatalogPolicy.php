<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Attribute;
use App\Models\Product;
use App\Models\User;

final class CatalogPolicy
{
    public function viewCategories(User $user): bool
    {
        if ($user->role === 'owner') {
            return true;
        }

        return $user->role === 'manager' && $user->branch_id !== null;
    }

    public function viewAttributes(User $user): bool
    {
        if ($user->role === 'owner') {
            return true;
        }

        return $user->role === 'manager' && $user->branch_id !== null;
    }

    public function viewProducts(User $user): bool
    {
        if ($user->role === 'owner') {
            return true;
        }

        return in_array($user->role, ['manager', 'cashier', 'designer', 'production'], true)
            && $user->branch_id !== null;
    }

    public function manageProducts(User $user, ?Product $product = null): bool
    {
        if ($user->role === 'owner') {
            return true;
        }

        return $user->role === 'manager'
            && $user->branch_id !== null
            && ($product === null || $product->branch_id === $user->branch_id);
    }

    public function deleteProduct(User $user): bool
    {
        return $user->role === 'owner';
    }

    public function restoreProduct(User $user): bool
    {
        return $user->role === 'owner';
    }

    public function viewProductQuantityDiscounts(User $user): bool
    {
        return $user->role === 'owner' || ($user->role === 'manager' && $user->branch_id !== null);
    }

    public function viewStockLedgers(User $user): bool
    {
        return $user->role === 'owner'
            || ($user->role === 'manager' && filled($user->branch_id));
    }

    public function manageCategories(User $user): bool
    {
        return $user->role === 'owner';
    }

    public function createAttribute(User $user): bool
    {
        return $user->role === 'owner'
            || ($user->role === 'manager' && $user->branch_id !== null);
    }

    public function updateAttribute(User $user, Attribute $attribute): bool
    {
        return $user->role === 'owner'
            || ($user->role === 'manager'
                && $user->branch_id !== null
                && $attribute->branch_id === $user->branch_id);
    }

    public function manageProductQuantityDiscounts(User $user, ?Product $product = null): bool
    {
        if ($user->role === 'owner') {
            return true;
        }

        return $user->role === 'manager'
            && $user->branch_id !== null
            && ($product === null || $product->branch_id === $user->branch_id);
    }

    public function copy(User $user): bool
    {
        return $user->role === 'owner';
    }

    public function bulkUpdatePrices(User $user): bool
    {
        if ($user->role === 'owner') {
            return true;
        }

        return $user->role === 'manager' && $user->branch_id !== null;
    }
}
